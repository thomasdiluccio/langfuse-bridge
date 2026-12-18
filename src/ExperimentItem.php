<?php

declare(strict_types=1);

namespace ThomasDiLuccio\LangfuseBridge;

use Throwable;
use VirgilDotCodes\Langfuse\Objects\LangfuseTrace;

/**
 * What one item of a run gave: its output, or the failure, and how long the
 * work took.
 *
 * @template T
 */
final class ExperimentItem
{
    /**
     * @param  T|null  $output
     */
    public function __construct(
        public readonly LangfuseTrace $trace,
        public readonly mixed $output,
        public readonly ?Throwable $error,
        public readonly float $seconds,
    ) {}

    public function failed(): bool
    {
        return $this->error !== null;
    }

    public function traceId(): ?string
    {
        return $this->trace->getId() === '' ? null : $this->trace->getId();
    }
}
