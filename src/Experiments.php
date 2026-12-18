<?php

declare(strict_types=1);

namespace ThomasDiLuccio\LangfuseBridge;

use VirgilDotCodes\Langfuse\Contracts\LangfuseClientInterface;
use VirgilDotCodes\Langfuse\Dto\CreateDatasetBody;
use VirgilDotCodes\Langfuse\Dto\CreateDatasetItemBody;
use VirgilDotCodes\Langfuse\Dto\ExperimentContext;

/**
 * Datasets and the experiments run over them: the same inputs sent through
 * two setups (a model, an effort, a prompt), each run scored item by item,
 * so Langfuse can lay them side by side.
 *
 * An experiment is not created through the API: Langfuse makes it from the
 * `langfuse.experiment.*` attributes on the traces of its run.
 */
class Experiments
{
    public function __construct(
        private readonly Conventions $conventions,
        private readonly Tasks $tasks,
    ) {}

    /**
     * Creates the dataset, or updates it if it exists, and returns its id
     * (null while Langfuse is off or did not answer).
     *
     * @param  array<string, mixed>  $metadata
     */
    public function dataset(string $name, ?string $description = null, array $metadata = []): ?string
    {
        $langfuse = $this->langfuse();

        if (! $langfuse->isEnabled()) {
            return null;
        }

        $dataset = $langfuse->createDataset(new CreateDatasetBody(
            name: $name,
            description: $description,
            metadata: ['app' => $this->conventions->app(), ...$metadata],
        ));

        return $dataset?->id;
    }

    /**
     * Adds an item to the dataset, or replaces it: the same key always names
     * the same item, so building the dataset twice does not double it.
     *
     * @param  array<string, mixed>  $metadata
     */
    public function item(string $dataset, string $key, mixed $input, mixed $expectedOutput = null, array $metadata = []): string
    {
        $id = self::itemId($dataset, $key);
        $langfuse = $this->langfuse();

        if ($langfuse->isEnabled()) {
            $langfuse->createDatasetItem(new CreateDatasetItemBody(
                datasetName: $dataset,
                input: $input,
                expectedOutput: $expectedOutput,
                metadata: ['key' => $key, ...$metadata],
                id: $id,
            ));
        }

        return $id;
    }

    /**
     * Starts a run of the dataset under a name of its own, which must differ
     * from every earlier run's ("mistral-5-flash high 2026-12-18").
     *
     * @param  array<string, mixed>  $metadata  The setup: model, effort...
     */
    public function run(string $name, ?string $datasetId = null, ?string $description = null, array $metadata = []): ExperimentRun
    {
        return new ExperimentRun(
            ExperimentContext::named($name, datasetId: $datasetId, description: $description, metadata: $metadata),
            $this->conventions,
            $this->tasks,
            $metadata,
        );
    }

    /** Langfuse item ids are unique per project, so the dataset is part of it. */
    public static function itemId(string $dataset, string $key): string
    {
        return substr(hash('sha256', $dataset."\n".$key), 0, 32);
    }

    private function langfuse(): LangfuseClientInterface
    {
        return app(LangfuseClientInterface::class);
    }
}
