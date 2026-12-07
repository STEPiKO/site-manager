<?php

declare(strict_types=1);

namespace SiteManager\Application;

use Symfony\Component\Yaml\Yaml;

final readonly class ConfigurationRepository
{
    public function __construct(private FileReader $files)
    {
    }
    public function site(string $domain): ?SiteConfiguration
    {
        SiteConfiguration::validateDomain($domain);
        $text = $this->files->read('/etc/site-manager/sites/'.$domain.'.yaml');
        if ($text === null) {
            return null;
        }
        try {
            $data = Yaml::parse($text, Yaml::PARSE_EXCEPTION_ON_INVALID_TYPE);
        } catch (\Throwable) {
            throw new \InvalidArgumentException('Invalid site configuration');
        }
        if (!is_array($data)) {
            throw new \InvalidArgumentException('Invalid site configuration');
        }
        return SiteConfiguration::fromArray($data, $domain);
    }
    public function configured(): bool
    {
        $text = $this->files->read('/etc/site-manager/config.yaml');
        if ($text === null) {
            return false;
        }
        try {
            $data = Yaml::parse($text, Yaml::PARSE_EXCEPTION_ON_INVALID_TYPE);
        } catch (\Throwable) {
            throw new \InvalidArgumentException('Invalid global configuration');
        }
        if ($data !== ['schema_version' => 1]) {
            throw new \InvalidArgumentException('Invalid global configuration');
        }
        return true;
    }
}
