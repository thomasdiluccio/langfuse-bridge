<?php

declare(strict_types=1);

namespace ThomasDiLuccio\LangfuseBridge\Pricing;

/**
 * The price of one model, in USD per token, keyed by Langfuse usage type
 * ("input", "output", "input_cached_tokens").
 */
final readonly class ModelPrice
{
    /**
     * @param  array<string, float>  $prices
     */
    public function __construct(
        public string $modelName,
        public array $prices,
    ) {}

    /**
     * From a config entry in USD per million tokens. Null when a price is
     * missing, so an entry nobody has filled in yet is never pushed.
     *
     * @param  array<string, mixed>  $perMillion
     */
    public static function fromConfig(string $modelName, array $perMillion): ?self
    {
        $prices = [];

        foreach ($perMillion as $usageType => $price) {
            if ($price === null) {
                continue;
            }

            if (! is_int($price) && ! is_float($price)) {
                return null;
            }

            $prices[$usageType] = $price / 1_000_000;
        }

        if (! isset($prices['input'], $prices['output'])) {
            return null;
        }

        ksort($prices);

        return new self($modelName, $prices);
    }

    /** Regex Langfuse matches against generation.model: this name, exactly. */
    public function matchPattern(): string
    {
        return '(?i)^'.preg_quote($this->modelName, null).'$';
    }

    /**
     * @param  array<string, float>  $prices
     */
    public function sameAs(array $prices): bool
    {
        ksort($prices);

        if (array_keys($prices) !== array_keys($this->prices)) {
            return false;
        }

        foreach ($this->prices as $usageType => $price) {
            if (abs($price - $prices[$usageType]) > 1e-12) {
                return false;
            }
        }

        return true;
    }
}
