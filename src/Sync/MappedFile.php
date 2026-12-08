<?php

namespace GabeHirakawa\Fastdl\Sync;

/**
 * The result of mapping one file on the server to its place in the bucket.
 */
final class MappedFile
{
    public const SKIP_NOT_CONTENT = 'not_content';

    public const SKIP_NEVER = 'never';

    public const SKIP_BLOCKED_EXTENSION = 'blocked_extension';

    public const SKIP_INVALID = 'invalid_path';

    private function __construct(
        public readonly string $sourcePath,
        public readonly ?string $contentPath,
        public readonly ?string $addon,
        public readonly ?string $skipReason,
    ) {}

    public static function mapped(string $sourcePath, string $contentPath, ?string $addon): self
    {
        return new self($sourcePath, $contentPath, $addon, null);
    }

    public static function skipped(string $sourcePath, string $reason): self
    {
        return new self($sourcePath, null, null, $reason);
    }

    public function isMapped(): bool
    {
        return $this->contentPath !== null;
    }
}
