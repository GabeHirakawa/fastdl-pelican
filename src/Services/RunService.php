<?php

namespace GabeHirakawa\Fastdl\Services;

use App\Models\Server;
use App\Models\User;
use GabeHirakawa\Fastdl\Enums\DeleteMode;
use GabeHirakawa\Fastdl\Enums\RunMode;
use GabeHirakawa\Fastdl\Enums\RunStatus;
use GabeHirakawa\Fastdl\Exceptions\FastdlException;
use GabeHirakawa\Fastdl\Jobs\RelaySyncJob;
use GabeHirakawa\Fastdl\Models\Agent;
use GabeHirakawa\Fastdl\Models\ServerConfig;
use GabeHirakawa\Fastdl\Models\StorageTarget;
use GabeHirakawa\Fastdl\Models\SyncedObject;
use GabeHirakawa\Fastdl\Models\SyncRun;
use GabeHirakawa\Fastdl\Models\SyncRunEntry;
use GabeHirakawa\Fastdl\Sync\DeletionGuard;
use GabeHirakawa\Fastdl\Sync\GameProfile;
use GabeHirakawa\Fastdl\Sync\KeyLayout;
use GabeHirakawa\Fastdl\Sync\ManifestRecord;
use GabeHirakawa\Fastdl\Sync\PathMapper;
use GabeHirakawa\Fastdl\Sync\PlanEntry;
use GabeHirakawa\Fastdl\Sync\Planner;
use GabeHirakawa\Fastdl\Sync\ScannedFile;
use GabeHirakawa\Fastdl\Sync\Selection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Drives a sync from start to finish. Both transfer modes (node agent and panel relay)
 * go through the same steps here, so they plan, record and delete identically.
 */
class RunService
{
    public function __construct(private readonly ProfileRepository $profiles) {}

    /**
     * The bucket prefix a server's content lives under, e.g. "gmod/" or "gmod/1a2b3c4d/".
     */
    public function prefixFor(Server $server, StorageTarget $target, GameProfile $profile): string
    {
        return KeyLayout::prefix($target->key_layout, $profile->id, $server->uuid_short);
    }

    public function activeRun(Server $server): ?SyncRun
    {
        return SyncRun::query()
            ->where('server_id', $server->id)
            ->whereIn('status', RunStatus::active())
            ->latest('id')
            ->first();
    }

    public function modeFor(Server $server): RunMode
    {
        $agent = Agent::query()->where('node_id', $server->node_id)->first();

        if ($agent !== null) {
            if (!$agent->isOnline()) {
                throw FastdlException::make('agent_offline', ['node' => $server->node->name]);
            }

            return RunMode::Agent;
        }

        if ((int) config('fastdl.relay_cap_mb', 0) <= 0) {
            throw FastdlException::make('no_agent', ['node' => $server->node->name]);
        }

        return RunMode::Relay;
    }

    public function start(Server $server, ?User $user, string $trigger = 'manual', bool $dryRun = false): SyncRun
    {
        $config = ServerConfig::query()->where('server_id', $server->id)->first();
        if ($config === null || $config->storage_target_id === null) {
            throw FastdlException::make('no_storage');
        }

        $target = StorageTarget::query()->usableBy($server->owner_id)->find($config->storage_target_id);
        if ($target === null) {
            throw FastdlException::make('no_storage');
        }

        $profile = $this->profiles->find($config->profile);
        if ($profile === null) {
            throw FastdlException::make('no_profile');
        }

        $mode = $this->modeFor($server);

        $run = DB::transaction(function () use ($server, $user, $trigger, $dryRun, $config, $target, $profile, $mode) {
            // Lock the config row so two clicks cannot start two runs for one server.
            ServerConfig::query()->whereKey($config->id)->lockForUpdate()->first();

            if ($this->activeRun($server) !== null) {
                throw FastdlException::make('already_running');
            }

            return SyncRun::query()->create([
                'server_id' => $server->id,
                'storage_target_id' => $target->id,
                'user_id' => $user?->id,
                'trigger' => $trigger,
                'mode' => $mode,
                'status' => RunStatus::Pending,
                'dry_run' => $dryRun,
                'settings' => [
                    'profile' => $profile->id,
                    'profile_data' => config('fastdl.profiles.' . $profile->id),
                    'prefix' => $this->prefixFor($server, $target, $profile),
                    'includes' => $config->includes,
                    'excludes' => $config->excludes,
                    'delete_mode' => $config->delete_mode->value,
                    'upload_plain' => $config->upload_plain,
                    'max_file_size' => max(0, (int) config('fastdl.max_file_size_mb', 0)) * 1024 * 1024,
                    'deletion_threshold' => (int) config('fastdl.deletion_threshold_percent', 25),
                ],
                'started_at' => now(),
                'last_activity_at' => now(),
            ]);
        });

        if ($mode === RunMode::Relay) {
            RelaySyncJob::dispatch($run->id);
        }

        return $run;
    }

