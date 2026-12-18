<?php

declare(strict_types=1);

namespace ThomasDiLuccio\LangfuseBridge\Tests;

use Orchestra\Testbench\TestCase as Orchestra;
use ThomasDiLuccio\LangfuseBridge\LangfuseBridgeServiceProvider;
use VirgilDotCodes\Langfuse\LangfuseServiceProvider;

abstract class TestCase extends Orchestra
{
    protected function getPackageProviders($app): array
    {
        return [
            LangfuseServiceProvider::class,
            LangfuseBridgeServiceProvider::class,
        ];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('app.name', 'Home Chef');
        $app['config']->set('langfuse.public_key', 'pk-lf-test');
        $app['config']->set('langfuse.secret_key', 'sk-lf-test');
        $app['config']->set('langfuse.base_url', 'https://cloud.langfuse.test');
    }
}
