<?php

declare(strict_types=1);

namespace ThomasDiLuccio\LangfuseBridge\Console;

use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Http\Client\RequestException;
use ThomasDiLuccio\LangfuseBridge\Pricing\LangfuseModels;
use ThomasDiLuccio\LangfuseBridge\Pricing\ModelPrice;

/**
 * Pushes the prices in config('langfuse-bridge.models') to Langfuse, so it can
 * compute the cost of models it does not price itself, such as Mistral's.
 */
class SyncModelPricesCommand extends Command
{
    protected $signature = 'langfuse:sync-model-prices {--dry-run : Show what would change without calling the write API}';

    protected $description = 'Send the model prices from config/langfuse-bridge.php to Langfuse';

    public function handle(LangfuseModels $models): int
    {
        $configured = $this->config();

        if ($configured === []) {
            $this->warn('No model has a price in config/langfuse-bridge.php.');

            return self::SUCCESS;
        }

        $current = $models->currentPrices();
        $now = CarbonImmutable::now();

        foreach ($configured as $price) {
            $existing = $current[$price->modelName] ?? null;

            if ($existing !== null && $price->sameAs($existing)) {
                $this->line("{$price->modelName}: up to date");

                continue;
            }

            $action = $existing === null ? 'created' : 'new price from now on';

            if (! $this->option('dry-run')) {
                try {
                    $models->create($price, $existing === null ? null : $now);
                } catch (RequestException $e) {
                    $this->error("{$price->modelName}: refused by Langfuse (HTTP {$e->response->status()})");

                    if ($e->response->status() === 403) {
                        $this->line('  The API key needs the models:CUD permission: use a key whose role may manage models, or set the price in Langfuse under Settings > Models.');
                    }

                    return self::FAILURE;
                }
            }

            $this->info("{$price->modelName}: {$action}".($this->option('dry-run') ? ' (dry run)' : ''));
        }

        return self::SUCCESS;
    }

    /** @return list<ModelPrice> */
    private function config(): array
    {
        $entries = config('langfuse-bridge.models', []);
        $prices = [];

        foreach (is_array($entries) ? $entries : [] as $modelName => $perMillion) {
            if (! is_string($modelName) || ! is_array($perMillion)) {
                continue;
            }

            $price = ModelPrice::fromConfig($modelName, $perMillion);

            if ($price === null) {
                $this->warn("{$modelName}: skipped, set its prices first");

                continue;
            }

            $prices[] = $price;
        }

        return $prices;
    }
}
