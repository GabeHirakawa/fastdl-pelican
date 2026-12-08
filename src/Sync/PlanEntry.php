<?php

namespace GabeHirakawa\Fastdl\Sync;

/**
 * One decision the planner made about a file or a stored object.
 */
final class PlanEntry
{
    public const UPLOAD_NEW = 'new';

    public const UPLOAD_CHANGED = 'changed';

    public const UNCHANGED = 'unchanged';

    public const DELETE = 'delete';

    public const SKIP = 'skip';

    public const REASON_TOO_LARGE = 'too_large';

    public const REASON_COLLISION = 'collision';

    public const REASON_EMPTY = 'empty';

    public function __construct(
        public readonly string $action,
        public readonly string $objectKey,
        public readonly ?string $sourcePath,
        public readonly int $size = 0,
        public readonly int $mtime = 0,
        public readonly ?string $reason = null,
    ) {}

    public function isUpload(): bool
    {
        return $this->action === self::UPLOAD_NEW || $this->action === self::UPLOAD_CHANGED;
    }
}
