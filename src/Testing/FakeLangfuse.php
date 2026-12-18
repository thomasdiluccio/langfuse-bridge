<?php

declare(strict_types=1);

namespace ThomasDiLuccio\LangfuseBridge\Testing;

use Illuminate\Support\Facades\Event;
use Laravel\Ai\Events\PromptingAgent;
use ThomasDiLuccio\LangfuseBridge\LaravelAi\NamingSubscriber;
use VirgilDotCodes\Langfuse\LangfuseFacade as Langfuse;
use VirgilDotCodes\Langfuse\LaravelAi\LaravelAiSubscriber;
use VirgilDotCodes\Langfuse\Testing\LangfuseFake;

/**
 * Test helpers for apps using the bridge.
 */
final class FakeLangfuse
{
    /**
     * Fakes Langfuse and traces laravel/ai runs the way production does, even
     * when the test suite switches LANGFUSE_LARAVEL_AI_ENABLED off.
     */
    public static function withLaravelAi(): LangfuseFake
    {
        $fake = Langfuse::fake();

        NamingSubscriber::bind(app());

        if (! self::subscribed()) {
            Event::subscribe(LaravelAiSubscriber::class);
        }

        return $fake;
    }

    private static function subscribed(): bool
    {
        foreach (app('events')->getRawListeners()[PromptingAgent::class] ?? [] as $listener) {
            if (is_array($listener) && is_a($listener[0], LaravelAiSubscriber::class, true)) {
                return true;
            }
        }

        return false;
    }
}