    public function profileOf(SyncRun $run): GameProfile
    {
        return GameProfile::fromArray((string) $run->setting('profile'), (array) $run->setting('profile_data', []));
    }

    public function selectionOf(SyncRun $run): Selection
    {
        return new Selection((array) $run->setting('includes', []), (array) $run->setting('excludes', []));
    }

    /**
     * Store a batch of files found on the server.
     *
     * @param  iterable<array{0: string, 1: int, 2: int}>  $files  [path, size, mtime]
     */
    public function storeScan(SyncRun $run, iterable $files): int
    {
        $rows = [];
        $count = 0;

        foreach ($files as $file) {
            $path = PathMapper::normalize((string) ($file[0] ?? ''));
            if ($path === null || $path === '' || strlen($path) > 700) {
                continue;
            }

            $rows[] = ['run_id' => $run->id, 'path' => $path, 'size' => max(0, (int) ($file[1] ?? 0)), 'mtime' => max(0, (int) ($file[2] ?? 0))];
            $count++;

            if (count($rows) >= 500) {
                DB::table('fastdl_scan_files')->insert($rows);
                $rows = [];
            }
        }

        if ($rows !== []) {
            DB::table('fastdl_scan_files')->insert($rows);
        }

        $run->forceFill(['status' => RunStatus::Scanning, 'last_activity_at' => now()])->save();

        return $count;
    }

