<?php

namespace GabeHirakawa\Fastdl\Services;

use App\Enums\NodeJwtScope;
use App\Models\Server;
use App\Models\User;
use App\Repositories\Daemon\DaemonFileRepository;
use App\Services\Nodes\NodeJWTService;
use Carbon\CarbonImmutable;
use Generator;
use GabeHirakawa\Fastdl\Exceptions\FastdlException;
use GabeHirakawa\Fastdl\Sync\PathMapper;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * The only place the plugin talks to Wings. The panel's daemon classes are internal and may
 * change between releases, so everything that depends on them is kept in this one adapter.
 *
 * Used for the folder picker on every node, and for scanning and downloading when a node has
 * no agent and the capped panel relay is used instead.
 */
class WingsFiles
{
    public function __construct(
        private readonly DaemonFileRepository $files,
        private readonly NodeJWTService $jwt,
    ) {}

    /**
     * List one directory.
     *
     * @return array<int, array{name: string, directory: bool, symlink: bool, size: int, mtime: int}>
     */
    public function list(Server $server, string $path): array
    {
        $path = PathMapper::normalize($path);
        if ($path === null) {
            throw FastdlException::make('invalid_path');
        }

        try {
            $response = $this->files->setServer($server)->getDirectory('/' . $path);
        } catch (Throwable $exception) {
            throw FastdlException::make('node_unreachable', ['error' => $exception->getMessage()]);
        }

        if (isset($response['error'])) {
            throw FastdlException::make('node_unreachable', ['error' => is_string($response['error']) ? $response['error'] : json_encode($response['error'])]);
        }

        $entries = [];
        foreach ($response as $item) {
            if (!is_array($item) || !isset($item['name'])) {
                continue;
            }

            $isFile = (bool) ($item['file'] ?? !($item['directory'] ?? false));

            $entries[] = [
                'name' => (string) $item['name'],
                'directory' => !$isFile,
                'symlink' => (bool) ($item['symlink'] ?? false),
                'size' => (int) ($item['size'] ?? 0),
                'mtime' => self::timestamp($item['modified'] ?? null),
            ];
        }

        usort($entries, fn (array $a, array $b) => [$b['directory'], strtolower($a['name'])] <=> [$a['directory'], strtolower($b['name'])]);

        return $entries;
    }

    /**
     * Walk the given paths (files or folders, relative to $base) and yield every regular file
     * as [path relative to $base, size, mtime]. Symlinks are never followed.
     *
     * @param  string[]  $roots
     * @param  callable(string): bool  $descend  Decides whether a folder is entered
     * @return Generator<int, array{0: string, 1: int, 2: int}>
     */
    public function walk(Server $server, string $base, array $roots, callable $descend): Generator
    {
        $parents = [];
        foreach ($roots as $root) {
            $root = PathMapper::normalize($root);
            if ($root === null || $root === '') {
                continue;
            }

            $position = strrpos($root, '/');
            $parents[$position === false ? '' : substr($root, 0, $position)][] = $position === false ? $root : substr($root, $position + 1);
        }

        foreach ($parents as $parent => $names) {
            try {
                $entries = $this->list($server, self::join($base, $parent));
            } catch (FastdlException) {
                // A ticked folder whose parent no longer exists simply has no files.
                continue;
            }

            foreach ($entries as $entry) {
                if ($entry['symlink'] || !in_array($entry['name'], $names, true)) {
                    continue;
                }

                $path = self::join($parent, $entry['name']);
                if (!$entry['directory']) {
                    yield [$path, $entry['size'], $entry['mtime']];
                } elseif ($descend($path)) {
                    yield from $this->walkDirectory($server, $base, $path, $descend, 0);
                }
            }
        }
    }

    /** @return Generator<int, array{0: string, 1: int, 2: int}> */
    private function walkDirectory(Server $server, string $base, string $path, callable $descend, int $depth): Generator
    {
        if ($depth > 32) {
            return;
        }

        foreach ($this->list($server, self::join($base, $path)) as $entry) {
            if ($entry['symlink']) {
                continue;
            }

            $child = self::join($path, $entry['name']);
            if (!$entry['directory']) {
                yield [$child, $entry['size'], $entry['mtime']];
            } elseif ($descend($child)) {
                yield from $this->walkDirectory($server, $base, $child, $descend, $depth + 1);
            }
        }
    }

    /**
     * Download one server file from the node into a local file.
     */
    public function download(Server $server, User $user, string $path, string $destination): void
    {
        $token = $this->jwt
            ->setExpiresAt(CarbonImmutable::now()->addMinutes(30))
            ->setScopes(NodeJwtScope::FileDownload)
            ->setUser($user)
            ->setClaims([
                'file_path' => '/' . ltrim($path, '/'),
                'server_uuid' => $server->uuid,
            ])
            ->handle($server->node, $user->id . $server->uuid);

        $response = Http::timeout(3600)
            ->connectTimeout(10)
            ->sink($destination)
            ->get($server->node->getConnectionAddress() . '/download/file', ['token' => $token->toString()]);

        if (!$response->successful()) {
            // The destination now holds the error body. The caller overwrites or discards it.
            throw FastdlException::make('download_failed', ['status' => $response->status()]);
        }
    }

    /**
     * Read a small text file. Returns null when it does not exist.
     */
    public function read(Server $server, string $path, int $maxBytes = 1048576): ?string
    {
        try {
            return $this->files->setServer($server)->getContent('/' . ltrim($path, '/'), $maxBytes);
        } catch (\Illuminate\Contracts\Filesystem\FileNotFoundException $exception) {
            return null;
        } catch (Throwable $exception) {
            throw FastdlException::make('node_unreachable', ['error' => $exception->getMessage() ?: class_basename($exception)]);
        }
    }

    /**
     * Create or replace a small text file on the server.
     */
    public function write(Server $server, string $path, string $content): void
    {
        try {
            $this->files->setServer($server)->putContent('/' . ltrim($path, '/'), $content);
        } catch (Throwable $exception) {
            throw FastdlException::make('node_unreachable', ['error' => $exception->getMessage() ?: class_basename($exception)]);
        }
    }

    public static function join(string ...$parts): string
    {
        return implode('/', array_filter(array_map(fn (string $part) => trim($part, '/'), $parts), fn (string $part) => $part !== ''));
    }

    private static function timestamp(mixed $value): int
    {
        if (!is_string($value) || $value === '') {
            return 0;
        }

        try {
            return max(0, Carbon::parse($value)->getTimestamp());
        } catch (Throwable) {
            return 0;
        }
    }
}
