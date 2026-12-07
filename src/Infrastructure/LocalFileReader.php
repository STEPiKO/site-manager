<?php

declare(strict_types=1);

namespace SiteManager\Infrastructure;

use SiteManager\Application\FileReader;

final class LocalFileReader implements FileReader
{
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
