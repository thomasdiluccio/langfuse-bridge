<?php

declare(strict_types=1);

namespace ThomasDiLuccio\LangfuseBridge\Tests\Fixtures;

use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Promptable;

class ExtractTagsAgent implements Agent
{
    use Promptable;

    public function instructions(): string
    {
        return 'Extract 3 to 10 lowercase tags.';
    }
}
