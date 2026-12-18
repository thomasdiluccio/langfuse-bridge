<?php

declare(strict_types=1);

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use ThomasDiLuccio\LangfuseBridge\Http\HttpGenerations;
use ThomasDiLuccio\LangfuseBridge\Tasks;
use VirgilDotCodes\Langfuse\Enums\ObservationLevel;
use VirgilDotCodes\Langfuse\LangfuseFacade as Langfuse;
use VirgilDotCodes\Langfuse\Objects\NullLangfuseTrace;
use VirgilDotCodes\Langfuse\Testing\LangfuseFake;
use VirgilDotCodes\Langfuse\Testing\RecordedObservation;

const CHAT_URL = 'https://api.mistral.test/v1/chat/completions';

function chatCompletion(string $content = '{"title":"Pasta"}', string $model = 'mistral-medium-2508'): array
{
    return [
        'model' => $model,
        'choices' => [['message' => ['role' => 'assistant', 'content' => $content]]],
        'usage' => ['prompt_tokens' => 120, 'completion_tokens' => 30, 'total_tokens' => 150, 'prompt_tokens_details' => ['cached_tokens' => 20]],
    ];
}

function chatRequest(string $user = 'Pasta with garlic.', string $system = 'You extract recipes.'): array
{
    return [
        'model' => 'mistral-medium-latest',
        'temperature' => 0,
        'messages' => [['role' => 'system', 'content' => $system], ['role' => 'user', 'content' => $user]],
        'response_format' => ['type' => 'json_schema', 'json_schema' => ['name' => 'recipe', 'schema' => ['type' => 'object']]],
    ];
}

/** @return list<RecordedObservation> */
function generations(LangfuseFake $fake): array
{
    return array_values(array_filter($fake->observations(), fn (RecordedObservation $o): bool => ! $o->isRoot()));
}

function root(LangfuseFake $fake): RecordedObservation
{
    return array_values(array_filter($fake->observations(), fn (RecordedObservation $o): bool => $o->isRoot()))[0];
}

it('records a chat completion inside a task as a generation with usage and parameters', function () {
    $fake = Langfuse::fake();
    Http::fake([CHAT_URL => Http::response(chatCompletion())]);

    $response = app(Tasks::class)->run('extractRecipe', fn (): Response => Http::traced()->post(CHAT_URL, chatRequest()));

    expect($response->json('choices.0.message.content'))->toBe('{"title":"Pasta"}');

    $fake->assertTraceEnded('home-chef.extract_recipe');
    [$generation] = generations($fake);

    expect($generation->name())->toBe('extract_recipe')
        ->and($generation->attribute('langfuse.observation.model.name'))->toBe('mistral-medium-latest')
        ->and($generation->attribute('langfuse.observation.metadata.responded_model'))->toBe('mistral-medium-2508')
        ->and(json_decode($generation->input(), true))->toBe(chatRequest()['messages'])
        ->and($generation->output())->toBe('{"title":"Pasta"}')
        ->and(json_decode($generation->attribute('langfuse.observation.usage_details'), true))->toEqual(['input' => 100, 'input_cached_tokens' => 20, 'output' => 30, 'total' => 150])
        ->and(json_decode($generation->attribute('langfuse.observation.model.parameters'), true))->toBe(['temperature' => 0, 'response_format' => 'json_schema'])
        ->and(root($fake)->attribute('langfuse.trace.tags'))->toBe(['app:home-chef', 'task:extract_recipe']);
});

it('versions the prompt by its system message and schema, not by the user turn', function () {
    $versions = [];

    foreach (['Pasta.', 'Risotto.', 'Pasta.'] as $i => $user) {
        $fake = Langfuse::fake();
        Http::fake([CHAT_URL => Http::response(chatCompletion())]);
        $system = $i === 2 ? 'You extract recipes. Keep units as written.' : 'You extract recipes.';

        app(Tasks::class)->run('extract_recipe', fn () => Http::traced()->post(CHAT_URL, chatRequest($user, $system)));

        $versions[] = root($fake)->attribute('langfuse.version');
        expect(generations($fake)[0]->attribute('langfuse.version'))->toBe(end($versions));
    }

    expect($versions[0])->toMatch('/^[0-9a-f]{8}$/')
        ->and($versions[1])->toBe($versions[0])
        ->and($versions[2])->not->toBe($versions[0]);
});

