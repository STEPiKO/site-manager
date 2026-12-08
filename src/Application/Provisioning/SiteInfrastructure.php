<?php

declare(strict_types=1);

namespace SiteManager\Application\Provisioning;

final readonly class SiteInfrastructure
{
    public string $source;
    public string $publicRoot;
    public string $runtime;
    public string $logs;
    public string $nginx;
    public string $enabled;
    public string $registry;
    public ?string $pool;
    public ?string $socket;
    public function __construct(public SiteParameters $site)
    {
        $this->source = '/var/www/'.$site->domain;
        $this->publicRoot = $this->source.($site->documentRoot === '.' ? '' : '/'.$site->documentRoot);
        $this->runtime = '/var/lib/sites/'.$site->domain;
        $this->logs = '/var/log/sites/'.$site->domain;
        $this->nginx = '/etc/nginx/sites-available/'.$site->domain.'.conf';
        $this->enabled = '/etc/nginx/sites-enabled/'.$site->domain.'.conf';
        $this->registry = '/etc/site-manager/sites/'.$site->domain.'.yaml';
        $this->pool = $site->phpVersion === null ? null : '/etc/php/'.$site->phpVersion.'/fpm/pool.d/'.$site->identity.'.conf';
        $this->socket = $site->phpVersion === null ? null : '/run/site-manager/php'.$site->phpVersion.'-fpm-'.$site->identity.'.sock';
        if ($this->socket !== null && strlen($this->socket) >= 108) {
            throw new \InvalidArgumentException('Unix socket path too long');
        }
    }
}
