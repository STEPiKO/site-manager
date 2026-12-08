<?php

declare(strict_types=1);

namespace SiteManager\Application\Provisioning;

enum CheckState: string
{
    case Clear = 'clear';
    case Conflict = 'conflict';
    case Unknown = 'unknown';
}