it('keeps a version given to the task', function () {
    $fake = Langfuse::fake();
    Http::fake([CHAT_URL => Http::response(chatCompletion())]);

    app(Tasks::class)->run('chat_reply', fn () => Http::traced()->post(CHAT_URL, chatRequest()), promptVersion: 'coach-v3');

    expect(root($fake)->attribute('langfuse.version'))->toBe('coach-v3');
});

it('records every attempt of a retried call, the failed one at error level', function () {
    $fake = Langfuse::fake();
    Http::fake([CHAT_URL => Http::sequence()->push(['message' => 'Service unavailable'], 503)->push(chatCompletion())]);

    app(Tasks::class)->run('extract_recipe', fn () => Http::traced()->retry(2, 0, throw: false)->post(CHAT_URL, chatRequest()));

    [$failed, $succeeded] = generations($fake);

    expect($failed->level())->toBe(ObservationLevel::ERROR)
        ->and($failed->statusMessage())->toStartWith('HTTP 503: {"message":"Service unavailable"}')
        ->and($succeeded->level())->not->toBe(ObservationLevel::ERROR)
        ->and($succeeded->output())->toBe('{"title":"Pasta"}');
});

it('runs a task inside another as a step that names its calls', function () {
    $fake = Langfuse::fake();
    Http::fake([CHAT_URL => Http::response(chatCompletion())]);
    $tasks = app(Tasks::class);

    $tasks->run('ingest_source', function () use ($tasks): void {
        $tasks->run('extract_recipe', fn () => Http::traced()->post(CHAT_URL, chatRequest()));
        $tasks->run('suggest_tags', fn () => Http::traced()->post(CHAT_URL, chatRequest(system: 'You label recipes.')));
    }, user: 3);

    $fake->assertTraceEnded('home-chef.ingest_source');
    [$extract, $tags] = generations($fake);

    expect($fake->traces())->toHaveCount(1)
        ->and($extract->name())->toBe('extract_recipe')
        ->and($tags->name())->toBe('suggest_tags')
        ->and($extract->traceId())->toBe($tags->traceId())
        ->and($extract->attribute('langfuse.version'))->not->toBe($tags->attribute('langfuse.version'))
        ->and(root($fake)->attribute('langfuse.version'))->toBeNull()
        ->and($tasks->current())->toBeNull();
});

it('opens a trace of its own for a call made outside any task', function () {
    $fake = Langfuse::fake();
    Http::fake([CHAT_URL => Http::response(chatCompletion())]);

    Http::traced('revise_logo')->post(CHAT_URL, chatRequest());

    $fake->assertTraceEnded('home-chef.revise_logo');
    expect(generations($fake))->toHaveCount(1)
        ->and(generations($fake)[0]->name())->toBe('revise_logo')
        ->and(Langfuse::currentTrace())->toBeInstanceOf(NullLangfuseTrace::class);
});

it('keeps inline documents out of Langfuse and counts OCR pages', function () {
    $fake = Langfuse::fake();
    Http::fake(['https://api.mistral.test/v1/ocr' => Http::response([
        'model' => 'mistral-ocr-2505',
        'pages' => [['index' => 0, 'markdown' => '# Pasta'], ['index' => 1, 'markdown' => 'Boil water.']],
        'usage_info' => ['pages_processed' => 2, 'doc_size_bytes' => 48000],
    ])]);
    $pdf = 'data:application/pdf;base64,'.base64_encode(str_repeat('%PDF', 200));

    Http::traced('read_document')->post('https://api.mistral.test/v1/ocr', [
        'model' => 'mistral-ocr-latest',
        'document' => ['type' => 'document_url', 'document_url' => $pdf],
    ]);

    [$generation] = generations($fake);

    expect(json_decode($generation->input(), true))->toBe(['type' => 'document_url', 'document_url' => '[inline file: application/pdf, '.strlen($pdf).' bytes]'])
        ->and($generation->output())->toBe("# Pasta\n\n---\n\nBoil water.")
        ->and(json_decode($generation->attribute('langfuse.observation.usage_details'), true))->toMatchArray(['pages' => 2]);
});

