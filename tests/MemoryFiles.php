<?php

declare(strict_types=1);

namespace SiteManager\Tests;

use SiteManager\Application\FileReader;

final class MemoryFiles implements FileReader
{
    /** @param array<string,string> $contents */ public function __construct(public array $contents = [])
    {
    }
    public function entries(string $directory): array
    {
        return array_values(array_map('basename', array_filter(array_keys($this->contents), static fn (string $path): bool => dirname($path) === $directory)));
    }
    public function read(string $path): ?string
    {
        return $this->contents[$path] ?? null;
    }
    public function files(string $pattern): array
    {
        return array_values(array_filter(array_keys($this->contents), static fn (string $path): bool => fnmatch($pattern, $path)));
    }
}
