<?php

declare(strict_types=1);

namespace ThomasDiLuccio\LangfuseBridge\Http;

use Illuminate\Support\Str;
use VirgilDotCodes\Langfuse\Dto\Usage;

/**
 * What one HTTP call to a model API asked for and got back, read from the
 * JSON bodies. Knows the chat completions shape (Mistral, OpenAI), Mistral's
 * OCR and conversations APIs, and Anthropic's messages API.
 */
final readonly class ModelCall
{
    /** Strings longer than this that look like inline files are replaced. */
    private const INLINE_FILE_MIN_LENGTH = 200;

    /** Output text kept per call; OCR of a long document can run to megabytes. */
    private const MAX_OUTPUT_LENGTH = 20_000;

    /**
     * @param  array<string, mixed>  $request
     */
    private function __construct(
        public string $endpoint,
        public string $model,
        private array $request,
    ) {}

    /**
     * Null when the body is not a model call: not JSON, or no model named.
     */
    public static function fromRequest(string $path, string $body): ?self
    {
        $request = json_decode($body, true);

        if (! is_array($request) || self::isAgentDefinition($path)) {
            return null;
        }

        // A Mistral conversation with an agent names the agent, not the model.
        $model = $request['model'] ?? (is_string($request['agent_id'] ?? null) ? 'agent:'.$request['agent_id'] : null);

        if (! is_string($model) || $model === '') {
            return null;
        }

        return new self(self::endpointOf($path), $model, $request);
    }

    /** Creating or updating an agent names a model but asks it nothing. */
    private static function isAgentDefinition(string $path): bool
    {
        return preg_match('#/agents(/[^/]+)?/?$#', $path) === 1;
    }

    /** "chat_completion", "ocr", "conversation", "message", or the path's last segment. */
    private static function endpointOf(string $path): string
    {
        $path = rtrim($path, '/');

        return match (true) {
            str_ends_with($path, '/chat/completions') => 'chat_completion',
            str_ends_with($path, '/ocr') => 'ocr',
            str_ends_with($path, '/conversations') => 'conversation',
            str_ends_with($path, '/messages') => 'message',
            default => Str::snake(Str::afterLast($path, '/')) ?: 'model_call',
        };
    }

    public function input(): mixed
    {
        $input = match ($this->endpoint) {
            'chat_completion' => $this->request['messages'] ?? null,
            'message' => array_filter(['system' => $this->request['system'] ?? null, 'messages' => $this->request['messages'] ?? null]),
            'ocr' => $this->request['document'] ?? null,
            'conversation' => array_filter(['instructions' => $this->request['instructions'] ?? null, 'inputs' => $this->request['inputs'] ?? null]),
            default => array_diff_key($this->request, ['model' => true]),
        };

        return self::withoutInlineFiles($input);
    }

    /**
     * Sampling and format settings, with only the type of a response format:
     * the schema is part of the prompt version, not a parameter to compare.
     *
     * @return array<string, mixed>
     */
    public function parameters(): array
    {
        $parameters = array_intersect_key($this->request, array_flip([
            'temperature', 'top_p', 'max_tokens', 'random_seed', 'reasoning_effort', 'stream',
            'presence_penalty', 'frequency_penalty', 'include_image_base64',
        ]));

        if (is_array($this->request['response_format'] ?? null)) {
            $parameters['response_format'] = $this->request['response_format']['type'] ?? 'custom';
        }

        return $parameters;
    }

    /**
     * The text that fixes how the model behaves on this call: the system
     * prompt and the response schema. Values that change per call belong in
     * the user turn, so this stays the same between calls of one prompt.
     */
    public function promptText(): ?string
    {
        $parts = [];

        foreach (is_array($this->request['messages'] ?? null) ? $this->request['messages'] : [] as $message) {
            if (is_array($message) && ($message['role'] ?? null) === 'system') {
                $parts[] = is_string($message['content'] ?? null) ? $message['content'] : json_encode($message['content']);
            }
        }

        foreach (['system', 'instructions'] as $key) {
            if (isset($this->request[$key])) {
                $parts[] = is_string($this->request[$key]) ? $this->request[$key] : json_encode($this->request[$key]);
            }
        }

        if (is_array($this->request['response_format'] ?? null)) {
            $parts[] = json_encode($this->request['response_format']);
        }

        return $parts === [] ? null : implode("\n\0\n", $parts);
    }

    /**
     * @param  array<string, mixed>  $response
     */
    public function output(array $response): mixed
    {
        $output = match ($this->endpoint) {
            'chat_completion' => $response['choices'][0]['message']['content'] ?? null,
            'message' => self::anthropicText($response['content'] ?? null),
            'ocr' => self::ocrText($response['pages'] ?? null),
            'conversation' => $response['outputs'] ?? null,
            default => $response,
        };

        if (is_string($output) && mb_strlen($output) > self::MAX_OUTPUT_LENGTH) {
            return mb_substr($output, 0, self::MAX_OUTPUT_LENGTH).'… [cut]';
        }

        return self::withoutInlineFiles($output);
    }

    /**
     * @param  array<string, mixed>  $response
     */
    public function usage(array $response): ?Usage
    {
        if (is_array($response['usage_info'] ?? null) && is_int($response['usage_info']['pages_processed'] ?? null)) {
            return Usage::fromBuckets(['pages' => $response['usage_info']['pages_processed']]);
        }

        $usage = is_array($response['usage'] ?? null) ? $response['usage'] : null;

        if ($usage === null) {
            return null;
        }

        // Chat completions and Mistral conversations: inclusive prompt tokens.
        if (is_int($usage['prompt_tokens'] ?? null)) {
            $cached = $usage['prompt_tokens_details']['cached_tokens'] ?? null;

            return Usage::fromBuckets([
                ...Usage::exclusiveBuckets('input', $usage['prompt_tokens'], ['input_cached_tokens' => is_int($cached) ? $cached : null]),
                'output' => is_int($usage['completion_tokens'] ?? null) ? $usage['completion_tokens'] : 0,
            ]);
        }

        // Anthropic: input_tokens already excludes cache reads and writes.
        if (is_int($usage['input_tokens'] ?? null)) {
            return Usage::fromBuckets(array_filter([
                'input' => $usage['input_tokens'],
                'input_cached_tokens' => $usage['cache_read_input_tokens'] ?? null,
                'input_cache_creation' => $usage['cache_creation_input_tokens'] ?? null,
                'output' => $usage['output_tokens'] ?? 0,
            ], is_int(...)));
        }

        return null;
    }

    /**
     * Replaces inline files (data: URLs, long base64 strings) with a short
     * description, so pictures and documents never reach Langfuse.
     */
    public static function withoutInlineFiles(mixed $value): mixed
    {
        if (is_array($value)) {
            return array_map(self::withoutInlineFiles(...), $value);
        }

        if (! is_string($value) || strlen($value) < self::INLINE_FILE_MIN_LENGTH) {
            return $value;
        }

        if (preg_match('#^data:([\w.+/-]+)?(;[^,]*)?,#', $value, $matches) === 1) {
            return sprintf('[inline file: %s, %d bytes]', $matches[1] ?? 'unknown', strlen($value));
        }

        if (preg_match('#^[A-Za-z0-9+/=\r\n]+$#', $value) === 1) {
            return sprintf('[inline base64: %d bytes]', strlen($value));
        }

        return $value;
    }

    private static function anthropicText(mixed $content): mixed
    {
        if (! is_array($content)) {
            return $content;
        }

        $text = array_map(
            fn (mixed $block): string => is_array($block) && is_string($block['text'] ?? null) ? $block['text'] : '',
            $content,
        );

        return implode('', $text);
    }

    private static function ocrText(mixed $pages): ?string
    {
        if (! is_array($pages)) {
            return null;
        }

        $text = array_map(
            fn (mixed $page): string => is_array($page) && is_string($page['markdown'] ?? null) ? $page['markdown'] : '',
            $pages,
        );

        return implode("\n\n---\n\n", $text);
    }
}
