<?php

declare(strict_types=1);

namespace ThomasDiLuccio\LangfuseBridge\Pricing;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\PendingRequest;
use RuntimeException;

/**
 * The project's own model definitions in Langfuse, through its public API.
 * Langfuse-managed definitions (Claude, OpenAI, ...) are left out.
 */
class LangfuseModels
{
    public function __construct(
        private readonly HttpFactory $http,
        private readonly Repository $config,
    ) {}

    /**
     * The current prices of each custom model, from its newest definition.
     *
     * @return array<string, array<string, float>> model name => usage type => USD per token
     */
    public function currentPrices(): array
    {
        $newest = [];
        $page = 1;

        do {
            $body = $this->request()->get('/api/public/models', ['page' => $page, 'limit' => 100])->throw()->json();
            $models = is_array($body['data'] ?? null) ? $body['data'] : [];

            foreach ($models as $model) {
                if (! is_array($model) || ($model['isLangfuseManaged'] ?? true) || ! is_string($model['modelName'] ?? null)) {
                    continue;
                }

                $name = $model['modelName'];
                $startDate = is_string($model['startDate'] ?? null) ? $model['startDate'] : '';

                if (! isset($newest[$name]) || strcmp($startDate, $newest[$name]['startDate']) > 0) {
                    $newest[$name] = ['startDate' => $startDate, 'prices' => $this->defaultTierPrices($model)];
                }
            }

            $totalPages = (int) ($body['meta']['totalPages'] ?? 1);
            $page++;
        } while ($page <= $totalPages);

        return array_map(fn (array $entry): array => $entry['prices'], $newest);
    }

    /**
     * Adds a definition. With a start date, it applies to generations from
     * that moment on and older ones keep the previous price.
     */
    public function create(ModelPrice $price, ?CarbonImmutable $startDate = null): void
    {
        $this->request()->post('/api/public/models', array_filter([
            'modelName' => $price->modelName,
            'matchPattern' => $price->matchPattern(),
            'unit' => 'TOKENS',
            'startDate' => $startDate?->toIso8601ZuluString(),
            'pricingTiers' => [[
                'name' => 'Standard',
                'isDefault' => true,
                'priority' => 0,
                'conditions' => [],
                'prices' => $price->prices,
            ]],
        ], fn (mixed $value): bool => $value !== null))->throw();
    }

    /**
     * @param  array<string, mixed>  $model
     * @return array<string, float>
     */
    private function defaultTierPrices(array $model): array
    {
        $tiers = is_array($model['pricingTiers'] ?? null) ? $model['pricingTiers'] : [];

        foreach ($tiers as $tier) {
            if (is_array($tier) && ($tier['isDefault'] ?? false) && is_array($tier['prices'] ?? null)) {
                return array_map(floatval(...), $tier['prices']);
            }
        }

        // Definitions created with flat prices report them as {usageType: {price}}.
        $prices = is_array($model['prices'] ?? null) ? $model['prices'] : [];

        return array_map(
            fn (mixed $price): float => (float) (is_array($price) ? ($price['price'] ?? 0) : $price),
            $prices,
        );
    }

    private function request(): PendingRequest
    {
        $publicKey = $this->config->get('langfuse.public_key');
        $secretKey = $this->config->get('langfuse.secret_key');
        $baseUrl = $this->config->get('langfuse.base_url');

        if (! is_string($publicKey) || $publicKey === '' || ! is_string($secretKey) || $secretKey === '') {
            throw new RuntimeException('Set LANGFUSE_PUBLIC_KEY and LANGFUSE_SECRET_KEY first.');
        }

        return $this->http
            ->baseUrl(is_string($baseUrl) && $baseUrl !== '' ? rtrim($baseUrl, '/') : 'https://cloud.langfuse.com')
            ->withBasicAuth($publicKey, $secretKey)
            ->acceptJson()
            ->timeout(15);
    }
}
