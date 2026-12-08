<?php

namespace GabeHirakawa\Fastdl\Sync;

/**
 * One file found on the server, relative to the game directory.
 */
final class ScannedFile
{
    public function __construct(
        public readonly string $path,
        public readonly int $size,
        public readonly int $mtime,
    ) {}
}
