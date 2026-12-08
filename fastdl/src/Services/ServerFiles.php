<?php

namespace GabeHirakawa\Fastdl\Services;

use App\Models\Server;
use GabeHirakawa\Fastdl\Models\ServerConfig;
use GabeHirakawa\Fastdl\Models\StorageTarget;
use GabeHirakawa\Fastdl\Models\SyncedObject;
use GabeHirakawa\Fastdl\Sync\ConfigLine;
use GabeHirakawa\Fastdl\Sync\KeyLayout;
use GabeHirakawa\Fastdl\Sync\ResourceList;
use Throwable;

/**
 * The two optional files the plugin can keep up to date inside a server:
 * the Lua download list and the sv_downloadurl line. Both are off by default.
 *
 * Nothing is written unless an option is on, or was on and now has to be undone.
 */
class ServerFiles
{
    public function __construct(
        private readonly WingsFiles $wings,
        private readonly ProfileRepository $profiles,
        private readonly RunService $runs,
    ) {}

    /**
     * Bring both files in line with the server's settings and manifest.
     *
     * @return string[] Problems worth showing to the user. Empty when all went well.
     */
    public function apply(Server $server): array
    {
        $config = ServerConfig::query()->where('server_id', $server->id)->first();
        if ($config === null) {
            return [];
        }

        $problems = [];

        foreach (['resourceList', 'downloadUrl'] as $step) {
            try {
                $problem = $this->{$step}($server, $config);
                if ($problem !== null) {
                    $problems[] = $problem;
                }
            } catch (Throwable $exception) {
                $problems[] = trans('fastdl::strings.extras.' . ($step === 'resourceList' ? 'resource_list_failed' : 'download_url_failed'), ['error' => $exception->getMessage()]);
            }
        }

        return $problems;
    }

    private function resourceList(Server $server, ServerConfig $config): ?string
    {
        $profile = $this->profiles->find($config->profile);
        $target = $config->storage_target_id ? StorageTarget::query()->find($config->storage_target_id) : null;
        $wanted = $config->write_resource_list && $profile?->resourceList !== null && $target !== null;
        $path = $wanted ? WingsFiles::join($profile->gameDir, $profile->resourceList) : null;

        // Undo a list written earlier when the option is off, or when the game changed
        // and the list now belongs somewhere else. Clients then stop asking for those files.
        if ($config->resource_list_path !== null && $config->resource_list_path !== $path) {
            $this->wings->write($server, $config->resource_list_path, ResourceList::renderDisabled());
            $config->forceFill(['resource_list_hash' => null, 'resource_list_path' => null])->save();
        }

        if (!$wanted) {
            return null;
        }

        $prefix = $this->runs->prefixFor($server, $target, $profile);

        $keys = SyncedObject::query()
            ->where('server_id', $server->id)
            ->where('storage_target_id', $target->id)
            ->pluck('object_key');

        $paths = ResourceList::paths($keys->map(function (string $key) use ($prefix) {
            $content = str_starts_with($key, $prefix) ? substr($key, strlen($prefix)) : $key;

            return str_ends_with($content, '.bz2') ? substr($content, 0, -4) : $content;
        }), $profile->resourceListSkip);

        $content = ResourceList::render($paths);
        $hash = hash('sha256', $content);

        if ($hash !== $config->resource_list_hash || $config->resource_list_path !== $path) {
            $this->wings->write($server, $path, $content);
            $config->forceFill(['resource_list_hash' => $hash, 'resource_list_path' => $path])->save();
        }

        return count($paths) > ResourceList::SOFT_LIMIT
            ? trans('fastdl::strings.extras.resource_list_large', ['count' => count($paths), 'limit' => ResourceList::SOFT_LIMIT])
            : null;
    }

    private function downloadUrl(Server $server, ServerConfig $config): ?string
    {
        $profile = $this->profiles->find($config->profile);
        $target = $config->storage_target_id ? StorageTarget::query()->find($config->storage_target_id) : null;

        $url = $config->set_download_url && $profile?->configFile !== null && $target !== null
            ? KeyLayout::downloadUrl($target->public_url, $this->runs->prefixFor($server, $target, $profile))
            : null;
        $path = $url !== null ? WingsFiles::join($profile->gameDir, $profile->configFile) : null;

        if ($url === $config->download_url_written && $path === $config->download_url_path) {
            return null;
        }

        // Take the line out of the file it was written to before, when the option
        // is off or the game changed and the config file is a different one now.
        if ($config->download_url_path !== null && $config->download_url_path !== $path) {
            $old = $this->wings->read($server, $config->download_url_path);
            if ($old !== null && ($cleaned = ConfigLine::remove($old)) !== $old) {
                $this->wings->write($server, $config->download_url_path, $cleaned);
            }

            $config->forceFill(['download_url_written' => null, 'download_url_path' => null])->save();
        }

        if ($url === null) {
            return null;
        }

        $current = $this->wings->read($server, $path) ?? '';
        $updated = ConfigLine::set($current, $url);

        if ($updated !== $current) {
            $this->wings->write($server, $path, $updated);
        }

        $config->forceFill(['download_url_written' => $url, 'download_url_path' => $path])->save();

        return null;
    }
}
