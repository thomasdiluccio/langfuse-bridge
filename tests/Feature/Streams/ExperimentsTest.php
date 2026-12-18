<?php

declare(strict_types=1);

use ThomasDiLuccio\LangfuseBridge\Experiments;
use ThomasDiLuccio\LangfuseBridge\Generations;
use ThomasDiLuccio\LangfuseBridge\Tasks;
use VirgilDotCodes\Langfuse\Contracts\LangfuseClientInterface;
use VirgilDotCodes\Langfuse\LangfuseFacade as Langfuse;
use VirgilDotCodes\Langfuse\Objects\NullLangfuseTrace;
use VirgilDotCodes\Langfuse\Testing\RecordedObservation;

it('creates the dataset and gives an item the same id every time', function () {
    $fake = Langfuse::fake();
    $experiments = app(Experiments::class);

    $experiments->dataset('recipes', 'Public recipe pages');
    $first = $experiments->item('recipes', 'https://example.com/crepes', ['text' => 'Crêpes'], ['title' => 'Crêpes']);

    expect($experiments->item('recipes', 'https://example.com/crepes', ['text' => 'Crêpes']))->toBe($first)
        ->and($experiments->item('other', 'https://example.com/crepes', ['text' => 'Crêpes']))->not->toBe($first);

    $fake->assertDatasetCreated('recipes')->assertDatasetItemCreated('recipes');
});

it('runs an item in a trace linked to the run, with the work as a step', function () {
    $fake = Langfuse::fake();
    $run = app(Experiments::class)->run('flash high', datasetId: 'ds-1', metadata: ['model' => 'mistral-5-flash']);

    $item = $run->item('recipes', 'crepes', 'extractRecipe', function () {
        return app(Tasks::class)->run('extract_recipe', function () {
            app(Generations::class)->start('extract_recipe', 'mistral-5-flash')->end('{"title":"Crêpes"}', ['input' => 10, 'output' => 5]);

            return ['title' => 'Crêpes'];
        });
    }, input: ['text' => 'Crêpes']);

    $run->score($item, 'title_match', true, 'same title');

    $all = collect($fake->observations());
    $root = $all->first(fn (RecordedObservation $o): bool => $o->isRoot());
    $call = $all->first(fn (RecordedObservation $o): bool => ! $o->isRoot());

    expect($item->failed())->toBeFalse()
        ->and($item->output)->toBe(['title' => 'Crêpes'])
        ->and($item->seconds)->toBeGreaterThanOrEqual(0.0)
        ->and($root->name())->toBe('home-chef.extract_recipe')
        ->and($root->attribute('langfuse.experiment.name'))->toBe('flash high')
        ->and($root->attribute('langfuse.experiment.dataset.id'))->toBe('ds-1')
        ->and($root->attribute('langfuse.experiment.item.id'))->toBe(Experiments::itemId('recipes', 'crepes'))
        ->and(json_decode($root->output(), true))->toBe(['title' => 'Crêpes'])
        ->and($call->name())->toBe('extract_recipe')
        ->and(Langfuse::currentTrace())->toBeInstanceOf(NullLangfuseTrace::class);

    [$score] = $fake->scores();
    expect($score->name)->toBe('title_match')
        ->and($score->value)->toBe(1.0)
        ->and($score->comment)->toBe('same title');
});

it('keeps a failure on the item and goes on', function () {
    $fake = Langfuse::fake();
    $run = app(Experiments::class)->run('nano low');

    $item = $run->item('recipes', 'crepes', 'extract_recipe', fn () => throw new RuntimeException('Mistral said no'));

    expect($item->failed())->toBeTrue()
        ->and($item->error?->getMessage())->toBe('Mistral said no')
        ->and(Langfuse::currentTrace())->toBeInstanceOf(NullLangfuseTrace::class);

    $fake->assertTraceEnded('home-chef.extract_recipe');
});

it('runs the work and records nothing while Langfuse is off', function () {
    config(['langfuse.enabled' => false]);
    app()->forgetInstance(LangfuseClientInterface::class);

    $experiments = app(Experiments::class);
    $run = $experiments->run('off');
    $item = $run->item('recipes', 'crepes', 'extract_recipe', fn () => 'done');
    $run->score($item, 'ok', true);

    expect($experiments->dataset('recipes'))->toBeNull()
        ->and($item->output)->toBe('done')
        ->and($item->traceId())->toBeNull();
});
