<?php

namespace GabeHirakawa\Fastdl\Jobs;

use GabeHirakawa\Fastdl\Enums\RunMode;
use GabeHirakawa\Fastdl\Enums\RunStatus;
use GabeHirakawa\Fastdl\Models\SyncRun;
use GabeHirakawa\Fastdl\Services\RelayRunner;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

/**
 * Runs a sync through the panel for a node that has no agent.
 */
class RelaySyncJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 1;

    public int $timeout = 7200;

    public function __construct(public int $runId) {}

    public function handle(RelayRunner $runner): void
    {
        $run = SyncRun::query()->find($this->runId);
        if ($run === null || $run->mode !== RunMode::Relay || !in_array($run->status, [RunStatus::Pending, RunStatus::Uploading], true)) {
            return;
        }

        $runner->run($run);
    }

    public function failed(?Throwable $exception): void
    {
        $run = SyncRun::query()->find($this->runId);
        if ($run !== null) {
            app(\GabeHirakawa\Fastdl\Services\RunService::class)->fail($run, $exception?->getMessage() ?? 'The sync job failed.');
        }
    }
}
