<?php

namespace GabeHirakawa\Fastdl\Http\Controllers;

use GabeHirakawa\Fastdl\Enums\RunMode;
use GabeHirakawa\Fastdl\Enums\RunStatus;
use GabeHirakawa\Fastdl\Models\Agent;
use GabeHirakawa\Fastdl\Models\SyncRun;
use GabeHirakawa\Fastdl\Models\SyncRunEntry;
use GabeHirakawa\Fastdl\Services\RunService;
use GabeHirakawa\Fastdl\Services\StorageClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The API node agents talk to. An agent only ever makes outbound requests to these routes:
 * it polls for work, sends back a file listing, and asks for signed upload links.
 *
 * The protocol is described in agent/PROTOCOL.md.
 */
class AgentController extends Controller
{
    /** A claimed run whose agent has been silent this long may be picked up again. */
    private const RECLAIM_SECONDS = 120;

    public const PART_SIZE = 32 * 1024 * 1024;

    public function __construct(private readonly RunService $runs) {}

    public function poll(Request $request): JsonResponse
    {
        $agent = $this->agent($request);

        $run = DB::transaction(function () use ($agent) {
            $stale = now()->subSeconds(self::RECLAIM_SECONDS);

            $run = SyncRun::query()
                ->where('mode', RunMode::Agent)
                ->whereIn('server_id', DB::table('servers')->where('node_id', $agent->node_id)->select('id'))
                ->where(function ($query) use ($stale) {
                    $query->where('status', RunStatus::Pending)
                        ->orWhere(fn ($inner) => $inner->where('status', RunStatus::Uploading)->whereNull('claimed_at'))
                        ->orWhere(fn ($inner) => $inner->whereIn('status', [RunStatus::Scanning, RunStatus::Uploading])->where('last_activity_at', '<', $stale));
                })
                ->orderBy('id')
                ->lockForUpdate()
                ->first();

            if ($run === null) {
                return null;
            }

            if ($run->status === RunStatus::Uploading) {
                $this->runs->releaseLeases($run);
            } else {
                // A new scan, or a scan that was interrupted: start it from scratch.
                DB::table('fastdl_scan_files')->where('run_id', $run->id)->delete();
                $run->status = RunStatus::Scanning;
            }

            $run->forceFill(['claimed_at' => now(), 'last_activity_at' => now()])->save();

            return $run;
        });

        if ($run === null) {
            return response()->json(['job' => null, 'poll_seconds' => 5]);
        }

        $profile = $this->runs->profileOf($run);

        return response()->json([
            'job' => [
                'run_id' => $run->id,
                'phase' => $run->status === RunStatus::Uploading ? 'upload' : 'scan',
                'server_uuid' => $run->server->uuid,
                'game_dir' => $profile->gameDir,
                'roots' => $this->runs->selectionOf($run)->roots(),
                'never' => $profile->never,
                'addon_dir' => $profile->addonDir,
                'concurrency' => max(1, min(16, (int) config('fastdl.agent_concurrency', 2))),
                'multipart_threshold' => max(5, (int) config('fastdl.multipart_threshold_mb', 64)) * 1024 * 1024,
            ],
            'poll_seconds' => 5,
        ]);
    }

    public function files(Request $request, int $run): JsonResponse
    {
        $run = $this->run($request, $run);

        // The agent could not read the server's files. That is never an empty server,
        // and it ends the run in the upload phase too.
        $error = $request->input('error');
        if (is_string($error) && $error !== '') {
            // Only while the agent is the one working on the run: a paused, finished or cancelled run stays as it is
            if (!in_array($run->refresh()->status, [RunStatus::Scanning, RunStatus::Uploading], true)) {
                return $this->status($run);
            }

            return $this->status($this->runs->fail($run, trans('fastdl::strings.run.agent_failed', ['error' => mb_substr($error, 0, 500)])));
        }

        if ($run->status !== RunStatus::Scanning) {
            return $this->status($run);
        }

        $data = $request->validate([
            'files' => ['present', 'array', 'max:5000'],
            'files.*' => ['array', 'size:3'],
            'done' => ['required', 'boolean'],
        ]);

        $this->runs->storeScan($run, $data['files']);

        if ($data['done']) {
            try {
                $run = $this->runs->buildPlan($run);
            } catch (Throwable $exception) {
                report($exception);
                $run = $this->runs->fail($run, StorageClient::describe($exception));
            }
        }

        return $this->status($run);
    }

