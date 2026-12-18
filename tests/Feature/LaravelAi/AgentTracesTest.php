<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use ThomasDiLuccio\LangfuseBridge\LaravelAi\AgentTraces;
use ThomasDiLuccio\LangfuseBridge\LaravelAi\PromptVersion;
use ThomasDiLuccio\LangfuseBridge\Tests\Fixtures\ExtractTagsAgent;
use ThomasDiLuccio\LangfuseBridge\Tests\Fixtures\WritePostAgent;
use VirgilDotCodes\Langfuse\Dto\TraceBody;
use VirgilDotCodes\Langfuse\Enums\ObservationLevel;
use VirgilDotCodes\Langfuse\LangfuseFacade as Langfuse;
use VirgilDotCodes\Langfuse\Objects\NullLangfuseTrace;
use VirgilDotCodes\Langfuse\Testing\LangfuseFake;
use VirgilDotCodes\Langfuse\Testing\RecordedObservation;

function writePost(string $url = 'https://example.com'): void
{
    (new WritePostAgent($url))->prompt('Story: OQC raised £260M.', provider: 'mistral', model: 'mistral-medium-latest');
}

/** @return array<string, RecordedObservation> */
function observationsByName(LangfuseFake $fake): array
{
    $byName = [];

    foreach ($fake->observations() as $observation) {
        $byName[$observation->name()] = $observation;
    }

    return $byName;
}

function rootVersion(LangfuseFake $fake): mixed
{
    foreach ($fake->observations() as $observation) {
        if ($observation->isRoot()) {
            return $observation->attribute('langfuse.version');
        }
    }

    return null;
}

it('names the trace after the app and the task, with its tags and prompt version', function () {
    $fake = Langfuse::fake();
    WritePostAgent::fake(['A post.']);

    writePost();

    $observations = observationsByName($fake);

    expect($observations)->toHaveKeys(['home-chef.write_post', 'mistral-medium-latest'])->toHaveCount(2);

    $root = $observations['home-chef.write_post'];
    $generation = $observations['mistral-medium-latest'];

    expect($root->isRoot())->toBeTrue()
        ->and($root->attribute('langfuse.trace.tags'))->toBe(['app:home-chef', 'task:write_post'])
        ->and($root->attribute('langfuse.version'))->toMatch('/^[0-9a-f]{8}$/')
        ->and($root->attribute('langfuse.trace.metadata.prompt_version'))->toBe($root->attribute('langfuse.version'))
        ->and($root->attribute('langfuse.trace.metadata.model'))->toBe('mistral-medium-latest')
        ->and($root->input())->toBe('Story: OQC raised £260M.')
        ->and($root->output())->toBe('A post.')
        ->and($generation->traceId())->toBe($root->traceId())
        ->and($generation->parentSpanId())->toBe($root->spanId())
        ->and($generation->output())->toBe('A post.');

    $fake->assertTraceEnded('home-chef.write_post');
    expect(Langfuse::currentTrace())->toBeInstanceOf(NullLangfuseTrace::class);
});

it('derives the task from the agent class when it has no TracedAs attribute', function () {
    $fake = Langfuse::fake();
    ExtractTagsAgent::fake(['["quantum"]']);

    (new ExtractTagsAgent)->prompt('An article.', provider: 'mistral', model: 'mistral-small-latest');

    $root = observationsByName($fake)['home-chef.extract_tags'];

    expect($root->attribute('langfuse.trace.tags'))->toBe(['app:home-chef', 'task:extract_tags'])
        ->and($root->attribute('langfuse.version'))->toBe(substr(hash('sha256', 'Extract 3 to 10 lowercase tags.'), 0, 8));
});

it('keeps the prompt version when only rendered values change, and changes it with the template', function () {
    $base = sys_get_temp_dir().'/langfuse-bridge-'.uniqid();
    File::copyDirectory(app()->basePath(), $base);
    app()->setBasePath($base);

    try {
        $fake = Langfuse::fake();
        WritePostAgent::fake(['A post.']);
        writePost('https://example.com/a');
        $first = rootVersion($fake);

        $fake = Langfuse::fake();
        writePost('https://example.com/b');
        expect(rootVersion($fake))->toBe($first);

        File::append("{$base}/resources/prompts/posts/_rules.blade.php", "No hashtags.\n");
        app()->forgetInstance(PromptVersion::class);
        app()->forgetInstance(AgentTraces::class);

        $fake = Langfuse::fake();
        writePost('https://example.com/b');
        expect(rootVersion($fake))->not->toBe($first);
    } finally {
        File::deleteDirectory($base);
    }
});

it('records a failed run at error level and still throws', function () {
    $fake = Langfuse::fake();
    WritePostAgent::fake(fn () => throw new RuntimeException('Mistral is down'));

    expect(fn () => writePost())->toThrow(RuntimeException::class, 'Mistral is down');

    $observations = observationsByName($fake);

    expect($observations['home-chef.write_post']->level())->toBe(ObservationLevel::ERROR)
        ->and($observations['home-chef.write_post']->statusMessage())->toBe('Mistral is down')
        ->and($observations['mistral-medium-latest']->level())->toBe(ObservationLevel::ERROR);
    expect(Langfuse::currentTrace())->toBeInstanceOf(NullLangfuseTrace::class);
});

it('joins a trace the app already opened instead of opening its own', function () {
    $fake = Langfuse::fake();
    WritePostAgent::fake(['A post.']);

    $trace = Langfuse::trace(new TraceBody(name: 'home-chef.publish_flow'));
    Langfuse::setCurrentTrace($trace);

    writePost();

    expect(Langfuse::currentTrace())->toBe($trace);

    $trace->end();

    expect(array_keys(observationsByName($fake)))->toEqualCanonicalizing(['home-chef.publish_flow', 'mistral-medium-latest']);
});
