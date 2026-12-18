<?php

declare(strict_types=1);

namespace ThomasDiLuccio\LangfuseBridge;

use Illuminate\Support\Str;
use VirgilDotCodes\Langfuse\Contracts\LangfuseClientInterface;
use VirgilDotCodes\Langfuse\Dto\GenerationBody;
use VirgilDotCodes\Langfuse\Dto\TraceBody;
use VirgilDotCodes\Langfuse\Objects\NullLangfuseTrace;

/**
 * Records one model call as a Langfuse generation, for calls the bridge cannot
 * see on its own: an SDK with its own HTTP client, a stream read chunk by
 * chunk. The caller says what was asked, then ends the handle with what came
 * back.
 *
 *     $generation = app(Generations::class)->start('plan', model: 'claude-opus-5-5', input: $messages);
 *     ... stream ...
 *     $generation->end(output: $text, usage: ['input' => 1200, 'output' => 800]);
 *
 * Inside a trace already in progress (a task, a laravel/ai agent) the call is
 * one of its generations, named after the running task. Otherwise it gets a
 * trace of its own, named "{app}.{task}", which ends with it.
 */
class Generations
{
    public function __construct(
        private readonly Conventions $conventions,
        private readonly Tasks $tasks,
    ) {}

    /**
     * @param  string  $task  What the call is for ("plan", "chat_reply"). Names the trace it opens.
     * @param  string  $model  The model asked for, which is what prices match on.
     * @param  array<string, mixed>  $parameters  Effort, temperature, max tokens...
     * @param  string|null  $version  The prompt's version, e.g. PromptVersion::ofText($system).
     * @param  array<string, mixed>  $metadata
     * @param  mixed  $user  For a trace of its own: a user, model or id, sent hashed.
     */
    public function start(
        string $task,
        string $model,
        mixed $input = null,
        array $parameters = [],
        ?string $version = null,
        array $metadata = [],
        mixed $user = null,
        ?string $session = null,
    ): Generation {
        $langfuse = app(LangfuseClientInterface::class);

        if (! $langfuse->isEnabled()) {
            return Generation::none();
        }

        $task = Str::snake(Str::camel($task));
        $trace = $langfuse->currentTrace();
        $owned = $trace instanceof NullLangfuseTrace;

        if ($owned) {
            $trace = $langfuse->trace(new TraceBody(
                name: $this->conventions->traceName($task),
                userId: $this->tasks->userId($user),
                sessionId: $session,
                version: $version,
                input: $input,
                metadata: array_filter([
                    'app' => $this->conventions->app(),
                    'task' => $task,
                    'prompt_version' => $version,
                ], fn (mixed $value): bool => $value !== null),
                tags: $this->conventions->tags($task),
            ));
        } elseif ($version !== null) {
            $this->tasks->notePromptVersion($version);
        }

        $generation = $trace->generation(new GenerationBody(
            // A step of a task is named after it; a call in somebody else's
            // trace (a laravel/ai agent's) after the model, like theirs are.
            name: $this->tasks->current() ?? ($owned ? $task : $model),
            input: $input,
            metadata: $metadata === [] ? null : $metadata,
            version: $version,
            model: $model,
            modelParameters: $parameters === [] ? null : $parameters,
        ));

        return new Generation($generation, $owned ? $trace : null, $model, $metadata);
    }
}
