<?php

declare(strict_types=1);

use ThomasDiLuccio\LangfuseBridge\Tests\LaravelAiDisabledTestCase;
use ThomasDiLuccio\LangfuseBridge\Tests\LaravelAiTestCase;
use ThomasDiLuccio\LangfuseBridge\Tests\TestCase;

uses(TestCase::class)->in('Feature/ConventionsTest.php', 'Feature/SyncModelPricesTest.php', 'Feature/TasksTest.php', 'Feature/Http', 'Feature/Streams');
uses(LaravelAiTestCase::class)->in('Feature/LaravelAi');
uses(LaravelAiDisabledTestCase::class)->in('Feature/Testing');
