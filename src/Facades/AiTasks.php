<?php

declare(strict_types=1);

namespace ThomasDiLuccio\LangfuseBridge\Facades;

use Illuminate\Support\Facades\Facade;
use ThomasDiLuccio\LangfuseBridge\Tasks;

/**
 * @method static mixed run(string $task, \Closure $work, mixed $input = null, mixed $user = null, ?string $session = null, ?string $promptVersion = null, array<string, mixed> $metadata = [])
 * @method static string|null current()
 * @method static string|null userId(mixed $user)
 *
 * @see Tasks
 */
class AiTasks extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return Tasks::class;
    }
}
