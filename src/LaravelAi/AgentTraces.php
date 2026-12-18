<?php

declare(strict_types=1);

namespace ThomasDiLuccio\LangfuseBridge\LaravelAi;

use Illuminate\Support\Str;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Events\AgentFailed;
use Laravel\Ai\Events\AgentPrompted;
use Laravel\Ai\Events\PromptingAgent;
use ReflectionClass;
use ThomasDiLuccio\LangfuseBridge\Conventions;
use ThomasDiLuccio\LangfuseBridge\PromptVersion;
use VirgilDotCodes\Langfuse\Contracts\LangfuseClientInterface;
use VirgilDotCodes\Langfuse\Dto\TraceBody;
use VirgilDotCodes\Langfuse\Enums\ObservationLevel;
use VirgilDotCodes\Langfuse\Objects\LangfuseTrace;
use VirgilDotCodes\Langfuse\Objects\NullLangfuseTrace;

/**
 * The traces NamingSubscriber opens for laravel/ai runs, one per invocation,
 * named after the app and the agent's task.
 */
final class AgentTraces
{
    /** @var array<string, LangfuseTrace> Traces opened here, by invocation id. */
    private array $traces = [];

    public function __construct(
        private readonly Conventions $conventions,
        private readonly PromptVersion $promptVersion,
    ) {}

    public function start(PromptingAgent $event): void
    {
        if (isset($this->traces[$event->invocationId])) {
            return;
        }

        $langfuse = $this->langfuse();

        // A nested agent, or a run inside a trace the app opened itself, joins
        // the trace already in progress.
        if (! $langfuse->currentTrace() instanceof NullLangfuseTrace) {
            return;
        }

        $agent = $event->prompt->agent;
        $tracedAs = $this->tracedAs($agent);
        $task = $tracedAs !== null ? $tracedAs->task : $this->taskFromClass($agent);
        $version = $this->promptVersion->of($agent, $tracedAs);

        $trace = $langfuse->trace(new TraceBody(
            name: $this->conventions->traceName($task),
            version: $version,
            input: $event->prompt->prompt,
            metadata: [
                'app' => $this->conventions->app(),
                'task' => Str::snake(Str::camel($task)),
                'agent' => $agent::class,
                'model' => $event->prompt->model,
                'prompt_version' => $version,
            ],
            tags: $this->conventions->tags($task),
        ));

        $langfuse->setCurrentTrace($trace);
        $this->traces[$event->invocationId] = $trace;
    }

    public function finish(AgentPrompted $event): void
    {
        $trace = $this->release($event->invocationId);

        $trace?->end(output: $event->response->text);
    }

    public function fail(AgentFailed $event): void
    {
        $trace = $this->release($event->invocationId);

        $trace?->update(new TraceBody(metadata: ['error' => $event->exception->getMessage()]));
        $trace?->end(statusMessage: $event->exception->getMessage(), level: ObservationLevel::ERROR);
    }

    private function release(string $invocationId): ?LangfuseTrace
    {
        $trace = $this->traces[$invocationId] ?? null;

        if ($trace === null) {
            return null;
        }

        unset($this->traces[$invocationId]);

        $langfuse = $this->langfuse();

        if ($langfuse->currentTrace() === $trace) {
            $langfuse->setCurrentTrace(new NullLangfuseTrace);
        }

        return $trace;
    }

    private function tracedAs(Agent $agent): ?TracedAs
    {
        $attribute = (new ReflectionClass($agent))->getAttributes(TracedAs::class)[0] ?? null;

        return $attribute?->newInstance();
    }

    /** "WriteSocialPostAgent" gives "write_social_post". */
    private function taskFromClass(Agent $agent): string
    {
        return Str::snake(Str::beforeLast(class_basename($agent), 'Agent') ?: class_basename($agent));
    }

    private function langfuse(): LangfuseClientInterface
    {
        return app(LangfuseClientInterface::class);
    }
}
