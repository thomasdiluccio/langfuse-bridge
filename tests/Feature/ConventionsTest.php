<?php

declare(strict_types=1);

use OpenTelemetry\SDK\Resource\ResourceInfoFactory;
use ThomasDiLuccio\LangfuseBridge\Conventions;
use VirgilDotCodes\Langfuse\Config\LangfuseConfig;

it('names traces and tags them after the app and the task', function () {
    $conventions = app(Conventions::class);

    expect($conventions->app())->toBe('home-chef')
        ->and($conventions->traceName('extractRecipe'))->toBe('home-chef.extract_recipe')
        ->and($conventions->traceName('write_post'))->toBe('home-chef.write_post')
        ->and($conventions->tags('suggestTags'))->toBe(['app:home-chef', 'task:suggest_tags'])
        ->and($conventions->tags())->toBe(['app:home-chef']);
});

it('uses the app name as the OpenTelemetry service name', function () {
    expect(config('langfuse.service_name'))->toBe('home-chef')
        ->and(app(LangfuseConfig::class)->serviceName)->toBe('home-chef');
});

it('leaves machine details out of the OpenTelemetry resource', function () {
    $attributes = ResourceInfoFactory::defaultResource()->getAttributes()->toArray();

    expect($_SERVER['OTEL_PHP_DETECTORS'])->toBe('env,sdk')
        ->and($attributes)->toHaveKey('telemetry.sdk.name')
        ->and($attributes)->not->toHaveKeys(['host.name', 'host.id', 'process.owner', 'process.pid', 'os.version', 'process.executable.path']);
});
