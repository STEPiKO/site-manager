<?php

declare(strict_types=1);

namespace SiteManager\Application\Provisioning;

enum OperationType: string
{
    case Identity = 'identity';
    case Directory = 'directory';
    case Access = 'access';
    case Nginx = 'nginx';
    case Fpm = 'fpm';
    case Nuxt = 'nuxt';
    case Registry = 'registry';
}
