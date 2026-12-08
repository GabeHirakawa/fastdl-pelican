<?php

namespace GabeHirakawa\Fastdl\Sync;

/**
 * Describes where a game keeps downloadable content and how it maps into the bucket.
 */
final class GameProfile
{
    /**
     * @param  string[]  $folders  Content folders FastDL can serve, relative to the game directory
     * @param  string[]  $never  Top-level folders that are never listed or uploaded
     * @param  string[]  $blockExtensions  File extensions that are never uploaded
     * @param  string[]  $eggMatch  Lower-case fragments matched against the egg name and tags
     * @param  ?string  $resourceList  Where the Lua download list is written, when the game supports one
     * @param  string[]  $resourceListSkip  Content folders left out of the Lua download list
     * @param  ?string  $configFile  The config file that can carry sv_downloadurl
     */
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly string $gameDir,
        public readonly array $folders,
        public readonly ?string $addonDir = null,
        public readonly array $never = [],
        public readonly array $blockExtensions = [],
        public readonly array $eggMatch = [],
        public readonly ?string $resourceList = null,
        public readonly array $resourceListSkip = [],
        public readonly ?string $configFile = null,
    ) {}

    /** @param array<string, mixed> $data */
    public static function fromArray(string $id, array $data): self
    {
        $lower = fn (array $values): array => array_values(array_map(fn ($value) => strtolower((string) $value), $values));

        return new self(
            id: $id,
            name: (string) ($data['name'] ?? $id),
            gameDir: trim((string) ($data['game_dir'] ?? ''), '/'),
            folders: $lower($data['folders'] ?? []),
            addonDir: isset($data['addon_dir']) ? strtolower(trim((string) $data['addon_dir'], '/')) : null,
            never: $lower($data['never'] ?? []),
            blockExtensions: $lower($data['block_ext'] ?? []),
            eggMatch: $lower($data['egg_match'] ?? []),
            resourceList: self::relativeFile($data['resource_list'] ?? null),
            resourceListSkip: $lower($data['resource_list_skip'] ?? []),
            configFile: self::relativeFile($data['config_file'] ?? null),
        );
    }

    private static function relativeFile(mixed $value): ?string
    {
        $value = is_string($value) ? PathMapper::normalize($value) : null;

        return $value === null || $value === '' ? null : $value;
    }

    public function isContentFolder(string $segment): bool
    {
        return in_array(strtolower($segment), $this->folders, true);
    }

    public function isNever(string $segment): bool
    {
        return in_array(strtolower($segment), $this->never, true);
    }

    public function isBlockedExtension(string $path): bool
    {
        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));

        return $extension === '' || in_array($extension, $this->blockExtensions, true);
    }

    /**
     * Whether a folder (relative to the game directory) may be shown as selectable in the picker.
     * Files are judged by PathMapper, this only greys out whole folders that can never hold content.
     */
    public function isBrowsable(string $relativePath): bool
    {
        $segments = PathMapper::segments($relativePath);
        if ($segments === null || $segments === []) {
            return $segments !== null;
        }

        $first = strtolower($segments[0]);
        if ($this->addonDir !== null && $first === $this->addonDir) {
            // addons, addons/<name>, addons/<name>/<content folder>/...
            if (count($segments) < 3) {
                return true;
            }

            return $this->isContentFolder($segments[2]);
        }

        return $this->isContentFolder($segments[0]);
    }

    /** @param string[] $haystack Lower-case egg name and tags */
    public function matchesEgg(array $haystack): bool
    {
        foreach ($this->eggMatch as $needle) {
            foreach ($haystack as $value) {
                if ($needle !== '' && str_contains($value, $needle)) {
                    return true;
                }
            }
        }

        return false;
    }
}
