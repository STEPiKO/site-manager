<?php

declare(strict_types=1);

namespace SiteManager\Console;

use SiteManager\Application\{DomainName,InspectionResult};
use SiteManager\Application\Deployment\DeploymentRequest;
use SiteManager\Infrastructure\SiteManagementGateway;
use SiteManager\Presentation\ResultRenderer;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\{InputArgument,InputInterface,InputOption};
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Process\Process;

final class ApplicationCommand extends Command
{
    public function __construct(private readonly string $group, private readonly SiteManagementGateway $gateway)
    {
        parent::__construct($group);
    }

    protected function configure(): void
    {
        $this->setDescription('Manage site '.$this->group);
        if ($this->group !== 'deploy') {
            $this->addArgument('action', InputArgument::REQUIRED, 'Supported action', null, DeploymentRequest::ACTIONS[$this->group]);
        }
        $this->addArgument('domain', InputArgument::REQUIRED, 'Domain in Unicode or Punycode');
        if ($this->group === 'db') {
            $this->addArgument('file', InputArgument::OPTIONAL, 'SQL file for import (readable by the runtime user)');
        }
        $this->addOption('json', null, InputOption::VALUE_NONE, 'Output JSON without secrets')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Validate request and show intent without mutations')
            ->addOption('confirm', null, InputOption::VALUE_REQUIRED, 'Repeat domain to confirm data destruction');
        foreach (match ($this->group) {
            'git' => ['repository','branch'], 'env' => ['file'], 'dns' => ['address'], 'ssl' => ['address','email'],
            'deploy' => ['health-path'], default => [],
        } as $option) {
            $this->addOption($option, null, InputOption::VALUE_REQUIRED);
        }
        if ($this->group === 'deploy') {
            $this->addOption('frontend', null, InputOption::VALUE_NONE, 'Run npm ci and npm run build')
                ->addOption('skip-migrations', null, InputOption::VALUE_NONE, 'Skip Laravel migrations');
        }
    }

