<?php

namespace GabeHirakawa\Fastdl\Providers;

use GabeHirakawa\Fastdl\Http\Middleware\AuthenticateAgent;
use Illuminate\Foundation\Support\Providers\RouteServiceProvider;
use Illuminate\Support\Facades\Route;

class FastdlRoutesProvider extends RouteServiceProvider
{
    public function boot(): void
    {
        $this->routes(function () {
            Route::prefix('/api/fastdl/agent')
                ->middleware([AuthenticateAgent::class, 'throttle:1200,1'])
                ->group(plugin_path('fastdl', 'routes/agent.php'));
        });
    }
}
