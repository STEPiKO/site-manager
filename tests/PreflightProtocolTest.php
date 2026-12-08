<?php

declare(strict_types=1);

namespace SiteManager\Tests;

use PHPUnit\Framework\TestCase;
use SiteManager\Application\DomainName;
use SiteManager\Application\Privilege\{PreflightCodec,PreflightRequest,PreflightResponse};
use SiteManager\Application\Provisioning\{SiteParameters,SiteInfrastructure,ProvisioningPlanner,OperationType};
use Symfony\Component\Process\Process;

final class PreflightProtocolTest extends TestCase
{
    public function testOfflineCrossLanguageContract(): void
    {
        foreach (['static','php','laravel'] as $driver) {
            $site = new SiteParameters('термоосина.рф', $driver, $driver === 'static' ? null : '8.4');
            $request = new PreflightRequest($site);
            $json = PreflightCodec::encodeRequest($request);
            self::assertEquals($request, PreflightCodec::decodeRequest($json));
            $process = new Process(['python3',__DIR__.'/fixtures/preflight_offline.py']);
            $process->setInput($json);
            $process->setTimeout(5);
            $process->mustRun();
            $result = json_decode($process->getOutput(), true, 16, JSON_THROW_ON_ERROR);
            self::assertSame($site->identity, $result['identity']);
            $infra = new SiteInfrastructure($site);
            self::assertSame($infra->nginx, $result['paths']['nginx']);
            self::assertSame($infra->enabled, $result['paths']['nginx_enabled']);
            self::assertSame($infra->socket, $result['paths']['fpm_socket']);
            if ($driver !== 'static') {
                $plan = (new ProvisioningPlanner(new FakeProcesses(), new MemoryFiles()))->plan($site);
                $operation = array_values(array_filter($plan->operations, static fn ($operation): bool => $operation->type === OperationType::Fpm))[0];
                foreach (['pm','max_children','idle_timeout','max_requests','memory_limit'] as $setting) {
                    self::assertSame($result['managed_pool'][$setting], $operation->settings[$setting]);
                }
                self::assertSame($result['managed_pool']['process_max'], $operation->settings['required_process_max']);
            }
            $response = PreflightCodec::decodeResponse(json_encode($result['response'], JSON_THROW_ON_ERROR));
            self::assertSame('ok', $response->status);
            self::assertSame('blocked', $response->readiness);
            self::assertNull(json_decode(PreflightCodec::encodeResponse($response), true)['snapshot']);
            self::assertEquals($response, PreflightCodec::decodeResponse(PreflightCodec::encodeResponse($response)));
        }
    }

