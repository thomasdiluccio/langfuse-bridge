<?php

declare(strict_types=1);

use ThomasDiLuccio\LangfuseBridge\Testing\FakeLangfuse;
use ThomasDiLuccio\LangfuseBridge\Tests\Fixtures\WritePostAgent;
use VirgilDotCodes\Langfuse\LangfuseFacade as Langfuse;

it('traces nothing when laravel/ai tracing is off', function () {
    $fake = Langfuse::fake();
    WritePostAgent::fake(['A post.']);

    (new WritePostAgent)->prompt('Story.', provider: 'mistral', model: 'mistral-medium-latest');

    expect($fake->observations())->toBe([]);
});

it('traces laravel/ai runs with app names in a suite that switches tracing off', function () {
    $fake = FakeLangfuse::withLaravelAi();
    WritePostAgent::fake(['A post.']);

    (new WritePostAgent)->prompt('Story.', provider: 'mistral', model: 'mistral-medium-latest');

    $fake->assertTraceEnded('home-chef.write_post')->assertGenerationEnded('mistral-medium-latest');
    expect($fake->observations())->toHaveCount(2);
});

it('subscribes once when called again in the same test', function () {
    FakeLangfuse::withLaravelAi();
    $fake = FakeLangfuse::withLaravelAi();
    WritePostAgent::fake(['A post.']);

    (new WritePostAgent)->prompt('Story.', provider: 'mistral', model: 'mistral-medium-latest');

    expect($fake->observations())->toHaveCount(2);
});
