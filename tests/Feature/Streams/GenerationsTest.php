<?php

declare(strict_types=1);

use ThomasDiLuccio\LangfuseBridge\Generations;
use ThomasDiLuccio\LangfuseBridge\Tasks;
use VirgilDotCodes\Langfuse\Enums\ObservationLevel;
use VirgilDotCodes\Langfuse\LangfuseFacade as Langfuse;
use VirgilDotCodes\Langfuse\Testing\LangfuseFake;
use VirgilDotCodes\Langfuse\Testing\RecordedObservation;

/** @return array{root: ?RecordedObservation, calls: list<RecordedObservation>} */
function streamed(LangfuseFake $fake): array
{
    $all = collect($fake->observations());

    return [
        'root' => $all->first(fn (RecordedObservation $o): bool => $o->isRoot()),
        'calls' => $all->reject(fn (RecordedObservation $o): bool => $o->isRoot())->values()->all(),
    ];
}

it('records a call the bridge cannot see as a trace of its own', function () {
    $fake = Langfuse::fake();

    $generation = app(Generations::class)->start(
        task: 'editorialReview',
        model: 'claude-opus-5-5',
        input: [['role' => 'user', 'content' => 'Review this.']],
        parameters: ['effort' => 'high', 'max_tokens' => 4000],
        version: 'abcd1234',
        user: 7,
        session: 'post-12',
    );
    $generation->end(
        output: 'Looks good.',
        usage: ['input' => 40, 'input_cached_tokens' => 9000, 'input_cache_creation_1h' => 0, 'output' => 800],
        respondedModel: 'claude-opus-5-5',
    );

    $fake->assertTraceEnded('home-chef.editorial_review');
    ['root' => $root, 'calls' => [$call]] = streamed($fake);

    expect($root->attribute('user.id'))->toBe(app(Tasks::class)->userId(7))
        ->and($root->attribute('session.id'))->toBe('post-12')
        ->and($root->attribute('langfuse.version'))->toBe('abcd1234')
        ->and($root->output())->toBe('Looks good.')
        ->and($call->name())->toBe('editorial_review')
        ->and($call->attribute('langfuse.observation.model.name'))->toBe('claude-opus-5-5')
        ->and(json_decode($call->attribute('langfuse.observation.model.parameters'), true))->toBe(['effort' => 'high', 'max_tokens' => 4000])
        ->and(json_decode($call->attribute('langfuse.observation.usage_details'), true))
        ->toEqual(['input' => 40, 'output' => 800, 'total' => 9840, 'input_cached_tokens' => 9000, 'input_cache_creation_1h' => 0])
        ->and($call->attribute('langfuse.observation.metadata.responded_model'))->toBeNull();
});

it('keeps the model asked for and notes a different one that answered', function () {
    $fake = Langfuse::fake();

    app(Generations::class)->start('plan', model: 'claude-opus-5-5')->end('ok', respondedModel: 'claude-sonnet-5-5');

    [$call] = streamed($fake)['calls'];

    expect($call->attribute('langfuse.observation.model.name'))->toBe('claude-opus-5-5')
        ->and($call->attribute('langfuse.observation.metadata.responded_model'))->toBe('claude-sonnet-5-5');
});

it('is a step of the task it runs in', function () {
    $fake = Langfuse::fake();

    app(Tasks::class)->run('write_post', function (): void {
        app(Tasks::class)->run('assess', fn () => app(Generations::class)->start('assess', model: 'claude-sonnet-5-5', version: 'v1')->end('7/10'));
    });

    $fake->assertTraceEnded('home-chef.write_post');
    ['root' => $root, 'calls' => [$call]] = streamed($fake);

    expect($call->name())->toBe('assess')
        ->and($root->attribute('langfuse.trace.name'))->toBe('home-chef.write_post');
});

it('ends at error level and keeps what the failed call cost', function () {
    $fake = Langfuse::fake();

    app(Generations::class)->start('plan', model: 'mistral-large-4')->fail('Mistral ran out of tokens', output: 'partial', usage: ['input' => 10, 'output' => 4000]);

    ['root' => $root, 'calls' => [$call]] = streamed($fake);

    expect($call->level())->toBe(ObservationLevel::ERROR)
        ->and($call->statusMessage())->toBe('Mistral ran out of tokens')
        ->and($root->level())->toBe(ObservationLevel::ERROR)
        ->and(json_decode($call->attribute('langfuse.observation.usage_details'), true))->toMatchArray(['output' => 4000]);
});

it('ends a stream nobody finished reading as a warning', function () {
    $fake = Langfuse::fake();

    $stream = (function () {
        $generation = app(Generations::class)->start('chat', model: 'claude-opus-5-5');

        yield 'Hel';
        yield 'lo';

        $generation->end('Hello');
    })();

    $stream->current();
    unset($stream);

    ['root' => $root, 'calls' => [$call]] = streamed($fake);

    expect($call->level())->toBe(ObservationLevel::WARNING)
        ->and($call->statusMessage())->toBe('stopped before the end');
    $fake->assertTraceEnded('home-chef.chat');
});

it('hands back a handle that records nothing when Langfuse is off', function () {
    $generation = app(Generations::class)->start('plan', model: 'claude-opus-5-5');
    $generation->end('ok');

    expect(Langfuse::isEnabled())->toBeFalse();
});
