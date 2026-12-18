<?php

declare(strict_types=1);

namespace ThomasDiLuccio\LangfuseBridge;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Env;
use Illuminate\Support\ServiceProvider;
use Laravel\Ai\Events\PromptingAgent;
use ThomasDiLuccio\LangfuseBridge\Console\SyncModelPricesCommand;
use ThomasDiLuccio\LangfuseBridge\Http\HttpGenerations;
use ThomasDiLuccio\LangfuseBridge\LaravelAi\AgentTraces;
use ThomasDiLuccio\LangfuseBridge\LaravelAi\NamingSubscriber;

class LangfuseBridgeServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/langfuse-bridge.php', 'langfuse-bridge');

        $this->app->singleton(Conventions::class);
        $this->app->singleton(PromptVersion::class);
        $this->app->singleton(Tasks::class);
        $this->app->singleton(HttpGenerations::class);

        $this->hideMachineDetails();
        $this->nameLaravelAiTraces();

        // Before any provider boots, so the Langfuse package reads the name
        // when it builds its config, and after every config value is set.
        $this->app->booting(fn () => $this->nameService());
    }

    public function boot(): void
    {
        PendingRequest::macro('traced', function (?string $task = null): PendingRequest {
            /** @var PendingRequest $this */
            return $this->withMiddleware(app(HttpGenerations::class)->middleware($task));
        });

        $this->publishes([
            __DIR__.'/../config/langfuse-bridge.php' => config_path('langfuse-bridge.php'),
        ], 'langfuse-bridge-config');

        if ($this->app->runningInConsole()) {
            $this->commands([SyncModelPricesCommand::class]);
        }
    }

    /**
     * Gives laravel/ai runs the app's trace names, by swapping the Langfuse
     * package's subscriber for NamingSubscriber. The package binds its own
     * class when it boots, so the swap waits until every provider has booted;
     * events resolve the subscriber when they fire, which is later still.
     */
    private function nameLaravelAiTraces(): void
    {
        if (! class_exists(PromptingAgent::class)) {
            return;
        }

        $this->app->singleton(AgentTraces::class);

        $this->app->booted(fn () => NamingSubscriber::bind($this->app));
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