    public function testFilesystemEvidenceAndStrictSchema(): void
    {
        $request = PreflightCodec::encodeRequest(new PreflightRequest(new SiteParameters('example.com', 'static')));
        $process = new Process(['python3',__DIR__.'/fixtures/preflight_observation.py']);
        $process->setInput($request);
        $process->setTimeout(5);
        $process->mustRun();
        $response = PreflightCodec::decodeResponse($process->getOutput());
        $source = array_values(array_filter($response->checks, static fn ($check): bool => $check->id === 'fs.source'))[0];
        self::assertSame('clear', $source->state->value);
        self::assertSame('filesystem', $source->evidence[0]->source);
        self::assertSame('absent', $source->evidence[0]->result);
        self::assertSame('blocked', $response->readiness);
        self::assertEquals($response, PreflightCodec::decodeResponse(PreflightCodec::encodeResponse($response)));
        foreach (['nginx.declared_graph' => 'nginx_configuration', 'fpm.8.4.declared_graph' => 'fpm_configuration', 'fpm.8.5.declared_graph' => 'fpm_configuration'] as $id => $expectedSource) {
            $check = array_values(array_filter($response->checks, static fn ($check): bool => $check->id === $id))[0];
            self::assertSame('clear', $check->state->value);
            self::assertSame($expectedSource, $check->evidence[0]->source);
            self::assertSame('present', $check->evidence[0]->result);
        }
        $raw = json_decode($process->getOutput(), true, 16, JSON_THROW_ON_ERROR);
        foreach ([['source' => 'nss-module','resource' => 'source','result' => 'absent'],
            ['source' => 'filesystem','resource' => '../private','result' => 'present'],
            ['source' => 'filesystem','resource' => 'source','result' => true],
            ['source' => 'filesystem','resource' => 'source','result' => 'absent','payload' => 'secret']] as $invalid) {
            $raw['checks'][0]['evidence'] = [$invalid];
            try {
                PreflightCodec::decodeResponse(json_encode($raw, JSON_THROW_ON_ERROR));
                self::fail('Invalid evidence accepted');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testStrictSchemas(): void
    {
        $json = PreflightCodec::encodeRequest(new PreflightRequest(new SiteParameters('example.com', 'static')));
        $cases = [str_replace('"version":2', '"version":true', $json),
            str_replace('"version":2', '"version":2,"version":2', $json),
            str_replace('"version":2', '"version":2,"\\u0076ersion":2', $json),
            str_replace('example.com', 'EXAMPLE.COM', $json),
            str_replace('"document_root":"public"', '"document_root":"public","document_root":"web"', $json),
            str_replace('"php_version":null', '"php_version":8.4', $json), $json.str_repeat(' ', 8192), '[]', '{}'];
        foreach ($cases as $invalid) {
            try {
                PreflightCodec::decodeRequest($invalid);
                self::fail('Invalid request accepted');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $response = PreflightCodec::encodeResponse(new PreflightResponse('ok', str_repeat('a', 32), []));
        foreach ([str_replace('blocked', 'ready', $response), str_replace('"checks":[]', '"checks":{}', $response),
            str_replace('"version":2', '"version":2,"version":2', $response),
            str_replace('"snapshot":null', '"snapshot":{}', $response), $response.str_repeat(' ', 65536)] as $invalid) {
            try {
                PreflightCodec::decodeResponse($invalid);
                self::fail('Invalid response accepted');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testSharedIdnaVectors(): void
    {
        $vectors = json_decode((string)file_get_contents(__DIR__.'/idna/vectors.json'), true, 16, JSON_THROW_ON_ERROR);
        foreach ($vectors as $vector) {
            try {
                $domain = new DomainName($vector['input']);
                self::assertSame($vector['ascii'], $domain->ascii, $vector['id']);
            } catch (\InvalidArgumentException) {
                self::assertNull($vector['ascii'], $vector['id']);
            }
        }
    }

    public function testLegacyNginxFilenamesRemainConflicts(): void
    {
        foreach (['пример.рф','пример.рф.conf','xn--e1afmkfd.xn--p1ai','xn--e1afmkfd.xn--p1ai.conf'] as $entry) {
            $plan = (new ProvisioningPlanner(new FakeProcesses($entry), new MemoryFiles()))->plan(new SiteParameters('пример.рф', 'static'));
            $matches = array_filter($plan->conflicts(), static fn ($check): bool => $check->resource === '/etc/nginx/sites-available/'.$entry);
            self::assertNotEmpty($matches);
        }
    }

    public function testSharedLegacyAliasVectors(): void
    {
        $vectors = json_decode((string)file_get_contents(__DIR__.'/fixtures/legacy_alias_vectors.json'), true, 16, JSON_THROW_ON_ERROR);
        foreach ($vectors['domains'] as $vector) {
            try {
                self::assertSame($vector['canonical'], (new DomainName($vector['input']))->ascii);
            } catch (\InvalidArgumentException) {
                self::assertNull($vector['canonical']);
            }
        }
        foreach ($vectors['files'] as $vector) {
            $plan = (new ProvisioningPlanner(new FakeProcesses($vector['name']), new MemoryFiles()))->plan(new SiteParameters('example.com', 'static'));
            $directory = match ($vector['resource']) {
                'source' => '/var/www/', 'registry' => '/etc/site-manager/sites/', default => '/etc/nginx/sites-available/',
            };
            $matches = array_filter($plan->conflicts(), static fn ($check): bool => $check->resource === $directory.$vector['name']);
            self::assertSame($vector['php_conflict'], $matches !== [], $vector['name']);
        }
    }

    public function testNewInfrastructureModel(): void
    {
        $plan = (new ProvisioningPlanner(new FakeProcesses(), new MemoryFiles()))->plan(new SiteParameters('example.com', 'static'));
        $logs = array_values(array_filter($plan->operations, static fn ($operation): bool => $operation->type === OperationType::Directory && $operation->target === '/var/log/sites/example.com'));
        self::assertSame(['owner' => 'root','group' => 'adm','mode' => '0750'], $logs[0]->settings);
        self::assertSame('/etc/nginx/sites-available/example.com.conf', $plan->infrastructure->nginx);
    }
}
