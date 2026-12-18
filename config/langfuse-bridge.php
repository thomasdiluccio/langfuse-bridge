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
    | User ids
    |--------------------------------------------------------------------------
    |
    | Traces can be grouped by user. By default Langfuse gets a keyed hash of
    | the user's id (HMAC with APP_KEY), stable per app, so it can count and
    | group users without being able to tell who they are.
    |
    */

    'hash_user_ids' => env('LANGFUSE_BRIDGE_HASH_USER_IDS', true),

    /*
    |--------------------------------------------------------------------------
    | Model prices
    |--------------------------------------------------------------------------
    |
    | Prices Langfuse does not know, pushed with
    | `php artisan langfuse:sync-model-prices`. Langfuse already prices the
    | Claude and OpenAI models. Each entry matches the model name exactly; a
    | price left null is skipped, so fill in the current figures from the
    | provider's pricing page. Changing a price adds a new definition that
    | applies from now on, so past costs keep the price they were made at.
    |
    | Keys: input, output and input_cached_tokens for tokens, or pages for
    | OCR, in USD per million units (a page price of $1 per 1000 pages is
    | 1000 per million).
    |
    */

    'models' => [
        'mistral-large-latest' => ['input' => null, 'output' => null],
        'mistral-medium-latest' => ['input' => null, 'output' => null],
        'mistral-small-latest' => ['input' => null, 'output' => null],
    ],

];
