<?php

declare(strict_types=1);

namespace ThomasDiLuccio\LangfuseBridge\LaravelAi;

use Illuminate\Contracts\Foundation\Application;
use Laravel\Ai\Events\AgentFailed;
use Laravel\Ai\Events\AgentPrompted;
use Laravel\Ai\Events\PromptingAgent;
use VirgilDotCodes\Langfuse\LaravelAi\LaravelAiSubscriber;

/**
 * The Langfuse package's laravel/ai subscriber, with the run's trace opened
 * under the app's own name first and closed after the package is done.
 *
 * The package adopts a trace that is already current instead of opening
 * "laravel-ai-{Agent}", and leaves an adopted trace for its owner to end;
 * wrapping its handlers keeps that order whatever order listeners register in.
 */
class NamingSubscriber extends LaravelAiSubscriber
{
    public function handlePromptingAgent(PromptingAgent $event): void
    {
        $this->traces()->start($event);

        parent::handlePromptingAgent($event);
    }

    public function handleAgentPrompted(AgentPrompted $event): void
    {
        parent::handleAgentPrompted($event);

        $this->traces()->finish($event);
    }

    public function handleAgentFailed(AgentFailed $event): void
    {
        parent::handleAgentFailed($event);

        $this->traces()->fail($event);
    }

    /**
     * One instance per request or job, whichever class an event listener was
     * registered under: Laravel records the class the subscriber resolved to.
     */
    public static function bind(Application $app): void
    {
        $app->scoped(self::class);
        $app->scoped(LaravelAiSubscriber::class, fn (Application $app): self => $app->make(self::class));
    }

    private function traces(): AgentTraces
    {
        return app(AgentTraces::class);
    }
}
