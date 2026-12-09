<?php

declare(strict_types=1);

namespace SiteManager\Application;

use SiteManager\Infrastructure\LocalFileReader;
use SiteManager\Infrastructure\LocalProcessRunner;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

final class CliFactory
{
    public static function create(string $name, ?Inspector $inspector = null, ?Provisioning\SitePlanner $planner = null): Application
    {
        $inspector ??= new Inspector(new LocalProcessRunner(), new LocalFileReader(), new \SiteManager\Infrastructure\ProcessPrivilegeGateway());
        $logger = new \Monolog\Logger('site-manager');
        $handler = new \Monolog\Handler\StreamHandler('php://stderr');
        $handler->setFormatter(new \Monolog\Formatter\JsonFormatter());
        $logger->pushHandler($handler);
        $app = new Application($name, '0.4.0');
        $topics = $name === 'server' ? ['info' => 'info','status' => 'status','doctor' => 'doctor','services' => 'services','php' => 'php'] : ['list' => 'site-list','info' => 'site-info', 'discover' => 'discover', 'inspect' => 'inspect'];
        foreach ($topics as $commandName => $topic) {
            $command = new Command($commandName);
            $command->setDescription('Inspect '.$topic.' (read only)')->addOption('json', null, InputOption::VALUE_NONE, 'Output JSON');
            if (in_array($topic, ['site-info', 'inspect'], true)) {
                $command->addArgument('domain', InputArgument::REQUIRED);
            }
            if ($topic === 'php') {
                $command->addArgument('action', InputArgument::REQUIRED, 'Supported action: list', null, ['list']);
            }
            $command->setHelp('Read-only inspection. Example: '.$name.' '.$commandName.($topic === 'php' ? ' list' : (in_array($topic, ['site-info','inspect'], true) ? ' sandbox.test' : '')).' --json --no-interaction');
            $command->setCode(static function (InputInterface $input, OutputInterface $output) use ($inspector, $topic, $logger): int {
                if ($topic === 'php' && $input->getArgument('action') !== 'list') {
                    $output->writeln('{"status":"invalid","data":null}', OutputInterface::OUTPUT_RAW);
                    return Command::INVALID;
                }
                $domain = in_array($topic, ['site-info', 'inspect'], true) ? $input->getArgument('domain') : null;
                try {
                    $result = $inspector->inspect($topic, is_string($domain) ? $domain : null)->toArray();
                } catch (\InvalidArgumentException) {
                    $result = ['status' => 'invalid', 'data' => null];
                }
                if ($output->isVerbose()) {
                    $logger->info('inspection.completed', ['operation' => $topic,'status' => $result['status']]);
                }
                (new \SiteManager\Presentation\ResultRenderer())->render(new InspectionResult($result['status'], $result['data'] ?? []), $input, $output, $topic);
                return $result['status'] === 'available' ? Command::SUCCESS : Command::FAILURE;
            });
            $app->add($command);
        }
        if ($name === 'site') {
            $provisioning = new \SiteManager\Infrastructure\SiteManagementGateway();
            $app->add(new \SiteManager\Console\SiteCreateCommand(
                $planner ?? $provisioning,
                $inspector,
                executor: $provisioning,
            ));
            foreach (['db','redis','git','deploy','env','dns','ssl','queue','scheduler'] as $group) {
                $app->add(new \SiteManager\Console\ApplicationCommand($group, $provisioning));
            }
            foreach (['edit','enable','disable','php','logs','remove'] as $operation) {
                $app->add(new \SiteManager\Console\SiteManageCommand($operation, $provisioning));
            }
        }
        return $app;
    }
}
