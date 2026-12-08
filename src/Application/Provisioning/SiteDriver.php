<?php

declare(strict_types=1);

namespace SiteManager\Application\Provisioning;

interface SiteDriver
{
    public function name(): string;
    public function usesPhp(): bool;
    public function defaultRoot(): string;
    /** @return list<string> */ public function writablePaths(): array;
    public function phpPolicy(): string;
}
