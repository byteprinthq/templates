<?php

declare(strict_types=1);

namespace Templates;

/**
 * Puts files in the place of others by moving only: nothing is written over, so a full disk or a break in the middle never leaves half a file.
 * The new ones wait in .templates/<job>/new, the old ones go to .templates/<job>/old. What lies where says how far it is.
 */
final readonly class Swap
{
    /** Files handled at once. */
    public const int SOME = 120;

    public function __construct(private Files $files, private string $home) {}

    /** @param list<string> $paths */
    public function forth(array $paths): void
    {
        $this->files->swap(array_map(fn (string $path): array => [$path, "$this->home/old/$path", "$this->home/new/$path"], $paths));
    }

    /** Files that would stand in the way go to the old ones. @param list<string> $paths */
    public function aside(array $paths): void
    {
        $is = $this->files->are([...$paths, ...array_map(fn (string $path): string => "$this->home/old/$path", $paths)]);
        $this->files->move(array_values(array_map(fn (string $path): array => [$path, "$this->home/old/$path"], array_filter($paths, fn (string $path): bool => $is[$path] && ! $is["$this->home/old/$path"]))));
    }

    /**
     * The files of before stand in their places again. What was put there goes back to where it waited, so that what lies where still says how far it
     * is: an old file that stands in its place again is never taken for one of the new ones.
     *
     * @param  list<string>  $paths
     */
    public function back(array $paths): void
    {
        $is = $this->files->are(array_merge(...array_map(fn (string $path): array => [$path, "$this->home/new/$path"], $paths)));
        $this->files->move(array_values(array_map(fn (string $path): array => [$path, "$this->home/new/$path"], array_filter($paths, fn (string $path): bool => $is[$path] && ! $is["$this->home/new/$path"]))));
        $this->return($paths);
    }

    /** What was laid aside, back to its place if that is free. @param list<string> $paths */
    public function return(array $paths): void
    {
        $is = $this->files->are(array_merge(...array_map(fn (string $path): array => [$path, "$this->home/old/$path"], $paths)));
        $this->files->move(array_values(array_map(fn (string $path): array => ["$this->home/old/$path", $path], array_filter($paths, fn (string $path): bool => $is["$this->home/old/$path"] && ! $is[$path]))));
    }
}
