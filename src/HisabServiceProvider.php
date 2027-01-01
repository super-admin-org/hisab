<?php

namespace SuperAdmin\Admin\Hisab;

use Illuminate\Support\Facades\DB as Databases;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use OpenHisab\EmbeddedLedger;
use OpenHisab\Ledger;
use OpenHisab\Setup\ChartInstaller;
use OpenHisab\Setup\PackInstaller;
use OpenHisab\Setup\RuleLoader;
use OpenHisab\Support\Db;

class HisabServiceProvider extends ServiceProvider
{
    public const SPEC = __DIR__.'/../spec';

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/hisab.php', 'hisab');

        $this->app->scoped(CurrentCompany::class, fn () => new CurrentCompany(self::db()));
        $this->app->scoped(Chart::class, fn ($app) => new Chart(self::db(), $app->make(CurrentCompany::class)));

        $this->app->scoped(Books::class, fn ($app) => new Books(self::db(), $app->make(CurrentCompany::class), $app->make(Ledger::class)));

        // An application may bind its own, for example with another spec folder.
        if (! $this->app->bound(Ledger::class)) {
            $this->app->scoped(Ledger::class, fn () => new EmbeddedLedger(self::db(), self::SPEC));
        }
        $this->app->bindIf(ChartInstaller::class, fn () => new ChartInstaller(self::db(), self::SPEC));
        $this->app->bindIf(RuleLoader::class, fn () => new RuleLoader(self::db()));
        $this->app->bindIf(PackInstaller::class, fn ($app) => new PackInstaller(
            self::db(), self::SPEC, $app->make(ChartInstaller::class), $app->make(RuleLoader::class)));
    }

    public function boot(): void
    {
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'hisab');
        $this->loadJsonTranslationsFrom(__DIR__.'/../lang');

        if ($this->app->runningInConsole()) {
            $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
            $this->publishes([__DIR__.'/../config/hisab.php' => config_path('hisab.php')], 'hisab-config');
            $this->commands([Console\CompanyCommand::class, Console\CheckCommand::class]);
        }

        if (Screens::inSuperAdmin()) {
            Hisab::boot();
            Manuals::register();
        } elseif (config('hisab.web.enabled') && ! $this->app->routesAreCached()) {
            Route::group([
                'prefix' => config('hisab.web.prefix'),
                'middleware' => config('hisab.web.middleware'),
            ], fn ($router) => Screens::routes($router));
        }

        if (config('hisab.public.enabled') && ! $this->app->routesAreCached()) {
            Route::group(['middleware' => config('hisab.public.middleware')], fn ($router) => Screens::publicRoutes($router));
        }
    }

    public static function db(): Db
    {
        return Db::on(Databases::connection(config('hisab.connection')));
    }
}
