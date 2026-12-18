<?php

declare(strict_types=1);

namespace ThomasDiLuccio\LangfuseBridge;

use Closure;
use Illuminate\Support\Str;
use Throwable;
use VirgilDotCodes\Langfuse\Contracts\LangfuseClientInterface;
use VirgilDotCodes\Langfuse\Dto\ExperimentContext;
use VirgilDotCodes\Langfuse\Dto\ExperimentItemContext;
use VirgilDotCodes\Langfuse\Dto\ScoreBody;
use VirgilDotCodes\Langfuse\Dto\TraceBody;
use VirgilDotCodes\Langfuse\Enums\ObservationLevel;
use VirgilDotCodes\Langfuse\Objects\NullLangfuseTrace;

/**
 * One run of a dataset. Each item runs in a trace of its own, linked to the
 * item and the run; the model calls made while it runs land in that trace.
 */
class ExperimentRun
{
    /**
     * @param  array<string, mixed>  $metadata
     */
    public function __construct(
        public readonly ExperimentContext $experiment,
        private readonly Conventions $conventions,
        private readonly Tasks $tasks,
        private readonly array $metadata = [],
    ) {}

    /**
     * Runs $work for one item of the dataset. A failure is caught and kept on
     * the result, so one bad item does not stop the run.
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @return ExperimentItem<T>
     */
    public function item(string $dataset, string $key, string $task, Closure $work, mixed $input = null, mixed $expectedOutput = null): ExperimentItem
    {
        $langfuse = app(LangfuseClientInterface::class);
        $task = Str::snake(Str::camel($task));
        $trace = new NullLangfuseTrace;

        if ($langfuse->isEnabled()) {
            $trace = $langfuse->trace((new TraceBody(
                name: $this->conventions->traceName($task),
                input: $input,
                metadata: array_filter([
                    'app' => $this->conventions->app(),
                    'task' => $task,
                    'experiment' => $this->experiment->name,
                    'item' => $key,
                    ...$this->metadata,
                ], fn (mixed $value): bool => $value !== null),
                tags: [...$this->conventions->tags($task), 'experiment'],
            ))->forExperimentItem($this->experiment, new ExperimentItemContext(
                itemId: Experiments::itemId($dataset, $key),
                expectedOutput: $expectedOutput,
            )));

            $langfuse->setCurrentTrace($trace);
        }

        $started = hrtime(true);
        $output = null;
        $error = null;

        try {
            // The work's own task becomes a step of this trace, so its model
            // calls are named as they are in production.
            $output = $work();
        } catch (Throwable $e) {
            $error = $e;
        }

        $seconds = (hrtime(true) - $started) / 1e9;

        if ($langfuse->isEnabled()) {
            if ($langfuse->currentTrace() === $trace) {
                $langfuse->setCurrentTrace(new NullLangfuseTrace);
            }

            $error === null
                ? $trace->end(output: Tasks::printable($output))
                : $trace->end(statusMessage: $error->getMessage(), level: ObservationLevel::ERROR);
        }

        return new ExperimentItem($trace, $output, $error, $seconds);
    }

    /**
     * Scores an item's result. Numbers are averaged across the run in
     * Langfuse; a bool is stored as 1 or 0.
     */
    public function score(ExperimentItem $item, string $name, float|int|bool $value, ?string $comment = null): void
    {
        if ($item->trace instanceof NullLangfuseTrace) {
            return;
        }

        $item->trace->score(new ScoreBody(
            name: $name,
            value: is_bool($value) ? ($value ? 1.0 : 0.0) : (float) $value,
            comment: $comment,
            metadata: ['experiment' => $this->experiment->name],
        ));
    }
}
