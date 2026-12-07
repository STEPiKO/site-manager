<?php

declare(strict_types=1);

namespace SiteManager\Application;

interface ProcessRunner
{ /** @param list<string> $arguments */ public function run(array $arguments): ?string;
}
