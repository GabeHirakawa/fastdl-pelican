<?php

namespace GabeHirakawa\Fastdl\Sync;

/**
 * Stops a sync from emptying the bucket when the server's files look wrong,
 * for example after a wipe or while a volume is not mounted.
 */
final class DeletionGuard
{
    public function __construct(
        private readonly int $thresholdPercent,
        private readonly int $minimumObjects = 20,
    ) {}

    public function needsConfirmation(int $deletions, int $manifestSize): bool
    {
        if ($this->thresholdPercent <= 0 || $this->thresholdPercent >= 100) {
            return false;
        }

        if ($deletions === 0 || $manifestSize < $this->minimumObjects) {
            return false;
        }

        return ($deletions * 100) > ($manifestSize * $this->thresholdPercent);
    }
}
