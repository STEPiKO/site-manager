<?php

declare(strict_types=1);

namespace SiteManager\Tests;

use PHPUnit\Framework\TestCase;
use SiteManager\Application\{CliFactory,Inspector};
use SiteManager\Presentation\ResultRenderer;
use Symfony\Component\Console\Tester\ApplicationTester;

final class PresentationTest extends TestCase
{
    public function testPlainAndQuietOutput(): void
    {
        $app = CliFactory::create('site', new Inspector(new FakeProcesses(), new MemoryFiles(['/etc/site-manager/config.yaml' => 'schema_version: 1'])));
        $app->setAutoExit(false);
        $tester = new ApplicationTester($app);
        $tester->run(['command' => 'list','--no-ansi' => true,'--no-interaction' => true], ['capture_stderr_separately' => true]);
        self::assertStringContainsString('No registered sites.', $tester->getDisplay());
        self::assertStringNotContainsString("\033", $tester->getDisplay());
        self::assertSame('', $tester->getErrorOutput());
        $tester->run(['command' => 'list','--quiet' => true]);
        self::assertSame('', $tester->getDisplay());
    }
    public function testResourceFormatting(): void
    {
        self::assertSame('1.0 MiB', ResultRenderer::bytes(1048576));
        self::assertStringContainsString('50.0%', ResultRenderer::usage(2048, 1024));
        self::assertStringContainsString('not configured', ResultRenderer::usage(0, 0));
    }
}
