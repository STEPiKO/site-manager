<?php

declare(strict_types=1);

namespace SiteManager\Application;

enum RegistryState: string
{
    case Found = 'found';
    case Absent = 'absent';
    case Unavailable = 'unavailable';
    case Invalid = 'invalid';
}
