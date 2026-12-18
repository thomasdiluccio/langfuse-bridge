<?php

declare(strict_types=1);

namespace ThomasDiLuccio\LangfuseBridge;

use Illuminate\Support\Env;
use Illuminate\Support\ServiceProvider;
use ThomasDiLuccio\LangfuseBridge\Console\SyncModelPricesCommand;

class LangfuseBridgeServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/langfuse-bridge.php', 'langfuse-bridge');

        $this->app->singleton(Conventions::class);

        $this->hideMachineDetails();

        // Before any provider boots, so the Langfuse package reads the name
        // when it builds its config, and after every config value is set.
        $this->app->booting(fn () => $this->nameService());
    }

    public function boot(): void
    {
        $this->publishes([
            __DIR__.'/../config/langfuse-bridge.php' => config_path('langfuse-bridge.php'),
        ], 'langfuse-bridge-config');

        if ($this->app->runningInConsole()) {
            $this->commands([SyncModelPricesCommand::class]);
        }
    }

    /**
     * Keeps only the SDK and environment resource detectors, unless the app
     * set OTEL_PHP_DETECTORS itself. Runs before the first span is created,
     * which is when the OpenTelemetry SDK reads the setting.
     */
    private function hideMachineDetails(): void
    {
        if (! $this->app->make('config')->get('langfuse-bridge.hide_machine_details')) {
            return;
        }

        if (filled(Env::get('OTEL_PHP_DETECTORS'))) {
            return;
        }

        $_SERVER['OTEL_PHP_DETECTORS'] = 'env,sdk';
        putenv('OTEL_PHP_DETECTORS=env,sdk');
    }

    /**
     * The OpenTelemetry service name defaults to APP_NAME through the
     * Langfuse package; the bridge's app name is shorter and stable.
     */
    private function nameService(): void
    {
        if (filled(Env::get('LANGFUSE_SERVICE_NAME'))) {
            return;
        }

        $config = $this->app->make('config');
        $config->set('langfuse.service_name', (new Conventions($config))->app());
    }
}