    public function next(Request $request, int $run): JsonResponse
    {
        $run = $this->run($request, $run);
        if ($run->status !== RunStatus::Uploading) {
            return $this->status($run);
        }

        $limit = max(1, min(50, (int) $request->input('limit', 10)));
        $entries = $this->runs->leaseUploads($run, $limit);

        if ($entries->isEmpty()) {
            return $this->status($this->runs->finishIfDone($run));
        }

        $storage = $this->runs->storage($run);
        if ($storage === null) {
            return $this->status($this->runs->fail($run, trans('fastdl::strings.errors.no_storage')));
        }

        $minutes = max(5, (int) config('fastdl.upload_link_minutes', 60));
        $uploads = [];

        foreach ($entries as $entry) {
            try {
                $signed = $storage->presignPut($entry->object_key, $minutes);
            } catch (Throwable $exception) {
                $this->runs->recordFailed($run, $entry, StorageClient::describe($exception));

                continue;
            }

            $uploads[] = [
                'id' => $entry->id,
                'path' => $entry->source_path,
                'key' => $entry->object_key,
                'size' => $entry->size,
                'compress' => str_ends_with($entry->object_key, '.bz2'),
                'url' => $signed['url'],
                'headers' => $signed['headers'],
            ];
        }

        return response()->json(['status' => $run->status->value, 'uploads' => $uploads]);
    }

    public function multipart(Request $request, int $run): JsonResponse
    {
        $run = $this->run($request, $run);
        $data = $request->validate([
            'id' => ['required', 'integer'],
            'size' => ['required', 'integer', 'min:1'],
        ]);

        $entry = $this->entry($run, (int) $data['id']);
        if ($run->status !== RunStatus::Uploading || $entry === null || $entry->state !== SyncRunEntry::STATE_LEASED) {
            return response()->json(['error' => 'This upload is not in progress.'], 409);
        }

        $parts = (int) ceil($data['size'] / self::PART_SIZE);
        if ($parts > 10000) {
            return response()->json(['error' => 'The file is too large.'], 422);
        }

        try {
            $storage = $this->runs->storage($run);
            if ($entry->upload_id) {
                $storage->abortMultipart($entry->object_key, $entry->upload_id);
            }

            $uploadId = $storage->createMultipart($entry->object_key);
            $entry->forceFill(['upload_id' => $uploadId])->save();

            $urls = $storage->presignParts($entry->object_key, $uploadId, $parts, max(5, (int) config('fastdl.upload_link_minutes', 60)));
        } catch (Throwable $exception) {
            return response()->json(['error' => StorageClient::describe($exception)], 502);
        }

        $run->forceFill(['last_activity_at' => now()])->save();

        return response()->json(['part_size' => self::PART_SIZE, 'urls' => array_values($urls)]);
    }

    public function results(Request $request, int $run): JsonResponse
    {
        $run = $this->run($request, $run);
        $data = $request->validate([
            'results' => ['required', 'array', 'max:200'],
            'results.*.id' => ['required', 'integer'],
            'results.*.ok' => ['required', 'boolean'],
            'results.*.stored_size' => ['nullable', 'integer', 'min:0'],
            'results.*.error' => ['nullable', 'string'],
            'results.*.parts' => ['nullable', 'array', 'max:10000'],
            'results.*.parts.*.number' => ['required', 'integer', 'min:1'],
            'results.*.parts.*.etag' => ['required', 'string', 'max:200'],
        ]);

        if ($run->status !== RunStatus::Uploading) {
            return $this->status($run);
        }

        // An empty list is the agent's heartbeat during a long compress or upload
        $run->forceFill(['last_activity_at' => now()])->save();

        foreach ($data['results'] as $result) {
            $entry = $this->entry($run, (int) $result['id']);
            if ($entry === null || $entry->state !== SyncRunEntry::STATE_LEASED) {
                continue;
            }

            if (!$result['ok']) {
                $this->runs->recordFailed($run, $entry, (string) ($result['error'] ?? 'The agent could not upload this file.'));

                continue;
            }

            try {
                if ($entry->upload_id) {
                    $this->runs->storage($run)->completeMultipart($entry->object_key, $entry->upload_id, $result['parts'] ?? []);
                }

                $this->runs->recordUploaded($run, $entry, (int) ($result['stored_size'] ?? 0));
            } catch (Throwable $exception) {
                $this->runs->recordFailed($run, $entry, StorageClient::describe($exception));
            }
        }

        return $this->status($run->refresh());
    }

    private function agent(Request $request): Agent
    {
        return $request->attributes->get('fastdl_agent');
    }

    /**
     * A run this agent may work on: one that uses agent transfer on a server of the agent's node.
     */
    private function run(Request $request, int $id): SyncRun
    {
        $run = SyncRun::query()->with('server')->find($id);

        abort_if($run === null || $run->mode !== RunMode::Agent || $run->server->node_id !== $this->agent($request)->node_id, 404);

        return $run;
    }

    private function entry(SyncRun $run, int $id): ?SyncRunEntry
    {
        return SyncRunEntry::query()->where('run_id', $run->id)->whereKey($id)->first();
    }

    private function status(SyncRun $run): JsonResponse
    {
        return response()->json(['status' => $run->status->value, 'uploads' => []]);
    }
}
