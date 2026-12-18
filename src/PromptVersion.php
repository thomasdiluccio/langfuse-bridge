<?php

declare(strict_types=1);

namespace ThomasDiLuccio\LangfuseBridge;

use Illuminate\Support\Facades\File;
use Laravel\Ai\Contracts\Agent;
use Symfony\Component\Finder\SplFileInfo;
use ThomasDiLuccio\LangfuseBridge\LaravelAi\TracedAs;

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
            return $this->ofFiles($tracedAs->prompts);
        }

        return $this->ofText((string) $agent->instructions());
    }

    /**
     * Hash of the files a prompt is built from, relative to the app's base
     * path; a directory counts every file in it.
     *
     * @param  list<string>  $paths
     */
    public function ofFiles(array $paths): string
    {
        return $this->fileHashes[implode("\n", $paths)] ??= $this->hashFiles($paths);
    }

    public function ofText(string $text): string
    {
        return $this->short($text);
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