    /**
     * Turn the stored scan into a plan and move the run to its next state.
     */
    public function buildPlan(SyncRun $run): SyncRun
    {
        $profile = $this->profileOf($run);
        $selection = $this->selectionOf($run);
        $mapper = new PathMapper($profile);
        $prefix = (string) $run->setting('prefix');
        $maxSize = (int) $run->setting('max_file_size', 0);

        $files = [];
        foreach (DB::table('fastdl_scan_files')->where('run_id', $run->id)->orderBy('id')->cursor() as $row) {
            $files[] = new ScannedFile($row->path, (int) $row->size, (int) $row->mtime);
        }

        $compressed = [];
        $plain = [];
        SyncedObject::query()
            ->where('server_id', $run->server_id)
            ->where('storage_target_id', $run->storage_target_id)
            ->orderBy('id')
            ->each(function (SyncedObject $object) use (&$compressed, &$plain) {
                $record = new ManifestRecord($object->object_key, $object->source_path, $object->source_size, $object->source_mtime);
                if (str_ends_with($object->object_key, '.bz2')) {
                    $compressed[$object->object_key] = $record;
                } else {
                    $plain[$object->object_key] = $record;
                }
            }, 2000);

        $entries = (new Planner($mapper, $selection, $prefix, $maxSize, '.bz2'))->plan($files, $compressed);

        // Uncompressed copies are optional. When the option is off, the planner still runs with
        // an empty selection so copies uploaded while it was on are cleaned up.
        $plainSelection = $run->setting('upload_plain') ? $selection : new Selection();
        if ($run->setting('upload_plain') || $plain !== []) {
            $entries = [...$entries, ...(new Planner($mapper, $plainSelection, $prefix, $maxSize, ''))->plan($files, $plain)];
        }

        $manifestSize = count($compressed) + count($plain);
        $keep = $run->setting('delete_mode') === DeleteMode::Keep->value;
        $counts = ['new' => 0, 'changed' => 0, 'unchanged' => 0, 'delete' => 0, 'skipped' => 0, 'bytes' => 0];
        $rows = [];
        $unexpected = 0;

        $flush = function () use (&$rows): void {
            if ($rows !== []) {
                DB::table('fastdl_run_entries')->insert($rows);
                $rows = [];
            }
        };

        foreach ($entries as $entry) {
            if ($entry->action === PlanEntry::UNCHANGED) {
                $counts['unchanged']++;

                continue;
            }

            if ($entry->action === PlanEntry::DELETE && $keep) {
                continue;
            }

            // Files that are still ticked but gone from the server are what a wipe looks like.
            // Objects that go away because their folder was unticked are intentional.
            if ($entry->action === PlanEntry::DELETE && $selection->isSelected((string) $entry->sourcePath)) {
                $unexpected++;
            }

            match ($entry->action) {
                PlanEntry::UPLOAD_NEW => $counts['new']++,
                PlanEntry::UPLOAD_CHANGED => $counts['changed']++,
                PlanEntry::DELETE => $counts['delete']++,
                default => $counts['skipped']++,
            };

            if ($entry->isUpload()) {
                $counts['bytes'] += $entry->size;
            }

            $rows[] = [
                'run_id' => $run->id,
                'action' => $entry->action,
                'state' => $entry->action === PlanEntry::SKIP ? SyncRunEntry::STATE_DONE : SyncRunEntry::STATE_PENDING,
                'object_key' => $entry->objectKey,
                'source_path' => $entry->sourcePath,
                'size' => $entry->size,
                'mtime' => $entry->mtime,
                'reason' => $entry->reason,
            ];

            if (count($rows) >= 500) {
                $flush();
            }
        }

        $flush();
        DB::table('fastdl_scan_files')->where('run_id', $run->id)->delete();

        $run->forceFill([
            'count_new' => $counts['new'],
            'count_changed' => $counts['changed'],
            'count_unchanged' => $counts['unchanged'],
            'count_delete' => $counts['delete'],
            'count_skipped' => $counts['skipped'],
            'bytes_planned' => $counts['bytes'],
            'last_activity_at' => now(),
        ]);

        if ($run->dry_run) {
            $run->forceFill(['status' => RunStatus::Previewed, 'finished_at' => now()])->save();

            return $run;
        }

        $guard = new DeletionGuard((int) $run->setting('deletion_threshold', 25));
        if (!$run->deletions_confirmed && $guard->needsConfirmation($unexpected, $manifestSize)) {
            $run->forceFill([
                'status' => RunStatus::AwaitingConfirmation,
                'claimed_at' => null,
                'message' => trans('fastdl::strings.run.needs_confirmation', [
                    'count' => $unexpected,
                    'percent' => (int) floor($unexpected * 100 / max(1, $manifestSize)),
                ]),
            ])->save();

            return $run;
        }

        $run->forceFill(['status' => RunStatus::Uploading])->save();

        return $this->finishIfDone($run);
    }

