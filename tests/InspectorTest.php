<?php

declare(strict_types=1);

namespace SiteManager\Tests;

use PHPUnit\Framework\TestCase;
use SiteManager\Application\FileReader;
use SiteManager\Application\ProcessRunner;
use SiteManager\Application\Inspector;

final class InspectorTest extends TestCase
{
    public function testUnavailableSystemIsNotSuccessful(): void
    {
        $process = new class () implements ProcessRunner {
            public function run(array $arguments): ?string
            {
                return null;
            }
        };
        $files = new class () implements FileReader {
            public function entries(string $directory): ?array
            {
                return null;
            }
            public function read(string $path): ?string
            {
                return null;
            } public function files(string $pattern): array
            {
                return [];
            }
        };
        $inspector = new Inspector($process, $files);
        foreach (['info','status','doctor','services','php','site-list','site-info'] as $topic) {
            self::assertSame('unavailable', $inspector->inspect($topic)->status);
        }
        $this->expectException(\InvalidArgumentException::class);
        $inspector->inspect('site-info', '../../etc/passwd');
    }
}
