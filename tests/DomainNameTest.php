<?php

declare(strict_types=1);

namespace SiteManager\Tests;

use PHPUnit\Framework\TestCase;
use SiteManager\Application\{DomainName,ConfigurationRepository,Discovery};
use SiteManager\Application\Provisioning\{SiteParameters,SiteInfrastructure,ProvisioningPlanner};

final class DomainNameTest extends TestCase
{
    public function testEquivalentIdentity(): void
    {
        foreach (['пример.рф','сессия-под-ключ.рф','личный.кабинет.пример.рф'] as $unicode) {
            $name = new DomainName($unicode);
            self::assertSame($unicode, $name->unicode);
            $base = new SiteInfrastructure(new SiteParameters($unicode, 'laravel', '8.5'));
            foreach ([$name->ascii,mb_strtoupper($unicode).'.',strtoupper($name->ascii).'.'] as $alias) {
                self::assertEquals($name, new DomainName($alias));
                self::assertEquals($base, new SiteInfrastructure(new SiteParameters($alias, 'laravel', '8.5')));
            }
        }
        self::assertSame('xn--e1afmkfd.xn--p1ai', (new DomainName('пример.рф'))->ascii);
        self::assertNotSame((new DomainName('faß.de'))->ascii, (new DomainName('fass.de'))->ascii);
    }
    public function testInvalidInputs(): void
    {
        foreach (['пример.рф..','https://пример.рф','пример.рф:80','*.пример.рф','../пример.рф',"пример.рф\n",'xn--.ru','xn--a.ru','a_b.ru',str_repeat('я', 64).'.рф',"a\u{200D}b.ru",'пример.рф;deny all'] as $input) {
            try {
                new DomainName($input);
                self::fail('Accepted '.$input);
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }
    public function testLookupAndLegacyConflict(): void
    {
        $ascii = (new DomainName('пример.рф'))->ascii;
        $yaml = "domain: пример.рф\ndriver: static\nenabled: true";
        $files = new MemoryFiles(['/etc/site-manager/sites/'.$ascii.'.yaml' => $yaml,'/etc/nginx/sites-available/legacy' => 'server { server_name пример.рф; root /var/www/пример.рф/public; }']);
        self::assertSame($ascii, (new ConfigurationRepository($files))->site('ПРИМЕР.РФ.')?->domain);
        self::assertSame('available', (new Discovery($files))->inspect($ascii)->status);
        $plan = (new ProvisioningPlanner(new FakeProcesses("пример.рф\0"), $files))->plan(new SiteParameters($ascii, 'static'));
        self::assertNotEmpty(array_filter($plan->conflicts(), static fn ($check): bool => $check->resource === '/var/www/пример.рф'));
        $files->contents['/etc/site-manager/sites/пример.рф.yaml'] = $yaml;
        $this->expectException(\InvalidArgumentException::class);
        (new ConfigurationRepository($files))->site($ascii);
    }
    public function testFilenameBudget(): void
    {
        $domain = implode('.', array_fill(0, 4, str_repeat('a', 62)));
        self::assertSame(251, strlen((new DomainName($domain))->ascii));
        $this->expectException(\InvalidArgumentException::class);
        new SiteParameters($domain, 'static');
    }
}