it('leaves calls that are not model calls alone', function () {
    $fake = Langfuse::fake();
    Http::fake();

    Http::traced()->get('https://api.mistral.test/v1/files/abc/content');
    Http::traced()->post('https://api.mistral.test/v1/agents', ['name' => 'drawer', 'model' => 'mistral-medium-latest']);
    Http::traced()->post('https://obscura.test/fetch', ['url' => 'https://example.com']);

    expect($fake->observations())->toBe([]);
});

it('records an agent conversation under the agent it was asked of', function () {
    $fake = Langfuse::fake();
    Http::fake(['https://api.mistral.test/v1/conversations' => Http::response([
        'outputs' => [['type' => 'message.output', 'content' => [['type' => 'tool_file', 'file_id' => 'file-1']]]],
        'usage' => ['prompt_tokens' => 50, 'completion_tokens' => 5, 'total_tokens' => 55],
    ])]);

    Http::traced('draw_dish')->post('https://api.mistral.test/v1/conversations', ['agent_id' => 'ag_123', 'inputs' => 'A bowl of ramen.']);

    [$generation] = generations($fake);

    expect($generation->attribute('langfuse.observation.model.name'))->toBe('agent:ag_123')
        ->and(json_decode($generation->input(), true))->toBe(['inputs' => 'A bowl of ramen.']);
});

it('records only the hosts it is given, as a global middleware', function () {
    $fake = Langfuse::fake();
    Http::fake();
    Http::globalMiddleware(app(HttpGenerations::class)->middleware(hosts: ['api.mistral.test']));

    Http::post('https://api.openai.test/v1/chat/completions', chatRequest());
    Http::post(CHAT_URL, chatRequest());

    expect(generations($fake))->toHaveCount(1);
});

it('ends the task trace at error level when the work fails, and rethrows', function () {
    $fake = Langfuse::fake();

    expect(fn () => app(Tasks::class)->run('extract_recipe', fn () => throw new RuntimeException('Unparseable JSON')))
        ->toThrow(RuntimeException::class, 'Unparseable JSON');

    expect(root($fake)->level())->toBe(ObservationLevel::ERROR)
        ->and(root($fake)->statusMessage())->toBe('Unparseable JSON')
        ->and(Langfuse::currentTrace())->toBeInstanceOf(NullLangfuseTrace::class);
});

it('sends a keyed hash of the user id and the session', function () {
    $fake = Langfuse::fake();

    app(Tasks::class)->run('chat_reply', fn () => 'Salt the water.', user: 42, session: 'chat-9');

    $userId = root($fake)->attribute('user.id');

    expect($userId)->toMatch('/^[0-9a-f]{16}$/')
        ->and($userId)->not->toBe('42')
        ->and($userId)->toBe(app(Tasks::class)->userId(42))
        ->and(root($fake)->attribute('session.id'))->toBe('chat-9')
        ->and(root($fake)->output())->toBe('Salt the water.');
});

it('describes binary output instead of sending it', function () {
    $fake = Langfuse::fake();
    $png = "\x89PNG\r\n\x1a\n".random_bytes(64);

    app(Tasks::class)->run('draw_dish', fn (): array => ['contents' => $png, 'mime' => 'image/png']);

    expect(json_decode(root($fake)->output(), true))->toBe(['contents' => '[binary: '.strlen($png).' bytes]', 'mime' => 'image/png']);
});

it('does nothing when Langfuse is off', function () {
    Http::fake([CHAT_URL => Http::response(chatCompletion())]);

    $result = app(Tasks::class)->run('extract_recipe', fn () => Http::traced()->post(CHAT_URL, chatRequest())->json('choices.0.message.content'));

    expect($result)->toBe('{"title":"Pasta"}')
        ->and(Langfuse::isEnabled())->toBeFalse();
});
