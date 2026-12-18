<?php

declare(strict_types=1);

namespace SiteManager\Application;

final class DocumentRoot
{
    public static function validate(string $root, string $driver): void
    {
        if (!preg_match('~^[a-zA-Z0-9_-]+(?:/[a-zA-Z0-9_-]+)*$~D', $root) || strlen($root) > 120 || (in_array($driver, ['laravel','nuxt'], true) && $root !== 'public')) {
            throw new \InvalidArgumentException('Invalid document root');
        }
        foreach (explode('/', strtolower($root)) as $part) {
            if (in_array($part, ['app','bootstrap','config','database','routes','storage','vendor','node_modules','tests','private','secrets','keys','runtime','logs'], true)) {
                throw new \InvalidArgumentException('Document root overlaps private or writable paths');
            }
        }
    }
}
