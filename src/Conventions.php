<?php

declare(strict_types=1);

namespace ThomasDiLuccio\LangfuseBridge;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Support\Str;

/**
 * The names and tags every app uses, so traces from all apps can be filtered
 * and compared side by side in one Langfuse project.
 */
final readonly class Conventions
{
    public function __construct(private Repository $config) {}

    /** Short, slugged name of this app, e.g. "home-chef". */
    public function app(): string
    {
        foreach (['langfuse-bridge.app', 'app.name'] as $key) {
            $app = $this->config->get($key);

            if (is_string($app) && $app !== '') {
                return Str::slug($app);
            }
        }

        return 'laravel';
    }

    /** Trace name for one feature of this app, e.g. "amplify.write_post". */
    public function traceName(string $feature): string
    {
        return $this->app().'.'.Str::snake(Str::camel($feature));
    }

    /**
     * Tags for a trace: the app, then the task when there is one.
     *
     * @return list<string>
     */
    public function tags(?string $task = null): array
    {
        $tags = ['app:'.$this->app()];

        if ($task !== null && $task !== '') {
            $tags[] = 'task:'.Str::snake(Str::camel($task));
        }

        return $tags;
    }
}
