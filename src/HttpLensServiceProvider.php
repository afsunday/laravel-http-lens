<?php

namespace Afsunday\HttpLens;

use Afsunday\HttpLens\Commands\CleanCommand;
use GuzzleHttp\Client;
use Illuminate\Support\Carbon;
use Illuminate\Support\ServiceProvider;

class HttpLensServiceProvider extends ServiceProvider
{
    /**
     * Bootstrap any application services.
     *
     * @return void
     */
    public function boot()
    {
        HttpLens::boot();

        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__ . '/../config/httplens.php' => config_path('httplens.php'),
            ], 'config');

            $migrationNames = [
                'create_spy_http_logs_table.php',
                'add_duration_ms_to_spy_http_logs_table.php',
            ];
            $migrationPaths = [];
            $time = now();
            foreach ($migrationNames as $migrationName) {
                $migrationPaths[__DIR__ . '/../database/migrations/' . $migrationName . '.stub'] = $this->getMigrationFileName($migrationName, $time->addSecond());
            }

            $this->publishes($migrationPaths, 'migrations');

            $this->commands([
                CleanCommand::class,
            ]);
        }

        $this->loadViewsFrom(__DIR__ . '/../resources/views', 'httplens');

        if (config('httplens.dashboard.enabled')) {
            $this->loadRoutesFrom(__DIR__ . '/../routes/web.php');
            $this->publishes([
                __DIR__ . '/../resources/views' => resource_path('views/vendor/httplens'),
            ], 'httplens-views');
        }
    }

    /**
     * Register any application services.
     *
     * @return void
     */
    public function register()
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/httplens.php', 'httplens');

        if (config('httplens.guzzle.enabled', true)) {
            $this->app->singletonIf(Client::class, function ($app) {
                return new Client([
                    'handler' => HttpLens::handlerStack(),
                ]);
            });
        }
    }

    protected function getMigrationFileName(string $file, Carbon $time): string
    {
        foreach (glob(database_path('migrations/*_' . $file)) as $existing) {
            return $existing;
        }

        return database_path('migrations/' . $time->format('Y_m_d_His') . '_' . $file);
    }
}
