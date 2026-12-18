<?php

declare(strict_types=1);

namespace ThomasDiLuccio\LangfuseBridge\Tests;

use Laravel\Ai\AiServiceProvider;

/**
 * Langfuse's laravel/ai tracing switched on before the providers boot, as in
 * an app with LANGFUSE_LARAVEL_AI_ENABLED=true, so listeners register in the
 * same order as in production.
 */
abstract class LaravelAiTestCase extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [AiServiceProvider::class, ...parent::getPackageProviders($app)];
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('langfuse.enabled', true);
        $app['config']->set('langfuse.laravel_ai_enabled', true);
        $app->setBasePath(__DIR__.'/Fixtures/app');
    }
}
