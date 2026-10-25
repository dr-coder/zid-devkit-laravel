<?php

namespace ZidDevKit\Laravel;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\ServiceProvider;

class ZidServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/zid.php', 'zid');
        $this->app->singleton(Zid::class);
        $this->app->singleton(ZidOAuth::class);
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        $this->loadTranslationsFrom(__DIR__.'/../resources/lang', 'zid');
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'zid');

        if (config('zid.routes', true)) {
            $this->loadRoutesFrom(__DIR__.'/../routes/zid.php');
            // Iframe POSTs authenticate with the encrypted context token (Safari drops cookies in the Zid iframe).
            if (method_exists(ValidateCsrfToken::class, 'except')) {
                ValidateCsrfToken::except([trim((string) config('zid.prefix', 'zid'), '/').'/embedded/*']);
            }
        }

        if ($this->app->runningInConsole()) {
            $this->publishes([__DIR__.'/../config/zid.php' => config_path('zid.php')], 'zid-config');
            $this->publishes([__DIR__.'/../resources/views' => resource_path('views/vendor/zid')], 'zid-views');
            $this->publishes([__DIR__.'/../resources/lang' => $this->app->langPath('vendor/zid')], 'zid-lang');
            $this->publishes([__DIR__.'/../database/migrations' => database_path('migrations')], 'zid-migrations');
            $this->commands([
                Console\InstallCommand::class,
                Console\RefreshTokensCommand::class,
                Console\LocalCommand::class,
                Console\ReadyCommand::class,
                Console\PurgeCommand::class,
                Console\ExportCommand::class,
                Console\RotateWebhooksCommand::class,
            ]);
        }

        if (config('zid.schedule_refresh', true)) {
            $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
                $schedule->command('zid:refresh-tokens')->dailyAt('03:15')->withoutOverlapping();
                $schedule->command('model:prune', ['--model' => [Models\ZidWebhookEvent::class, Models\ZidError::class]])->dailyAt('03:45');
                $schedule->command('zid:purge')->dailyAt('04:05');
            });
        }
    }
}