    /**
     * Continue a run that paused because it would remove a large share of the bucket.
     */
    public function confirm(SyncRun $run, bool $withDeletions): SyncRun
    {
        if ($run->status !== RunStatus::AwaitingConfirmation) {
            return $run;
        }

        if (!$withDeletions) {
            $skipped = SyncRunEntry::query()
                ->where('run_id', $run->id)
                ->where('action', PlanEntry::DELETE)
                ->update(['state' => SyncRunEntry::STATE_DONE, 'reason' => 'kept']);

            $run->count_delete = max(0, $run->count_delete - $skipped);
        }

        $run->forceFill([
            'status' => RunStatus::Uploading,
            'deletions_confirmed' => true,
            'claimed_at' => null,
            'message' => null,
            'last_activity_at' => now(),
        ])->save();

        if ($run->mode === RunMode::Relay) {
            RelaySyncJob::dispatch($run->id);

            return $run;
        }

        return $this->finishIfDone($run);
    }

    public function cancel(SyncRun $run): SyncRun
    {
        if (!$run->status->isActive()) {
            return $run;
        }

        $this->abortMultiparts($run);
        DB::table('fastdl_scan_files')->where('run_id', $run->id)->delete();

        $run->forceFill(['status' => RunStatus::Cancelled, 'finished_at' => now(), 'message' => trans('fastdl::strings.run.cancelled')])->save();

        return $run;
    }

    public function fail(SyncRun $run, string $message): SyncRun
    {
        if (!$run->status->isActive()) {
            return $run;
        }

        $this->abortMultiparts($run);
        DB::table('fastdl_scan_files')->where('run_id', $run->id)->delete();

        $run->forceFill(['status' => RunStatus::Failed, 'finished_at' => now(), 'message' => $message])->save();

        return $run;
    }

    /**
     * Hand out the next files to upload and mark them as in progress.
     *
     * @return Collection<int, SyncRunEntry>
     */
    public function leaseUploads(SyncRun $run, int $limit): Collection
    {
        return DB::transaction(function () use ($run, $limit) {
            $entries = SyncRunEntry::query()
                ->where('run_id', $run->id)
                ->whereIn('action', [PlanEntry::UPLOAD_NEW, PlanEntry::UPLOAD_CHANGED])
                ->where('state', SyncRunEntry::STATE_PENDING)
                ->orderBy('id')
                ->limit(max(1, $limit))
                ->lockForUpdate()
                ->get();

            if ($entries->isNotEmpty()) {
                SyncRunEntry::query()->whereIn('id', $entries->modelKeys())->update(['state' => SyncRunEntry::STATE_LEASED]);
                $entries->each(fn (SyncRunEntry $entry) => $entry->state = SyncRunEntry::STATE_LEASED);
            }

            $run->forceFill(['last_activity_at' => now()])->save();

            return $entries;
        });
    }

    /**
     * Put files an agent was working on back in the queue, after it restarted mid-run.
     */
    public function releaseLeases(SyncRun $run): void
    {
        $this->abortMultiparts($run);

        SyncRunEntry::query()
            ->where('run_id', $run->id)
            ->where('state', SyncRunEntry::STATE_LEASED)
            ->update(['state' => SyncRunEntry::STATE_PENDING, 'upload_id' => null]);
    }

    public function recordUploaded(SyncRun $run, SyncRunEntry $entry, int $storedSize): void
    {
        if ($entry->state === SyncRunEntry::STATE_DONE) {
            return;
        }

        DB::transaction(function () use ($run, $entry, $storedSize) {
            $entry->forceFill(['state' => SyncRunEntry::STATE_DONE, 'stored_size' => $storedSize, 'error' => null, 'upload_id' => null])->save();

            SyncedObject::query()->updateOrCreate(
                ['server_id' => $run->server_id, 'storage_target_id' => $run->storage_target_id, 'object_key' => $entry->object_key],
                ['source_path' => $entry->source_path, 'source_size' => $entry->size, 'source_mtime' => $entry->mtime, 'stored_size' => $storedSize, 'uploaded_at' => now()],
            );

            SyncRun::query()->whereKey($run->id)->update([
                'count_uploaded' => DB::raw('count_uploaded + 1'),
                'bytes_uploaded' => DB::raw('bytes_uploaded + ' . $entry->size),
                'last_activity_at' => now(),
            ]);
        });
    }

