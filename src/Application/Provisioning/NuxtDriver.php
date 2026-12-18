<?php

declare(strict_types=1);

namespace SiteManager\Application\Provisioning;

final readonly class NuxtDriver implements SiteDriver
{
    public function name(): string
    {
        return 'nuxt';
    }
    public function usesPhp(): bool
    {
        return false;
    }
    public function defaultRoot(): string
    {
        return 'public';
    }
    public function writablePaths(): array
    {
        return [];
    }
    public function phpPolicy(): string
    {
        return 'deny-php';
    }
}
