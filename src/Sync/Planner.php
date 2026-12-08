<?php

namespace GabeHirakawa\Fastdl\Sync;

/**
 * Compares what is on the server with what the manifest says is in the bucket.
 */
final class Planner
{
    public function __construct(
        private readonly PathMapper $mapper,
        private readonly Selection $selection,
        private readonly string $prefix,
        private readonly int $maxFileSize = 0,
        private readonly string $suffix = '.bz2',
    ) {}

    public function objectKey(string $contentPath): string
    {
        return $this->prefix . $contentPath . $this->suffix;
    }

    /**
     * @param  iterable<ScannedFile>  $files
     * @param  array<string, ManifestRecord>  $manifest  Keyed by object key
     * @return PlanEntry[]
     */
    public function plan(iterable $files, array $manifest): array
    {
        /** @var array<string, array{file: ScannedFile, addon: ?string}> $winners */
        $winners = [];
        $entries = [];

        foreach ($files as $file) {
            if (!$this->selection->isSelected($file->path)) {
                continue;
            }

            $mapped = $this->mapper->map($file->path);
            if (!$mapped->isMapped()) {
                continue;
            }

            $key = $this->objectKey($mapped->contentPath);
            $candidate = ['file' => new ScannedFile($mapped->sourcePath, $file->size, $file->mtime), 'addon' => $mapped->addon];

            if (!isset($winners[$key])) {
                $winners[$key] = $candidate;

                continue;
            }

            [$winner, $loser] = $this->prefers($candidate, $winners[$key]) ? [$candidate, $winners[$key]] : [$winners[$key], $candidate];
            $winners[$key] = $winner;
            $entries[] = new PlanEntry(PlanEntry::SKIP, $key, $loser['file']->path, $loser['file']->size, $loser['file']->mtime, PlanEntry::REASON_COLLISION);
        }

        ksort($winners);

        foreach ($winners as $key => $winner) {
            $file = $winner['file'];
            $known = $manifest[$key] ?? null;

            if ($file->size === 0) {
                // Nothing to serve. An object uploaded earlier for this key is removed below.
                $entries[] = new PlanEntry(PlanEntry::SKIP, $key, $file->path, 0, $file->mtime, PlanEntry::REASON_EMPTY);
                unset($winners[$key]);

                continue;
            }

            if ($this->maxFileSize > 0 && $file->size > $this->maxFileSize) {
                $entries[] = new PlanEntry(PlanEntry::SKIP, $key, $file->path, $file->size, $file->mtime, PlanEntry::REASON_TOO_LARGE);
                unset($winners[$key]);

                continue;
            }

            if ($known === null) {
                $action = PlanEntry::UPLOAD_NEW;
            } elseif ($known->size !== $file->size || $known->mtime !== $file->mtime || $known->sourcePath !== $file->path) {
                $action = PlanEntry::UPLOAD_CHANGED;
            } else {
                $action = PlanEntry::UNCHANGED;
            }

            $entries[] = new PlanEntry($action, $key, $file->path, $file->size, $file->mtime);
        }

        foreach ($manifest as $key => $record) {
            if (!isset($winners[$key])) {
                $entries[] = new PlanEntry(PlanEntry::DELETE, $key, $record->sourcePath, $record->size, $record->mtime);
            }
        }

        return $entries;
    }

    /**
     * Loose files beat addon files. Between two addons the alphabetically first one wins,
     * so the result does not depend on the order files were listed in.
     *
     * @param  array{file: ScannedFile, addon: ?string}  $a
     * @param  array{file: ScannedFile, addon: ?string}  $b
     */
    private function prefers(array $a, array $b): bool
    {
        if (($a['addon'] === null) !== ($b['addon'] === null)) {
            return $a['addon'] === null;
        }

        return strcmp($a['file']->path, $b['file']->path) < 0;
    }
}
