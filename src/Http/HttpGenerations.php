<?php

declare(strict_types=1);

namespace ThomasDiLuccio\LangfuseBridge\Http;

use Closure;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use ThomasDiLuccio\LangfuseBridge\Generation;
use ThomasDiLuccio\LangfuseBridge\Generations;
use ThomasDiLuccio\LangfuseBridge\PromptVersion;
use Throwable;
use VirgilDotCodes\Langfuse\Contracts\LangfuseClientInterface;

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
        private readonly Generations $generations,
        private readonly PromptVersion $promptVersion,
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

            $promptText = $call->promptText();

            $generation = $this->generations->start(
                task: $task ?? $call->endpoint,
                model: $call->model,
                input: $call->input(),
                parameters: $call->parameters(),
                version: $promptText === null ? null : $this->promptVersion->ofText($promptText),
                metadata: ['endpoint' => $call->endpoint],
            );

            return $handler($request, $options)->then(
                function (ResponseInterface $response) use ($call, $generation): ResponseInterface {
                    $this->finish($call, $generation, $response);

                    return $response;
                },
                function (mixed $reason) use ($generation): PromiseInterface {
                    $generation->fail($reason instanceof Throwable ? $reason->getMessage() : 'Request failed');

                    return Create::rejectionFor($reason);
                },
            );
        };
    }

    private function modelCall(RequestInterface $request): ?ModelCall
    {
        if ($request->getMethod() !== 'POST' || ! app(LangfuseClientInterface::class)->isEnabled()) {
            return null;
        }

        $body = $request->getBody();
        $contents = (string) $body;

        if ($body->isSeekable()) {
            $body->rewind();
        }

        return ModelCall::fromRequest($request->getUri()->getPath(), $contents);
    }

    private function finish(ModelCall $call, Generation $generation, ResponseInterface $response): void
    {
        $body = $response->getBody();
        $contents = (string) $body;

        if ($body->isSeekable()) {
            $body->rewind();
        }

        if ($response->getStatusCode() >= 400) {
            $generation->fail('HTTP '.$response->getStatusCode().': '.mb_substr($contents, 0, self::ERROR_EXCERPT));

            return;
        }

        $decoded = json_decode($contents, true);
        $decoded = is_array($decoded) ? $decoded : [];

        // The model stays the one asked for ("mistral-medium-latest"), which is
        // what prices match on; the dated version that answered is kept apart.
        $generation->end(
            output: $call->output($decoded),
            usage: $call->usage($decoded) ?? [],
            respondedModel: is_string($decoded['model'] ?? null) ? $decoded['model'] : null,
        );
    }
}
