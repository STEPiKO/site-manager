<?php

declare(strict_types=1);

namespace SiteManager\Application;

interface FileReader
{
    /** @return list<string>|null Null means enumeration unavailable, including unsafe paths. */
    public function entries(string $directory): ?array;
    public function read(string $path): ?string;
    /** @return list<string> */ public function files(string $pattern): array;
}
