<?php

declare(strict_types=1);

namespace ThomasDiLuccio\LangfuseBridge\Tests\Fixtures;

use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Promptable;
use ThomasDiLuccio\LangfuseBridge\LaravelAi\TracedAs;

#[TracedAs('write_post', prompts: ['resources/prompts/posts'])]
class WritePostAgent implements Agent
{
    use Promptable;

    public function __construct(public string $url = 'https://example.com') {}

    public function instructions(): string
    {
        return "Write a post. Link to {$this->url}.";
    }
}
