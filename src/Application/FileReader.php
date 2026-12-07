<?php

declare(strict_types=1);

namespace SiteManager\Application;

interface FileReader
{
    public function read(string $path): ?string;
    /** @return list<string> */ public function files(string $pattern): array;
}
