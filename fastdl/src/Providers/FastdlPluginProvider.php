<?php

namespace GabeHirakawa\Fastdl\Providers;

use App\Models\Role;
use App\Models\Server;
use App\Models\Subuser;
use GabeHirakawa\Fastdl\Console\Commands\HousekeepingCommand;
use GabeHirakawa\Fastdl\Models\Agent;
use GabeHirakawa\Fastdl\Models\ServerConfig;
use GabeHirakawa\Fastdl\Models\StorageTarget;
use GabeHirakawa\Fastdl\Policies\AgentPolicy;
use GabeHirakawa\Fastdl\Policies\StorageTargetPolicy;
use GabeHirakawa\Fastdl\Services\ProfileRepository;
use GabeHirakawa\Fastdl\Services\RunService;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\ServiceProvider;

class FastdlPluginProvider extends ServiceProvider
{
    public const PERMISSION_READ = 'fastdl.read';

    public const PERMISSION_UPDATE = 'fastdl.update';

    public const PERMISSION_SYNC = 'fastdl.sync';

    public const PERMISSION_STORAGE = 'fastdl.storage';

    public function register(): void
    {
        $this->app->singleton(ProfileRepository::class);
        $this->app->singleton(RunService::class);

        // Admin role permissions for shared storage and node agents.
        Role::registerCustomDefaultPermissions('fastdl_storage');
        Role::registerCustomModelIcon('fastdl_storage', 'tabler-bucket');
        Role::registerCustomDefaultPermissions('fastdl_agent');
        Role::registerCustomModelIcon('fastdl_agent', 'tabler-plug-connected');

        // Subuser permissions for the FastDL page of a server.
        Subuser::registerCustomPermissions('fastdl', ['read', 'update', 'sync', 'storage'], 'fastdl::permissions', 'tabler-cloud-upload');
    }

    public function boot(): void
    {
        Gate::policy(StorageTarget::class, StorageTargetPolicy::class);
        Gate::policy(Agent::class, AgentPolicy::class);

        Server::resolveRelationUsing('fastdlConfig', fn (Server $server) => $server->hasOne(ServerConfig::class, 'server_id', 'id'));

        Schedule::command(HousekeepingCommand::class)->everyFiveMinutes()->withoutOverlapping();

        $this->registerActivityLines();
    }

    /**
     * The panel looks activity names up in its own "activity" translation group,
     * so ours are added to that group. The group is loaded first, because adding
     * lines to a group that is not loaded yet would hide the panel's own lines.
     */
    private function registerActivityLines(): void
    {
        $this->callAfterResolving('translator', function ($translator) {
            $lines = [];
            foreach ((array) $translator->get('fastdl::strings.activity', [], 'en') as $event => $text) {
                $lines['activity.server.fastdl.' . $event] = $text;
            }

            foreach (array_unique([$translator->getFallback(), 'en']) as $locale) {
                $translator->load('*', 'activity', $locale);
                $translator->addLines($lines, $locale);
            }
        });
    }
}
