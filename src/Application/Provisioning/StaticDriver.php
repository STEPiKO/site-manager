<?php

declare(strict_types=1);

namespace SiteManager\Application\Provisioning;

final readonly class StaticDriver implements SiteDriver
{
    public function name(): string
    {
        return 'static';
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