    public function run(InputInterface $input, OutputInterface $output): int
    {
        try {
            return parent::run($input, $output);
        } catch (\Symfony\Component\Console\Exception\ExceptionInterface) {
            $message = 'Invalid command arguments. Use site '.$this->group.' --help.';
            $output->writeln($input->hasParameterOption('--json', true)
                ? json_encode(['status' => 'invalid','data' => ['message' => $message]], JSON_THROW_ON_ERROR)
                : $message, OutputInterface::OUTPUT_RAW);
            return Command::INVALID;
        }
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $domain = new DomainName((string)$input->getArgument('domain'));
            $operation = $this->group === 'deploy' ? 'deploy' : $this->group.'.'.$input->getArgument('action');
            $request = ['operation' => $operation,'domain' => $domain->ascii,'dry_run' => (bool)$input->getOption('dry-run')];
            if (!DeploymentRequest::supports($operation)) {
                throw new \InvalidArgumentException('Unsupported action');
            }
            foreach (['repository','branch','address','email','health-path'] as $option) {
                if ($input->hasOption($option) && $input->getOption($option) !== null) {
                    $request[str_replace('-', '_', $option)] = $input->getOption($option);
                }
            }
            if ($this->group === 'deploy') {
                $request['frontend'] = (bool)$input->getOption('frontend');
                $request['skip_migrations'] = (bool)$input->getOption('skip-migrations');
            }
            if ($this->group === 'db' && $input->getArgument('file') !== null) {
                if ($operation !== 'db.import') {
                    throw new \InvalidArgumentException('Only db import accepts a filename');
                }
                $file = realpath((string)$input->getArgument('file'));
                if ($file === false || !is_file($file) || !is_readable($file)) {
                    throw new \InvalidArgumentException('Import file unavailable');
                }
                $request['file'] = $file;
            }
            if ($operation === 'db.import' && !isset($request['file'])) {
                throw new \InvalidArgumentException('SQL filename required');
            }
            if ($operation === 'git.setup' && !isset($request['repository']) && $this->canPrompt($input, $output)) {
                $request['repository'] = (new SymfonyStyle($input, $output))->ask('SSH repository (git@host:owner/repository.git)');
            }
            if ($operation === 'ssl.issue' && !isset($request['email']) && $this->canPrompt($input, $output)) {
                $request['email'] = (new SymfonyStyle($input, $output))->ask('Certificate contact email (issuance accepts the CA terms)');
            }
            if ((in_array($operation, ['db.remove','db.import','redis.clear','redis.remove','ssl.remove'], true)
                || ($operation === 'deploy' && !($request['skip_migrations'] ?? false))) && !$request['dry_run']) {
                $confirmation = $input->getOption('confirm');
                $prompt = $confirmation === null && $this->canPrompt($input, $output);
                if ($prompt && $operation === 'deploy') {
                    $plan = $this->gateway->request(array_replace($request, ['dry_run' => true]));
                    $prompt = ($plan['data']['driver'] ?? null) === 'laravel';
                }
                if ($prompt) {
                    $confirmation = (new SymfonyStyle($input, $output))->ask('Type the domain to confirm '.$operation.' (data may be destroyed)');
                }
                $request['confirmed'] = is_string($confirmation) && (new DomainName($confirmation))->ascii === $domain->ascii;
            }
            DeploymentRequest::validate($request);
            if ($this->group === 'env' && $operation !== 'env.edit' && $input->getOption('file') !== null) {
                throw new \InvalidArgumentException('Only env edit accepts --file');
            }
            if ($operation === 'env.edit' && !$request['dry_run']) {
                if ($input->getOption('file') !== null) {
                    $file = (string)$input->getOption('file');
                    $content = @file_get_contents($file, false, null, 0, 65537);
                    if ($content === false) {
                        throw new \RuntimeException('Environment file unavailable');
                    }
                } else {
                    if (!$this->canPrompt($input, $output)) {
                        throw new \InvalidArgumentException('Use env edit --file in non-interactive/JSON mode');
                    }
                    $response = $this->gateway->request($request);
                    $content = $response['data']['content'] ?? null;
                    if (!is_string($content)) {
                        throw new \RuntimeException('Environment unavailable');
                    }
                    $content = $this->edit($content);
                }
                $request['content'] = $content;
                DeploymentRequest::validate($request);
            }
            $response = $this->gateway->request($request);
            // Секретное содержимое editor protocol никогда не передаётся renderer.
            unset($response['data']['content']);
        } catch (\InvalidArgumentException $error) {
            $response = ['status' => 'blocked','message' => $error->getMessage()];
        } catch (\Throwable) {
            $response = ['status' => 'blocked','message' => 'Application command failed. Check arguments, confirmation and helper availability; output withheld to protect secrets.'];
        }
        $status = (string)$response['status'];
        (new ResultRenderer())->render(new InspectionResult($status, ['message' => $response['message'],'details' => $response['data'] ?? []]), $input, $output, 'application');
        return $status === 'completed' ? Command::SUCCESS : Command::FAILURE;
    }

    private function canPrompt(InputInterface $input, OutputInterface $output): bool
    {
        return $input->isInteractive() && !$input->getOption('json') && !$output->isQuiet() && defined('STDIN') && stream_isatty(STDIN);
    }

    private function edit(string $content): string
    {
        $file = tempnam(sys_get_temp_dir(), 'site-env-');
        if ($file === false) {
            throw new \RuntimeException('Cannot open editor');
        }
        try {
            chmod($file, 0600);
            file_put_contents($file, $content);
            $editor = getenv('EDITOR') ?: '/usr/bin/editor';
            // EDITOR — путь к executable, не shell command; editor работает от вызывающего UID.
            if (preg_match('/\s/', $editor)) {
                throw new \InvalidArgumentException('EDITOR must be an executable path without arguments');
            }
            $process = new Process([$editor,$file]);
            $process->setTimeout(null);
            $process->setTty(true);
            $process->mustRun();
            $result = @file_get_contents($file, false, null, 0, 65537);
            if ($result === false) {
                throw new \RuntimeException('Cannot read editor result');
            }
            return $result;
        } finally {
            unlink($file);
        }
    }
}
