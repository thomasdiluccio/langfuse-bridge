<?php

declare(strict_types=1);

namespace ThomasDiLuccio\LangfuseBridge;

use ThomasDiLuccio\LangfuseBridge\Http\ModelCall;
use VirgilDotCodes\Langfuse\Dto\GenerationBody;
use VirgilDotCodes\Langfuse\Dto\Usage;
use VirgilDotCodes\Langfuse\Enums\ObservationLevel;
use VirgilDotCodes\Langfuse\Objects\LangfuseGeneration;
use VirgilDotCodes\Langfuse\Objects\LangfuseTrace;

/**
 * One model call in progress, from Generations::start(). End it once, with
 * end() or fail(). A handle dropped without either, such as a stream the
 * reader stopped reading, ends as a warning when it is destroyed.
 */
final class Generation
{
    /** Characters of output kept: enough for any answer worth reading in Langfuse. */
    public const OUTPUT_LIMIT = 20_000;

    private bool $ended = false;

    /**
     * @param  array<string, mixed>  $metadata
     */
    public function __construct(
        private readonly ?LangfuseGeneration $generation,
        private readonly ?LangfuseTrace $ownedTrace,
        private readonly string $model = '',
        private readonly array $metadata = [],
    ) {}

    /** A handle that records nothing, for when Langfuse is off. */
    public static function none(): self
    {
        $none = new self(null, null);
        $none->ended = true;

        return $none;
    }

    /**
     * @param  Usage|array<string, int|null>  $usage  Langfuse usage types, each exclusive of the others:
     *                                                input, output, input_cached_tokens, input_cache_creation_1h...
     * @param  string|null  $respondedModel  The model that answered, when it is not the one asked for (a dated
     *                                       version, a fallback). Kept in metadata; prices match the one asked for.
     */
    public function end(mixed $output = null, Usage|array $usage = [], ?string $respondedModel = null): void
    {
        $this->finish($output, $usage, $respondedModel, null, null);
    }

    /**
     * @param  Usage|array<string, int|null>  $usage  What the failed call still cost, if the provider said.
     */
    public function fail(string $message, mixed $output = null, Usage|array $usage = []): void
    {
        $this->finish($output, $usage, null, $message, ObservationLevel::ERROR);
    }

    public function __destruct()
    {
        $this->finish(null, [], null, 'stopped before the end', ObservationLevel::WARNING);
    }

    /**
     * @param  Usage|array<string, int|null>  $usage
     */
    private function finish(mixed $output, Usage|array $usage, ?string $respondedModel, ?string $message, ?ObservationLevel $level): void
    {
        if ($this->ended || $this->generation === null) {
            return;
        }

        $this->ended = true;
        $output = $this->printable($output);

        if ($respondedModel !== null && $respondedModel !== '' && $respondedModel !== $this->model) {
            $this->generation->update(new GenerationBody(metadata: [...$this->metadata, 'responded_model' => $respondedModel]));
        }

        if (is_array($usage)) {
            $usage = array_filter($usage, is_int(...));
            $usage = $usage === [] ? null : Usage::fromBuckets($usage);
        }

        $this->generation->end(
            output: $output,
            usage: $usage,
            statusMessage: $message,
            level: $level,
        );

        $this->ownedTrace?->end(output: $output, statusMessage: $message, level: $level);
    }

    private function printable(mixed $output): mixed
    {
        $output = ModelCall::withoutInlineFiles($output);

        if (is_string($output) && mb_strlen($output) > self::OUTPUT_LIMIT) {
            return mb_substr($output, 0, self::OUTPUT_LIMIT).sprintf(' [%d more characters]', mb_strlen($output) - self::OUTPUT_LIMIT);
        }

        return $output;
    }
}
