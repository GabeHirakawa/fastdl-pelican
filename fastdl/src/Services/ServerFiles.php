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

        if (!$wanted) {
            // Undo a list that was written earlier, so clients stop asking for those files.
            if ($config->resource_list_hash !== null && $profile?->resourceList !== null) {
                $this->wings->write($server, WingsFiles::join($profile->gameDir, $profile->resourceList), ResourceList::renderDisabled());
            }

            if ($config->resource_list_hash !== null) {
                $config->forceFill(['resource_list_hash' => null])->save();
            }

            return null;
        }

        $prefix = $this->runs->prefixFor($server, $target, $profile);

        $keys = SyncedObject::query()
            ->where('server_id', $server->id)
            ->where('storage_target_id', $target->id)
            ->pluck('object_key');

        $paths = ResourceList::paths($keys->map(function (string $key) use ($prefix) {
            $path = str_starts_with($key, $prefix) ? substr($key, strlen($prefix)) : $key;

            return str_ends_with($path, '.bz2') ? substr($path, 0, -4) : $path;
        }), $profile->resourceListSkip);

        $content = ResourceList::render($paths);
        $hash = hash('sha256', $content);

        if ($hash !== $config->resource_list_hash) {
            $this->wings->write($server, WingsFiles::join($profile->gameDir, $profile->resourceList), $content);
            $config->forceFill(['resource_list_hash' => $hash])->save();
        }

        return count($paths) > ResourceList::SOFT_LIMIT
            ? trans('fastdl::strings.extras.resource_list_large', ['count' => count($paths), 'limit' => ResourceList::SOFT_LIMIT])
            : null;
    }

    private function downloadUrl(Server $server, ServerConfig $config): ?string
    {
        $profile = $this->profiles->find($config->profile);
        if ($profile?->configFile === null) {
            return null;
        }

        $target = $config->storage_target_id ? StorageTarget::query()->find($config->storage_target_id) : null;
        $url = $config->set_download_url && $target !== null
            ? KeyLayout::downloadUrl($target->public_url, $this->runs->prefixFor($server, $target, $profile))
            : null;

        if ($url === $config->download_url_written) {
            return null;
        }

        $path = WingsFiles::join($profile->gameDir, $profile->configFile);
        $current = $this->wings->read($server, $path) ?? '';
        $updated = $url === null ? ConfigLine::remove($current) : ConfigLine::set($current, $url);

        if ($updated !== $current) {
            $this->wings->write($server, $path, $updated);
        }

        $config->forceFill(['download_url_written' => $url])->save();

        return null;
    }
}
