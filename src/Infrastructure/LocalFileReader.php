<?php

declare(strict_types=1);

namespace SiteManager\Infrastructure;

use SiteManager\Application\FileReader;

final class LocalFileReader implements FileReader
{
    public function entries(string $directory): ?array
    {
        for ($path = $directory; $path !== '/' && $path !== '.'; $path = dirname($path)) {
            if (is_link($path)) {
                return null;
            }
        }
        if (!is_dir($directory) || !is_readable($directory) || !is_executable($directory)) {
            return null;
        }
        $entries = @scandir($directory);
        return $entries === false ? null : array_values(array_diff($entries, ['.','..']));
    }
    public function read(string $path): ?string
    {
        $parent = $path;
        while ($parent !== '/' && $parent !== '.') {
            if (is_link($parent)) {
                return null;
            } $parent = dirname($parent);
        }
        if (is_link($path) || !is_file($path) || !is_readable($path)) {
            return null;
        } $value = @file_get_contents($path);
        return $value === false ? null : $value;
    }
    public function files(string $pattern): array
    {
        return glob($pattern) ?: [];
    }
}
