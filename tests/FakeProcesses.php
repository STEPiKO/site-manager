<?php

declare(strict_types=1);

namespace SiteManager\Tests;

use SiteManager\Application\ProcessRunner;

final class FakeProcesses implements ProcessRunner
{
    /** @var list<list<string>> */ public array $calls = [];
    public function __construct(private ?string $response = null)
    {
    }
    public function run(array $arguments): ?string
    {
        $this->calls[] = $arguments;
        return $this->response;
    }
}
