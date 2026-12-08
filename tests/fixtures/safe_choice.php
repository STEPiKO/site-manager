<?php

declare(strict_types=1);

require dirname(__DIR__, 2).'/vendor/autoload.php';

use SiteManager\Console\SafeChoice;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Output\ConsoleOutput;
use Symfony\Component\Console\Style\SymfonyStyle;

$output = new ConsoleOutput();
$output->setDecorated(false);
$io = new SymfonyStyle(new ArgvInput(), $output);
$driver = SafeChoice::ask($io, 'Application driver', ['laravel','php','static']);
$php = SafeChoice::ask($io, 'PHP version', ['8.4','8.5']);
$output->writeln('Selected: '.$driver.' '.$php);
