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
        $this->mergeConfigFrom(__DIR__ . '/../config/cardbase.php', 'cardbase');
        $this->loadRoutesFrom(__DIR__ . '/routes/api.php');
        $this->registerCardbaseRoutes();
    }

    public function boot()
    {
        $this->loadViewsFrom(__DIR__ . '/resources/views', 'tcg-bid');

        if ($this->app->runningInConsole()) {
            $this->commands([
                \Starsnet\Project\TcgBid\App\Console\Commands\CleanupTemporaryUsersCommand::class,
                \StarsNet\Project\TcgBid\App\Console\Commands\CardbaseSyncLots::class,
                \StarsNet\Project\TcgBid\App\Console\Commands\CardbasePullEvents::class,
            ]);
        }

        $sync = function (object $form): void {
            if (!$form->wasRecentlyCreated && !$form->wasChanged('reply_status')) {
                return;
            }
            app(\StarsNet\Project\TcgBid\App\Cardbase\CustomerSync::class)->push($form);
        };
        // Nuxt admin and the Next.js customer save the Paraqon model. The tcg-bid routes save this copy.
        \Starsnet\Project\Paraqon\App\Models\AuctionRegistrationRequest::saved($sync);
        \Starsnet\Project\TcgBid\App\Models\AuctionRegistrationRequest::saved($sync);
    }

    protected function registerCardbaseRoutes(): void
    {
        Route::middleware('api')
            ->prefix('api')
            ->group(function () {
                // Cardbase calls this directly. No member or staff token.
                Route::post('/partner/events', [\StarsNet\Project\TcgBid\App\Http\Controllers\Partner\CardbaseWebhookController::class, 'handle']);
                Route::get('/customer/cardbase/lots/{auction_lot_id}/ceiling', [\StarsNet\Project\TcgBid\App\Http\Controllers\Customer\CardbaseCeilingController::class, 'show'])
                    ->middleware('auth:api');
                Route::post('/customer/cardbase/lots/{auction_lot_id}/book', [\StarsNet\Project\TcgBid\App\Http\Controllers\Customer\CardbaseBookController::class, 'store'])
                    ->middleware('auth:api');
            });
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
