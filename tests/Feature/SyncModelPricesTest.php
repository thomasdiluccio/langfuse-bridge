<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

function langfuseModels(array $models): array
{
    return ['data' => $models, 'meta' => ['page' => 1, 'limit' => 100, 'totalItems' => count($models), 'totalPages' => 1]];
}

function customModel(string $name, array $prices, ?string $startDate = null): array
{
    return [
        'id' => uniqid(),
        'modelName' => $name,
        'startDate' => $startDate,
        'isLangfuseManaged' => false,
        'pricingTiers' => [['name' => 'Standard', 'isDefault' => true, 'priority' => 0, 'conditions' => [], 'prices' => $prices]],
    ];
}

beforeEach(function () {
    config()->set('langfuse-bridge.models', [
        'mistral-medium-latest' => ['input' => 0.4, 'output' => 2.0],
        'mistral-small-latest' => ['input' => null, 'output' => null],
    ]);
});

it('creates a definition for a priced model Langfuse does not know yet', function () {
    Http::fake([
        'cloud.langfuse.test/api/public/models?*' => Http::response(langfuseModels([])),
        'cloud.langfuse.test/api/public/models' => Http::response(['id' => 'new']),
    ]);

    $this->artisan('langfuse:sync-model-prices')
        ->expectsOutputToContain('mistral-small-latest: skipped')
        ->expectsOutputToContain('mistral-medium-latest: created')
        ->assertSuccessful();

    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
        && $request['modelName'] === 'mistral-medium-latest'
        && $request['matchPattern'] === '(?i)^mistral\-medium\-latest$'
        && $request['unit'] === 'TOKENS'
        && ! isset($request['startDate'])
        && $request['pricingTiers'][0]['isDefault'] === true
        && abs($request['pricingTiers'][0]['prices']['input'] - 0.0000004) < 1e-15
        && abs($request['pricingTiers'][0]['prices']['output'] - 0.000002) < 1e-15
        && $request->hasHeader('Authorization', 'Basic '.base64_encode('pk-lf-test:sk-lf-test')));
});

it('leaves a model alone when its newest definition has the same prices', function () {
    Http::fake([
        'cloud.langfuse.test/api/public/models?*' => Http::response(langfuseModels([
            customModel('mistral-medium-latest', ['input' => 0.0000001, 'output' => 0.0000003], '2026-01-01T00:00:00.000Z'),
            customModel('mistral-medium-latest', ['input' => 0.0000004, 'output' => 0.000002], '2026-06-01T00:00:00.000Z'),
        ])),
    ]);

    $this->artisan('langfuse:sync-model-prices')
        ->expectsOutputToContain('mistral-medium-latest: up to date')
        ->assertSuccessful();

    Http::assertSentCount(1);
});

it('adds a definition starting now when the price changed', function () {
    $this->travelTo('2026-12-18 14:00:00');

    Http::fake([
        'cloud.langfuse.test/api/public/models?*' => Http::response(langfuseModels([
            customModel('mistral-medium-latest', ['input' => 0.0000001, 'output' => 0.0000003]),
        ])),
        'cloud.langfuse.test/api/public/models' => Http::response(['id' => 'new']),
    ]);

    $this->artisan('langfuse:sync-model-prices')
        ->expectsOutputToContain('mistral-medium-latest: new price from now on')
        ->assertSuccessful();

    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
        && $request['startDate'] === '2026-12-18T14:00:00Z');
});

it('ignores Langfuse-managed definitions', function () {
    Http::fake([
        'cloud.langfuse.test/api/public/models?*' => Http::response(langfuseModels([
            [...customModel('mistral-medium-latest', ['input' => 0.0000004, 'output' => 0.000002]), 'isLangfuseManaged' => true],
        ])),
        'cloud.langfuse.test/api/public/models' => Http::response(['id' => 'new']),
    ]);

    $this->artisan('langfuse:sync-model-prices')
        ->expectsOutputToContain('mistral-medium-latest: created')
        ->assertSuccessful();
});

it('stops and says which permission is missing when Langfuse refuses the write', function () {
    Http::fake([
        'cloud.langfuse.test/api/public/models?*' => Http::response(langfuseModels([])),
        'cloud.langfuse.test/api/public/models' => Http::response(['message' => 'Access denied.'], 403),
    ]);

    $this->artisan('langfuse:sync-model-prices')
        ->expectsOutputToContain('mistral-medium-latest: refused by Langfuse (HTTP 403)')
        ->expectsOutputToContain('models:CUD')
        ->assertFailed();
});

it('writes nothing on a dry run', function () {
    Http::fake([
        'cloud.langfuse.test/api/public/models?*' => Http::response(langfuseModels([])),
    ]);

    $this->artisan('langfuse:sync-model-prices --dry-run')
        ->expectsOutputToContain('mistral-medium-latest: created (dry run)')
        ->assertSuccessful();

    Http::assertNotSent(fn (Request $request): bool => $request->method() === 'POST');
});
