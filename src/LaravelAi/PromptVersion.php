<?php

declare(strict_types=1);

namespace ThomasDiLuccio\LangfuseBridge\LaravelAi;

use Illuminate\Support\Facades\File;
use Laravel\Ai\Contracts\Agent;
use Symfony\Component\Finder\SplFileInfo;

/**
 * A short hash identifying the prompt an agent ran with, so traces can be
 * compared before and after a prompt change.
 */
final class PromptVersion
{
    /** @var array<string, string> Hashes of prompt files, per set of paths. */
    private array $fileHashes = [];

    public function of(Agent $agent, ?TracedAs $tracedAs): string
    {
        if ($tracedAs !== null && $tracedAs->prompts !== []) {
            return $this->fileHashes[implode("\n", $tracedAs->prompts)] ??= $this->hashFiles($tracedAs->prompts);
        }

        return $this->short((string) $agent->instructions());
    }

    /**
     * @param  list<string>  $paths
     */
    private function hashFiles(array $paths): string
    {
        $contents = [];

        foreach ($paths as $path) {
            $absolute = base_path($path);

            $files = File::isDirectory($absolute)
                ? array_map(fn (SplFileInfo $file): string => $file->getPathname(), File::allFiles($absolute))
                : [$absolute];

            sort($files);

            foreach ($files as $file) {
                $relative = ltrim(substr($file, strlen(base_path())), '/');
                $contents[] = $relative."\n".(File::exists($file) ? File::get($file) : '');
            }
        }

        return $this->short(implode("\n\0\n", $contents));
    }

    private function short(string $text): string
    {
        return substr(hash('sha256', $text), 0, 8);
    }
}
