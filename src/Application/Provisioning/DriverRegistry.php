<?php

declare(strict_types=1);

namespace SiteManager\Application\Provisioning;

final class DriverRegistry
{
    public function get(string $name): SiteDriver
    {
        return match($name) {
            'laravel' => new LaravelDriver(), 'php' => new PhpDriver(), 'static' => new StaticDriver(), default => throw new \InvalidArgumentException('Unsupported driver')
        };
    }
}
