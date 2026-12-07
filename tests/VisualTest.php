<?php

declare(strict_types=1);

namespace SiteManager\Tests;

use PHPUnit\Framework\TestCase;
use SiteManager\Application\InspectionResult;
use SiteManager\Presentation\ResultRenderer;
use Symfony\Component\Console\Input\{ArrayInput,InputDefinition,InputOption};
use Symfony\Component\Console\Output\BufferedOutput;

final class VisualTest extends TestCase
{
    /** @param array<string,mixed> $data */
    private function draw(string $topic, array $data, int $width, bool $unicode = false, bool $ansi = false): string
    {
        $input = new ArrayInput([], new InputDefinition([new InputOption('json', null, InputOption::VALUE_NONE)]));
        $output = new BufferedOutput(32, $ansi);
        (new ResultRenderer($width, $unicode))->render(new InspectionResult('available', $data), $input, $output, $topic);
        return $output->fetch();
    }
    public function testWidthsAndLongIdentifiers(): void
    {
        $unit = 'very-long-site-specific-background-worker-for-example.test.service';
        foreach ([60,80,120] as $width) {
            $text = $this->draw('services', ['checks' => [$unit => 'inactive'],'startup' => [$unit => 'disabled']], $width);
            self::assertStringContainsString($unit, $text);
            self::assertStringNotContainsString('Status: available', $text);
            self::assertStringNotContainsString("\033", $text);
            self::assertStringContainsString('inactive: 1', $text);
            self::assertSame($text, $this->draw('services', ['checks' => [$unit => 'inactive'],'startup' => [$unit => 'disabled']], $width));
        }
    }
    public function testUptimeAndComposer(): void
    {
        self::assertSame('1d 1h 1m 1s', ResultRenderer::uptime('90061.9 999999'));
        self::assertSame('unavailable', ResultRenderer::uptime(null));
        self::assertSame('1.0 GiB', ResultRenderer::bytes(1073741824));
        $text = $this->draw('info', ['uptime' => '90061.9 999999','composer' => 'Composer version 2.11.3 2026-01-01'], 80);
        self::assertStringContainsString('Server information', $text);
        self::assertStringContainsString('2.11.3', $text);
        self::assertStringNotContainsString('999999', $text);
        self::assertStringNotContainsString('2026-01-01', $text);
    }
    public function testBarsAndColors(): void
    {
        foreach ([74 => '32',75 => '33',90 => '31'] as $used => $color) {
            $data = ['memory_bytes' => ['MemTotal' => 100,'MemAvailable' => 100 - $used]];
            foreach ([60,80,120] as $width) {
                $unicode = $this->draw('status', $data, $width, true, true);
                self::assertStringContainsString('█', $unicode);
                self::assertStringContainsString("\033[".$color.'m', $unicode);
                $ascii = $this->draw('status', $data, $width);
                self::assertStringContainsString('#', $ascii);
                self::assertStringNotContainsString('█', $ascii);
                self::assertStringNotContainsString("\033", $ascii);
            }
        }
    }
    public function testEmptyAndUnavailable(): void
    {
        $text = $this->draw('discover', ['hosts' => []], 60);
        self::assertStringNotContainsString('Templates',$text);
        self::assertStringContainsString('unavailable',$this->draw('info',[],80));
    }
}
