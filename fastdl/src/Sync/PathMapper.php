<?php

namespace GabeHirakawa\Fastdl\Sync;

/**
 * Maps file paths relative to the game directory (e.g. "addons/m9k/models/x.mdl")
 * to the content path clients request (e.g. "models/x.mdl").
 */
final class PathMapper
{
    public function __construct(private readonly GameProfile $profile) {}

    /**
     * Split and validate a relative path. Returns null for anything that tries to leave its root.
     *
     * @return string[]|null
     */
    public static function segments(string $path): ?array
    {
        if (str_contains($path, "\0") || str_contains($path, '\\')) {
            return null;
        }

        $segments = [];
        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }

            if ($segment === '..') {
                return null;
            }

            $segments[] = $segment;
        }

        return $segments;
    }

    public static function normalize(string $path): ?string
    {
        $segments = self::segments($path);

        return $segments === null ? null : implode('/', $segments);
    }

    public function map(string $sourcePath): MappedFile
    {
        $segments = self::segments($sourcePath);
        if ($segments === null || $segments === []) {
            return MappedFile::skipped($sourcePath, MappedFile::SKIP_INVALID);
        }

        $normalized = implode('/', $segments);
        $addon = null;

        if ($this->profile->addonDir !== null && strtolower($segments[0]) === $this->profile->addonDir) {
            // addons/<name>/<content folder>/<file>
            if (count($segments) < 4) {
                return MappedFile::skipped($normalized, MappedFile::SKIP_NOT_CONTENT);
            }

            $addon = $segments[1];
            $segments = array_slice($segments, 2);
        }

        if ($this->profile->isNever($segments[0])) {
            return MappedFile::skipped($normalized, MappedFile::SKIP_NEVER);
        }

        if (count($segments) < 2 || !$this->profile->isContentFolder($segments[0])) {
            return MappedFile::skipped($normalized, MappedFile::SKIP_NOT_CONTENT);
        }

        if ($this->profile->isBlockedExtension(end($segments))) {
            return MappedFile::skipped($normalized, MappedFile::SKIP_BLOCKED_EXTENSION);
        }

        return MappedFile::mapped($normalized, implode('/', $segments), $addon);
    }
}
