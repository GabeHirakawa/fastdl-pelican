<?php

namespace GabeHirakawa\Fastdl\Services;

use App\Models\User;
use GabeHirakawa\Fastdl\Enums\RunStatus;
use GabeHirakawa\Fastdl\Exceptions\FastdlException;
use GabeHirakawa\Fastdl\Models\SyncRun;
use GabeHirakawa\Fastdl\Models\SyncRunEntry;
use GabeHirakawa\Fastdl\Sync\PlanEntry;
use Spatie\TemporaryDirectory\TemporaryDirectory;
use Throwable;

/**
 * The fallback transfer path: the panel pulls each file through Wings, compresses it and
 * uploads it. Every byte passes through the panel, so a run stops at a configured cap.
 */
class RelayRunner
{
    public function __construct(
        private readonly RunService $runs,
        private readonly WingsFiles $wings,
    ) {}

    public function run(SyncRun $run): void
    {
        try {
            if ($run->status === RunStatus::Pending) {
                $this->scan($run);
                $run = $this->runs->buildPlan($run);
            }

            if ($run->status === RunStatus::Uploading) {
                $this->upload($run);
            }
        } catch (Throwable $exception) {
            report($exception);
            $this->runs->fail($run, $exception instanceof FastdlException ? $exception->getMessage() : StorageClient::describe($exception));
        }
    }

    private function scan(SyncRun $run): void
    {
        $profile = $this->runs->profileOf($run);
        $selection = $this->runs->selectionOf($run);

        $files = $this->wings->walk(
            $run->server,
            $profile->gameDir,
            $selection->roots(),
            fn (string $path) => $profile->isBrowsable($path),
        );

        $this->runs->storeScan($run, $files);
    }

    private function upload(SyncRun $run): void
    {
        $user = $run->user ?? User::query()->find($run->server->owner_id);
        $storage = $this->runs->storage($run);
        if ($user === null || $storage === null) {
            throw FastdlException::make('no_storage');
        }

        $gameDir = $this->runs->profileOf($run)->gameDir;
        $cap = max(0, (int) config('fastdl.relay_cap_mb', 0)) * 1024 * 1024;
        $sent = 0;
        $capReached = false;

        // Both scratch files are overwritten for every entry and go away with the directory
        $temporary = TemporaryDirectory::make()->deleteWhenDestroyed();
        $source = $temporary->path('source.bin');
        $packed = $temporary->path('packed.bz2');

        while (true) {
            $entry = $this->runs->leaseUploads($run, 1)->first();
            if ($entry === null) {
                break;
            }

            // A file that is larger than the whole limit can never go through the panel
            if ($cap > 0 && $entry->size > $cap) {
                $this->runs->recordFailed($run, $entry, trans('fastdl::strings.run.relay_too_large', ['cap' => (int) config('fastdl.relay_cap_mb')]));

                continue;
            }

            if ($cap > 0 && $sent + $entry->size > $cap) {
                $capReached = true;
                $entry->forceFill(['state' => SyncRunEntry::STATE_PENDING])->save();

                break;
            }

            try {
                $this->wings->download($run->server, $user, WingsFiles::join($gameDir, (string) $entry->source_path), $source);

                $upload = $source;
                if (str_ends_with($entry->object_key, '.bz2')) {
                    Bzip2::compress($source, $packed);
                    $upload = $packed;
                }

                $storage->putFile($entry->object_key, $upload);
                $this->runs->recordUploaded($run, $entry, (int) filesize($upload));
            } catch (Throwable $exception) {
                $this->runs->recordFailed($run, $entry, $exception instanceof FastdlException ? $exception->getMessage() : StorageClient::describe($exception));
            }

            $sent += $entry->size;

            if ($run->fresh()?->status !== RunStatus::Uploading) {
                return; // cancelled while uploading
            }
        }

        if (!$capReached) {
            $this->runs->finishIfDone($run);

            return;
        }

        $remaining = SyncRunEntry::query()
            ->where('run_id', $run->id)
            ->whereIn('action', [PlanEntry::UPLOAD_NEW, PlanEntry::UPLOAD_CHANGED])
            ->where('state', SyncRunEntry::STATE_PENDING)
            ->update(['state' => SyncRunEntry::STATE_FAILED, 'reason' => 'relay_cap']);

        $this->runs->finish($run, trans('fastdl::strings.run.relay_cap', [
            'cap' => (int) config('fastdl.relay_cap_mb'),
            'remaining' => $remaining,
        ]));
    }
}