    public function recordFailed(SyncRun $run, SyncRunEntry $entry, string $error): void
    {
        if ($entry->state === SyncRunEntry::STATE_DONE || $entry->state === SyncRunEntry::STATE_FAILED) {
            return;
        }

        if ($entry->upload_id) {
            $this->storage($run)?->abortMultipart($entry->object_key, $entry->upload_id);
        }

        $entry->forceFill(['state' => SyncRunEntry::STATE_FAILED, 'error' => mb_substr($error, 0, 1000), 'upload_id' => null])->save();

        SyncRun::query()->whereKey($run->id)->update([
            'count_failed' => DB::raw('count_failed + 1'),
            'last_activity_at' => now(),
        ]);
    }

    /**
     * Once every upload has an outcome: remove what should be removed and close the run.
     */
    public function finishIfDone(SyncRun $run): SyncRun
    {
        $run->refresh();
        if ($run->status !== RunStatus::Uploading) {
            return $run;
        }

        $open = SyncRunEntry::query()
            ->where('run_id', $run->id)
            ->whereIn('action', [PlanEntry::UPLOAD_NEW, PlanEntry::UPLOAD_CHANGED])
            ->whereIn('state', [SyncRunEntry::STATE_PENDING, SyncRunEntry::STATE_LEASED])
            ->exists();

        if ($open) {
            return $run;
        }

        return $this->finish($run);
    }

    /**
     * Remove planned deletions and close the run, whatever is left of the uploads.
     */
    public function finish(SyncRun $run, ?string $message = null): SyncRun
    {
        try {
            $deleted = $this->applyDeletions($run);
        } catch (Throwable $exception) {
            report($exception);

            return $this->fail($run, StorageClient::describe($exception));
        }

        $run->refresh();

        $unfinished = SyncRunEntry::query()
            ->where('run_id', $run->id)
            ->whereIn('state', [SyncRunEntry::STATE_PENDING, SyncRunEntry::STATE_LEASED, SyncRunEntry::STATE_FAILED])
            ->exists();

        $run->forceFill([
            'status' => $unfinished || $run->count_failed > 0 ? RunStatus::CompletedWithErrors : RunStatus::Completed,
            'count_deleted' => $deleted,
            'message' => $message ?? $run->message,
            'finished_at' => now(),
            'last_activity_at' => now(),
        ])->save();

        $this->updateServerFiles($run);

        return $run;
    }

    /**
     * Refresh the optional Lua download list and sv_downloadurl line. A problem
     * here is added to the run's message, it never turns a finished sync into a failed one.
     */
    private function updateServerFiles(SyncRun $run): void
    {
        if ($run->dry_run || $run->server === null) {
            return;
        }

        try {
            $problems = app(ServerFiles::class)->apply($run->server);
        } catch (Throwable $exception) {
            report($exception);
            $problems = [$exception->getMessage()];
        }

        if ($problems !== []) {
            $run->forceFill(['message' => trim(($run->message ?? '') . ' ' . implode(' ', $problems))])->save();
        }
    }

    /**
     * Start a sync for every server whose schedule is due.
     *
     * @return int How many syncs were started
     */
    public function startDue(): int
    {
        $started = 0;

        $configs = ServerConfig::query()
            ->whereNotNull('sync_interval_minutes')
            ->where('sync_interval_minutes', '>', 0)
            ->whereNotNull('storage_target_id')
            ->whereNotNull('profile')
            ->with('server')
            ->get();

        foreach ($configs as $config) {
            $server = $config->server;
            if ($server === null) {
                continue;
            }

            // Count from the last real sync, whoever started it, so a manual sync pushes the next one back.
            $last = SyncRun::query()
                ->where('server_id', $server->id)
                ->where('dry_run', false)
                ->latest('id')
                ->first();

            if ($last !== null && ($last->status->isActive() || $last->started_at?->gt(now()->subMinutes($config->sync_interval_minutes)))) {
                continue;
            }

            try {
                $this->start($server, null, 'schedule');
                $started++;
            } catch (Throwable $exception) {
                // A preview in progress or missing storage: try again on the next pass.
                if (!$exception instanceof FastdlException) {
                    report($exception);
                }
            }
        }

        return $started;
    }

