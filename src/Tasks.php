<?php

declare(strict_types=1);

namespace ThomasDiLuccio\LangfuseBridge;

use Closure;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Support\Str;
use JsonSerializable;
use ThomasDiLuccio\LangfuseBridge\Http\ModelCall;
use Throwable;
use VirgilDotCodes\Langfuse\Contracts\LangfuseClientInterface;
use VirgilDotCodes\Langfuse\Dto\TraceBody;
use VirgilDotCodes\Langfuse\Enums\ObservationLevel;
use VirgilDotCodes\Langfuse\Objects\LangfuseTrace;
use VirgilDotCodes\Langfuse\Objects\NullLangfuseTrace;
use VirgilDotCodes\Langfuse\Tracing\TraceUserId;

/**
 * One trace per piece of AI work an app does ("extract_recipe", "chat_reply"),
 * named and tagged by the app's conventions. Model calls made while the work
 * runs (HttpGenerations, laravel/ai agents) land in it as generations.
 */
class Tasks
{
    /**
     * Tasks running now, innermost last. A task run inside another trace is a
     * step of it: it opens nothing, but names the model calls made under it.
     *
     * @var list<array{task: string, trace: ?LangfuseTrace, versioned: bool}>
     */
    private array $open = [];

    public function __construct(
        private readonly Conventions $conventions,
        private readonly Repository $config,
    ) {}

    /**
     * Runs $work inside a trace named "{app}.{task}". Inside a trace already in
     * progress, $work joins it as a step instead, and the model calls it makes
     * are named after $task. A failure ends the trace at error level and is
     * rethrown.
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @param  mixed  $user  A user, model or id; sent hashed unless configured otherwise.
     * @param  string|null  $promptVersion  Leave null to take it from the first model call's prompt.
     * @param  array<string, mixed>  $metadata
     * @return T
     */
    public function run(
        string $task,
        Closure $work,
        mixed $input = null,
        mixed $user = null,
        ?string $session = null,
        ?string $promptVersion = null,
        array $metadata = [],
    ): mixed {
        $langfuse = $this->langfuse();

        if (! $langfuse->isEnabled()) {
            return $work();
        }

        $task = Str::snake(Str::camel($task));

        if (! $langfuse->currentTrace() instanceof NullLangfuseTrace) {
            return $this->step($task, $work);
        }

        $trace = $langfuse->trace(new TraceBody(
            name: $this->conventions->traceName($task),
            userId: $this->userId($user),
            sessionId: $session,
            version: $promptVersion,
            input: $input,
            metadata: array_filter([
                'app' => $this->conventions->app(),
                'task' => $task,
                'prompt_version' => $promptVersion,
                ...$metadata,
            ], fn (mixed $value): bool => $value !== null),
            tags: $this->conventions->tags($task),
        ));

        $langfuse->setCurrentTrace($trace);
        $this->open[] = ['task' => $task, 'trace' => $trace, 'versioned' => $promptVersion !== null];

        try {
            $result = $work();
        } catch (Throwable $e) {
            $this->close($trace);
            $trace->end(statusMessage: $e->getMessage(), level: ObservationLevel::ERROR);

            throw $e;
        }

        $this->close($trace);
        $trace->end(output: self::printable($result));

        return $result;
    }

    /** The innermost task or step running now, e.g. "extract_recipe". */
    public function current(): ?string
    {
        $last = array_key_last($this->open);

        return $last === null ? null : $this->open[$last]['task'];
    }

    /**
     * Gives a task its prompt version from its first model call, unless it was
     * given one. Only for a call made by the task itself: a trace that runs
     * several steps has several prompts, whose versions stay on their calls.
     */
    public function notePromptVersion(string $version): void
    {
        $last = array_key_last($this->open);

        if ($last === null || $this->open[$last]['trace'] === null || $this->open[$last]['versioned']) {
            return;
        }

        $this->open[$last]['versioned'] = true;
        $this->open[$last]['trace']->update(new TraceBody(version: $version, metadata: ['prompt_version' => $version]));
    }

    /**
     * The id Langfuse shows for a user: a keyed hash of their id, so traces
     * can be grouped by user without telling Langfuse who that is.
     */
    public function userId(mixed $user): ?string
    {
        $id = TraceUserId::from($user);

        if ($id === null || ! $this->config->get('langfuse-bridge.hash_user_ids', true)) {
            return $id;
        }

        $key = $this->config->get('app.key');

        return substr(hash_hmac('sha256', $id, is_string($key) ? $key : ''), 0, 16);
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    private function step(string $task, Closure $work): mixed
    {
        $this->open[] = ['task' => $task, 'trace' => null, 'versioned' => false];
        $index = array_key_last($this->open);

        try {
            return $work();
        } finally {
            unset($this->open[$index]);
            $this->open = array_values($this->open);
        }
    }

    private function close(LangfuseTrace $trace): void
    {
        $this->open = array_values(array_filter($this->open, fn (array $entry): bool => $entry['trace'] !== $trace));

        $langfuse = $this->langfuse();

        if ($langfuse->currentTrace() === $trace) {
            $langfuse->setCurrentTrace(new NullLangfuseTrace);
        }
    }

    /**
     * What Langfuse is shown as the task's output: scalars, arrays and
     * JsonSerializable results, with binary and inline files described rather
     * than sent. Other objects are left out.
     */
    public static function printable(mixed $result): mixed
    {
        $value = match (true) {
            is_scalar($result), is_array($result) => $result,
            $result instanceof JsonSerializable => $result->jsonSerialize(),
            default => null,
        };

        return self::withoutFiles($value);
    }

    private static function withoutFiles(mixed $value): mixed
    {
        if (is_array($value)) {
            return array_map(self::withoutFiles(...), $value);
        }

        if (is_string($value) && ! mb_check_encoding($value, 'UTF-8')) {
            return sprintf('[binary: %d bytes]', strlen($value));
        }

        return ModelCall::withoutInlineFiles($value);
    }

    private function langfuse(): LangfuseClientInterface
    {
        return app(LangfuseClientInterface::class);
    }
}
