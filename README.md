# langfuse-bridge

Shared Langfuse conventions for Laravel apps that call LLMs: one way to name
traces, privacy defaults, and model prices kept in config. Built on
[virgildotcodes/langfuse-laravel](https://github.com/virgildotcodes/langfuse-laravel),
which does the OpenTelemetry export.

## What it does

- **Names traces after the app and the task**: `{app}.{task}`, tagged
  `app:{app}` and `task:{task}`. The app name is also the OpenTelemetry
  service name.
- **laravel/ai agents**: put `#[TracedAs('write_post', prompts: [...])]` on an
  agent. Each run becomes a named trace, versioned by a short hash of its
  prompt files.
- **Plain HTTP calls to a model API** (Mistral, OpenAI-style chat, OCR, agent
  conversations): `Http::traced('task')->post(...)`, or one global middleware
  limited to the provider's host. Each call is a generation with model,
  parameters, usage and a prompt version read off the system prompt and
  response schema.
- **Calls it cannot see** (an SDK with its own HTTP client, a stream read
  chunk by chunk): `$generation = app(Generations::class)->start('plan',
  model: ..., input: ..., version: ...)`, then `$generation->end(output:
  $text, usage: ['input' => ..., 'output' => ...])` or `->fail($message)`. A
  stream dropped before the end is recorded as a warning.
- **Tasks**: `AiTasks::run('ingest_source', fn () => ..., user: $id)` opens a
  trace for a unit of work. Model calls made inside it, and nested
  `AiTasks::run` steps, land in that trace.
- **Datasets and experiments**: `app(Experiments::class)->dataset('recipes')` and
  `->item('recipes', $key, input: ..., expectedOutput: ...)` upsert a Langfuse
  dataset with stable item ids. `->run('extract · flash-low', $datasetId)`
  opens an experiment run; `$run->item(...)` runs one item as a traced task,
  catches its failure and times it, and `$run->score($item, 'recall', 0.9)`
  grades it. Langfuse lists the run under the dataset to compare with others.
- **Privacy by default**: user ids are sent as a keyed hash, inline files and
  base64 payloads are replaced by a description, and the OpenTelemetry host,
  process and OS detectors are off.
- **Model prices**: `php artisan langfuse:sync-model-prices` pushes the prices
  in `config/langfuse-bridge.php` to Langfuse, so it can cost models it does
  not price itself. A changed price applies from now on; past calls keep
  theirs. The API key needs the `models:CUD` permission.

## Install

The fork it builds on is not on Packagist, so add both repositories:

```json
"repositories": [
    { "type": "vcs", "url": "https://github.com/virgildotcodes/langfuse-laravel" },
    { "type": "vcs", "url": "https://github.com/thomasdiluccio/langfuse-bridge" }
]
```

```bash
composer require thomasdiluccio/langfuse-bridge
php artisan vendor:publish --tag=langfuse-bridge-config
```

```dotenv
LANGFUSE_PUBLIC_KEY=
LANGFUSE_SECRET_KEY=
LANGFUSE_BASE_URL=https://cloud.langfuse.com
LANGFUSE_TRACING_ENVIRONMENT=local
LANGFUSE_BRIDGE_APP=my-app
```

## Tests

In an app's test suite, turn tracing off in `phpunit.xml`
(`LANGFUSE_ENABLED=false`, empty keys) and assert with `Langfuse::fake()`.
For laravel/ai agents, `FakeLangfuse::withLaravelAi()` wires the naming
subscriber to the fake.

```bash
composer install
vendor/bin/pest
```
