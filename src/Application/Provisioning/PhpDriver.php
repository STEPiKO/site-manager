<?php

declare(strict_types=1);

namespace SiteManager\Application\Provisioning;

final readonly class PhpDriver implements SiteDriver
{
    public function name(): string
    {
        return 'php';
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
        return [];
    }
    public function phpPolicy(): string
    {
        return 'php-under-document-root';
    }
}
