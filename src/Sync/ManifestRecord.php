<?php

namespace GabeHirakawa\Fastdl\Sync;

/**
 * What the manifest remembers about an object this server uploaded earlier.
 */
final class ManifestRecord
{
    public function __construct(
        public readonly string $objectKey,
        public readonly string $sourcePath,
        public readonly int $size,
        public readonly int $mtime,
    ) {}
}
