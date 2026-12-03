<?php

namespace Starsnet\Project\TcgBid;

use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Facades\Route;

class ProjectServiceProvider extends ServiceProvider
{
    protected $namespace = 'Starsnet\Project\TcgBid\App\Http\Controllers';
    protected $routePrefix = 'tcg-bid';

    public function register()
    {
        $this->loadRoutesFrom(__DIR__ . '/routes/api.php');
    }

    public function boot()
    {
        $this->loadViewsFrom(__DIR__ . '/resources/views', 'tcg-bid');

        if ($this->app->runningInConsole()) {
            $this->commands([
                \Starsnet\Project\TcgBid\App\Console\Commands\CleanupTemporaryUsersCommand::class,
            ]);
        }
    }

    protected function loadRoutesFrom($path): void
    {
        Route::middleware('api')
            ->namespace($this->namespace)
            ->prefix('api')
            ->group(function () {
                // Admin routes
                Route::prefix('admin/' . $this->routePrefix)
                    ->namespace('Admin')
                    ->group(__DIR__ . '/routes/api/admin.php');
                // Customer routes
                Route::prefix('customer/' . $this->routePrefix)
                    ->namespace('Customer')
                    ->group(__DIR__ . '/routes/api/customer.php');
                // Email routes
                Route::prefix('email/' . $this->routePrefix)
                    ->namespace('Email')
                    ->group(__DIR__ . '/routes/api/email.php');
            });
    }
}
