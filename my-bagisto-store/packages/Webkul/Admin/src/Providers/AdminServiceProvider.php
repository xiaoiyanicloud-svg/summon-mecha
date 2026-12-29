<?php

namespace Webkul\Admin\Providers;

use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Webkul\Core\Http\Middleware\PreventRequestsDuringMaintenance;

class AdminServiceProvider extends ServiceProvider
{
    /**
     * Register services.
     */
    public function register(): void
    {
        $this->registerConfig();
    }

    /**
     * Bootstrap services.
     */
    public function boot(): void
    {
        if (\Webkul\Admin\Services\Regional\AdminInstallation::enabled()) {
            $regionalRegistry = true;
            $this->app['config']->set('admin.regional_acl', require dirname(__DIR__).'/Config/acl.php');
            $this->app['config']->set('admin.regional_menu', require dirname(__DIR__).'/Config/menu.php');
            $this->app['events']->listen([
                \Illuminate\Auth\Events\Logout::class,
                \Illuminate\Auth\Events\CurrentDeviceLogout::class,
            ], [\Webkul\Admin\Services\Regional\AdminSessions::class, 'logout']);
            $group = $this->app['router']->getMiddlewareGroups()['web'] ?? [];
            $session = array_search(\Illuminate\Session\Middleware\StartSession::class, $group, true);
            if ($session !== false) {
                $group[$session] = \Webkul\Admin\Http\Middleware\RegionalApiSession::class;
                $group[] = PreventRequestsDuringMaintenance::class;
                $group[] = \Webkul\Admin\Http\Middleware\RegionalAuthorization::class;
                Route::middleware($group)
                    ->prefix(config('app.admin_url').'/regional/v1')
                    ->name('admin.regional.')
                    ->group(__DIR__.'/../Routes/regional.php');
            }
        }

        if ($this->app->bound(\Webkul\Admin\Services\Regional\AdminHttp::class)) {
            Route::middleware(['web', PreventRequestsDuringMaintenance::class])
                ->prefix(config('app.admin_url'))
                ->name('admin.regional.')
                ->group(__DIR__.'/../Routes/workspace.php');
        } else {
            Route::middleware(['web', PreventRequestsDuringMaintenance::class])->group(__DIR__.'/../Routes/web.php');
        }

        $this->loadTranslationsFrom(__DIR__.'/../Resources/lang', 'admin');

        $this->loadViewsFrom(__DIR__.'/../Resources/views', 'admin');

        Blade::anonymousComponentPath(__DIR__.'/../Resources/views/components', 'admin');

        $this->app->register(EventServiceProvider::class);
    }

    /**
     * Register package config.
     */
    protected function registerConfig(): void
    {
        $this->mergeConfigFrom(
            dirname(__DIR__).'/Config/menu.php',
            'menu.admin'
        );

        $this->mergeConfigFrom(
            dirname(__DIR__).'/Config/acl.php',
            'acl'
        );

        $this->mergeConfigFrom(
            dirname(__DIR__).'/Config/system.php',
            'core'
        );
    }
}
