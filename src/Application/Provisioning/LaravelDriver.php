<?php

declare(strict_types=1);

namespace SiteManager\Application\Provisioning;

final readonly class LaravelDriver implements SiteDriver
{
    public function name(): string
    {
        return 'laravel';
    }
    public function usesPhp(): bool
    {
        return true;
    }
    public function defaultRoot(): string
    {
        return 'public';
    }
    public function writablePaths(): array
    {
        return ['storage','bootstrap/cache'];
    }
    public function phpPolicy(): string
    {
        return 'front-controller-only';
    }
}
