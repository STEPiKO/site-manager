<?php

declare(strict_types=1);

namespace SiteManager\Application\Provisioning;

final class DriverRegistry
{
    /** @return list<string> */
    public function names(): array
    {
        return ['laravel','php','static','nuxt'];
    }
    public function get(string $name): SiteDriver
    {
        return match($name) {
            'laravel' => new LaravelDriver(), 'php' => new PhpDriver(), 'static' => new StaticDriver(), 'nuxt' => new NuxtDriver(), default => throw new \InvalidArgumentException('Unsupported driver')
        };
    }
}