    /**
     * Delete planned keys from the bucket. Only keys from this server's manifest are ever
     * planned, and a key another server on the same storage still uses is left in place.
     */
    private function applyDeletions(SyncRun $run): int
    {
        $deleted = 0;
        $storage = null;

        SyncRunEntry::query()
            ->where('run_id', $run->id)
            ->where('action', PlanEntry::DELETE)
            ->where('state', SyncRunEntry::STATE_PENDING)
            ->chunkById(500, function (Collection $entries) use ($run, &$deleted, &$storage) {
                $keys = $entries->pluck('object_key')->all();

                $shared = SyncedObject::query()
                    ->where('storage_target_id', $run->storage_target_id)
                    ->where('server_id', '!=', $run->server_id)
                    ->whereIn('object_key', $keys)
                    ->pluck('object_key')
                    ->flip();

                $remove = array_values(array_filter($keys, fn (string $key) => !$shared->has($key)));
                $failed = [];
                if ($remove !== []) {
                    $storage ??= $this->storage($run);
                    if ($storage === null) {
                        throw FastdlException::make('no_storage');
                    }

                    $failed = $storage->deleteKeys($remove);
                }

                foreach ($entries as $entry) {
                    if (isset($failed[$entry->object_key])) {
                        $entry->forceFill(['state' => SyncRunEntry::STATE_FAILED, 'error' => mb_substr($failed[$entry->object_key], 0, 1000)])->save();
                        SyncRun::query()->whereKey($run->id)->increment('count_failed');

                        continue;
                    }

                    $entry->forceFill(['state' => SyncRunEntry::STATE_DONE, 'reason' => $shared->has($entry->object_key) ? 'shared' : null])->save();
                    $deleted++;
                }

                SyncedObject::query()
                    ->where('server_id', $run->server_id)
                    ->where('storage_target_id', $run->storage_target_id)
                    ->whereIn('object_key', array_values(array_diff($keys, array_keys($failed))))
                    ->delete();
            });

        return $deleted;
    }

    public function storage(SyncRun $run): ?StorageClient
    {
        $target = $run->storageTarget;

        return $target === null ? null : StorageClient::for($target);
    }

    private function abortMultiparts(SyncRun $run): void
    {
        $entries = SyncRunEntry::query()->where('run_id', $run->id)->whereNotNull('upload_id')->get();
        if ($entries->isEmpty()) {
            return;
        }

        $storage = $this->storage($run);
        foreach ($entries as $entry) {
            $storage?->abortMultipart($entry->object_key, $entry->upload_id);
        }
    }

    /**
     * Fail runs whose agent or queue worker went quiet, and prune old history.
     */
    public function housekeeping(): void
    {
        $staleAfter = max(5, (int) config('fastdl.stale_run_minutes', 20));

        SyncRun::query()
            ->whereIn('status', [RunStatus::Pending, RunStatus::Scanning, RunStatus::Uploading])
            ->where('last_activity_at', '<', now()->subMinutes($staleAfter))
            ->get()
            ->each(fn (SyncRun $run) => $this->fail($run, trans('fastdl::strings.run.stale', ['minutes' => $staleAfter])));

        // A paused run that nobody answers should not block the server forever.
        SyncRun::query()
            ->where('status', RunStatus::AwaitingConfirmation)
            ->where('last_activity_at', '<', now()->subDay())
            ->get()
            ->each(fn (SyncRun $run) => $this->cancel($run));

        $days = max(1, (int) config('fastdl.history_days', 30));
        SyncRun::query()
            ->whereNotIn('status', RunStatus::active())
            ->where('created_at', '<', now()->subDays($days))
            ->delete();
    }
}
