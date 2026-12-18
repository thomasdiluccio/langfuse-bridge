<?php

declare(strict_types=1);

namespace ThomasDiLuccio\LangfuseBridge\Tests;

/**
 * An app whose test suite switches Langfuse's laravel/ai tracing off.
 */
abstract class LaravelAiDisabledTestCase extends LaravelAiTestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('langfuse.enabled', false);
        $app['config']->set('langfuse.laravel_ai_enabled', false);
    }
}
