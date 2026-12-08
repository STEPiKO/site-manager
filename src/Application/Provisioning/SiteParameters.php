<?php

declare(strict_types=1);

namespace SiteManager\Application\Provisioning;

use SiteManager\Application\SiteConfiguration;
use SiteManager\Application\DomainName;

final readonly class SiteParameters
{
    public string $domain;
    public DomainName $domainName;
    public string $driver;
    public ?string $phpVersion;
    public string $documentRoot;
    public string $identity;
    public function __construct(string $domain, string $driver, ?string $phpVersion = null, ?string $documentRoot = null, ?string $runtimeIdentity = null)
    {
        $this->domainName = new DomainName($domain);
        $this->domainName->assertFilesystemSafe();
        $domain = $this->domainName->ascii;
        $driver = strtolower(trim($driver));
        $definition = (new DriverRegistry())->get($driver);
        $phpVersion = $phpVersion === null ? null : trim($phpVersion);
        if ($definition->usesPhp() ? !in_array($phpVersion, ['8.4','8.5'], true) : $phpVersion !== null) {
            throw new \InvalidArgumentException('Invalid PHP version');
        }
        $documentRoot = $documentRoot === null ? $definition->defaultRoot() : trim($documentRoot);
        \SiteManager\Application\DocumentRoot::validate($documentRoot, $driver);
        $identity = 'sm_'.substr(hash('sha256', $domain), 0, 24);
        if ($runtimeIdentity !== null && $runtimeIdentity !== $identity) {
            throw new \InvalidArgumentException('Runtime identity must match derived identity');
        }
        $this->domain = $domain;
        $this->driver = $driver;
        $this->phpVersion = $phpVersion;
        $this->documentRoot = $documentRoot;
        $this->identity = $identity;
    }
    public function configuration(): SiteConfiguration
    {
        return new SiteConfiguration($this->domain, $this->driver, $this->phpVersion, true, $this->documentRoot);
    }
}
