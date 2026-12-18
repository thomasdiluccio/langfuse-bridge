<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | App
    |--------------------------------------------------------------------------
    |
    | Short, stable name of the app in Langfuse: "amplify", "home-chef",
    | "ghostwriter". It prefixes trace names ("amplify.write_post"), tags every
    | trace with "app:{name}" and becomes the OpenTelemetry service name,
    | unless LANGFUSE_SERVICE_NAME says otherwise. Defaults to the slug of
    | config('app.name').
    |
    */

    'app' => env('LANGFUSE_BRIDGE_APP'),

    /*
    |--------------------------------------------------------------------------
    | Machine details
    |--------------------------------------------------------------------------
    |
    | The OpenTelemetry SDK describes the machine on every observation: host
    | name and id, OS user, OS version, PHP binary path, process id. None of it
    | helps judge an LLM call, and some of it identifies the developer's
    | laptop, so only the SDK and environment detectors run unless
    | OTEL_PHP_DETECTORS is set explicitly.
    |
    */

    'hide_machine_details' => env('LANGFUSE_BRIDGE_HIDE_MACHINE_DETAILS', true),

    /*
    |--------------------------------------------------------------------------
    | Model prices
    |--------------------------------------------------------------------------
    |
    | Prices Langfuse does not know, in USD per million tokens, pushed with
    | `php artisan langfuse:sync-model-prices`. Langfuse already prices the
    | Claude and OpenAI models. Each entry matches the model name exactly; a
    | price left null is skipped, so fill in the current figures from the
    | provider's pricing page. Changing a price adds a new definition that
    | applies from now on, so past costs keep the price they were made at.
    |
    | Keys of `prices`: input, output, and optionally input_cached_tokens.
    |
    */

    'models' => [
        'mistral-large-latest' => ['input' => null, 'output' => null],
        'mistral-medium-latest' => ['input' => null, 'output' => null],
        'mistral-small-latest' => ['input' => null, 'output' => null],
    ],

];
