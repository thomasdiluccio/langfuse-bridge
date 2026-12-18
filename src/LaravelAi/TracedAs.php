<?php

declare(strict_types=1);

namespace ThomasDiLuccio\LangfuseBridge\LaravelAi;

use Attribute;

/**
 * Names a laravel/ai agent's task in Langfuse, e.g. #[TracedAs('write_post')]
 * gives "amplify.write_post" traces tagged "task:write_post".
 *
 * `prompts` lists the files the agent's instructions are built from, relative
 * to the app's base path (a directory counts all files in it). The prompt
 * version is a hash of their contents, so it changes when the template
 * changes and not with the values rendered into it. Without `prompts`, the
 * version is a hash of the agent's instructions as rendered.
 */
#[Attribute(Attribute::TARGET_CLASS)]
final readonly class TracedAs
{
    /**
     * @param  list<string>  $prompts
     */
    public function __construct(
        public string $task,
        public array $prompts = [],
    ) {}
}
