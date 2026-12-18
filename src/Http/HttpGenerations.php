<?php

declare(strict_types=1);

namespace ThomasDiLuccio\LangfuseBridge\Http;

use Closure;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Support\Str;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use ThomasDiLuccio\LangfuseBridge\Conventions;
use ThomasDiLuccio\LangfuseBridge\PromptVersion;
use ThomasDiLuccio\LangfuseBridge\Tasks;
use Throwable;
use VirgilDotCodes\Langfuse\Contracts\LangfuseClientInterface;
use VirgilDotCodes\Langfuse\Dto\GenerationBody;
use VirgilDotCodes\Langfuse\Dto\TraceBody;
use VirgilDotCodes\Langfuse\Enums\ObservationLevel;
use VirgilDotCodes\Langfuse\Objects\LangfuseGeneration;
use VirgilDotCodes\Langfuse\Objects\LangfuseTrace;
use VirgilDotCodes\Langfuse\Objects\NullLangfuseTrace;

/**
 * Guzzle middleware that records each HTTP call to a model API as a Langfuse
 * generation: in the current trace when there is one (see Tasks), else in a
 * trace of its own. Retries are separate calls, so each attempt is recorded.
 *
 * Use it through the PendingRequest macro: Http::traced()->post(...).
 */
class HttpGenerations
{
    /** Characters of an error response kept as the status message. */
    private const ERROR_EXCERPT = 300;

    public function __construct(
        private readonly Conventions $conventions,
        private readonly PromptVersion $promptVersion,
        private readonly Tasks $tasks,
    ) {}

    /**
     * @param  string|null  $task  Names the trace and the generation when the call is not made inside a task.
     * @param  list<string>  $hosts  Only calls to these hosts are recorded; empty means any host. For a
     *                               middleware every request goes through (Http::globalMiddleware).
     */
    public function middleware(?string $task = null, array $hosts = []): Closure
    {
        $hosts = array_map(strtolower(...), array_values(array_filter($hosts)));

        return fn (callable $handler): Closure => function (RequestInterface $request, array $options) use ($handler, $task, $hosts): PromiseInterface {
            $call = $hosts === [] || in_array(strtolower($request->getUri()->getHost()), $hosts, true)
                ? $this->modelCall($request)
                : null;

            if ($call === null) {
                return $handler($request, $options);
            }

            [$trace, $owned] = $this->traceFor($task ?? $call->endpoint, $call);
            $generation = $this->start($trace, $call, $this->tasks->current() ?? ($owned ? Str::snake(Str::camel($task ?? $call->endpoint)) : null));

            return $handler($request, $options)->then(
                function (ResponseInterface $response) use ($call, $generation, $trace, $owned): ResponseInterface {
                    $this->finish($call, $generation, $response);
                    $this->endOwned($trace, $owned, $response->getStatusCode() < 400 ? null : 'HTTP '.$response->getStatusCode());

                    return $response;
                },
                function (mixed $reason) use ($generation, $trace, $owned): PromiseInterface {
                    $message = $reason instanceof Throwable ? $reason->getMessage() : 'Request failed';
                    $generation->end(statusMessage: $message, level: ObservationLevel::ERROR);
                    $this->endOwned($trace, $owned, $message);

                    return Create::rejectionFor($reason);
                },
            );
        };
    }

    private function modelCall(RequestInterface $request): ?ModelCall
    {
        if ($request->getMethod() !== 'POST' || ! $this->langfuse()->isEnabled()) {
            return null;
        }

        $body = $request->getBody();
        $contents = (string) $body;

        if ($body->isSeekable()) {
            $body->rewind();
        }

        return ModelCall::fromRequest($request->getUri()->getPath(), $contents);
    }

    /**
     * @return array{0: LangfuseTrace, 1: bool} The trace, and whether it was opened for this call alone.
     */
    private function traceFor(string $task, ModelCall $call): array
    {
        $langfuse = $this->langfuse();
        $current = $langfuse->currentTrace();

        if (! $current instanceof NullLangfuseTrace) {
            return [$current, false];
        }

        $task = Str::snake(Str::camel($task));

        return [$langfuse->trace(new TraceBody(
            name: $this->conventions->traceName($task),
            input: $call->input(),
            metadata: ['app' => $this->conventions->app(), 'task' => $task],
            tags: $this->conventions->tags($task),
        )), true];
    }

    /**
     * @param  string|null  $step  The task the call is made for; the model's name when unknown.
     */
    private function start(LangfuseTrace $trace, ModelCall $call, ?string $step): LangfuseGeneration
    {
        $promptText = $call->promptText();
        $version = $promptText === null ? null : $this->promptVersion->ofText($promptText);

        if ($version !== null) {
            $this->tasks->notePromptVersion($version);
        }

        return $trace->generation(new GenerationBody(
            name: $step ?? $call->model,
            input: $call->input(),
            metadata: ['endpoint' => $call->endpoint],
            version: $version,
            model: $call->model,
            modelParameters: $call->parameters(),
        ));
    }

    private function finish(ModelCall $call, LangfuseGeneration $generation, ResponseInterface $response): void
    {
        $body = $response->getBody();
        $contents = (string) $body;

        if ($body->isSeekable()) {
            $body->rewind();
        }

        if ($response->getStatusCode() >= 400) {
            $generation->end(
                statusMessage: 'HTTP '.$response->getStatusCode().': '.mb_substr($contents, 0, self::ERROR_EXCERPT),
                level: ObservationLevel::ERROR,
            );

            return;
        }

        $decoded = json_decode($contents, true);
        $decoded = is_array($decoded) ? $decoded : [];

        // The model stays the one asked for ("mistral-medium-latest"), which is
        // what prices match on; the dated version that answered is kept apart.
        if (is_string($decoded['model'] ?? null) && $decoded['model'] !== '' && $decoded['model'] !== $call->model) {
            $generation->update(new GenerationBody(metadata: ['endpoint' => $call->endpoint, 'responded_model' => $decoded['model']]));
        }

        $generation->end(output: $call->output($decoded), usage: $call->usage($decoded));
    }

    private function endOwned(LangfuseTrace $trace, bool $owned, ?string $error): void
    {
        if (! $owned) {
            return;
        }

        $error === null
            ? $trace->end()
            : $trace->end(statusMessage: $error, level: ObservationLevel::ERROR);
    }

    private function langfuse(): LangfuseClientInterface
    {
        return app(LangfuseClientInterface::class);
    }
}
