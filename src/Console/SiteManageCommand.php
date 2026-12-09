<?php

declare(strict_types=1);

namespace SiteManager\Console;

use SiteManager\Application\DomainName;
use SiteManager\Infrastructure\SiteManagementGateway;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\{InputArgument,InputInterface,InputOption};
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

final class SiteManageCommand extends Command
{
    public function __construct(private readonly string $operation, private readonly SiteManagementGateway $gateway)
    {
        parent::__construct($operation);
    }

    protected function configure(): void
    {
        $this->setDescription(ucfirst($this->operation).' a managed site')->addArgument('domain', InputArgument::REQUIRED, 'Domain in Unicode or Punycode')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Output JSON');
        if ($this->operation === 'php') {
            $this->addArgument('version', InputArgument::OPTIONAL, 'PHP 8.4 or 8.5; omit to show current version');
        }
        if ($this->operation === 'edit') {
            $this->addOption('php', null, InputOption::VALUE_REQUIRED, 'PHP 8.4 or 8.5')
                ->addOption('document-root', null, InputOption::VALUE_REQUIRED, 'Existing public subdirectory; Laravel: public only');
        }
        if ($this->operation === 'remove') {
            $this->addOption('purge', null, InputOption::VALUE_NONE, 'Also permanently delete source, runtime and logs')
                ->addOption('confirm', null, InputOption::VALUE_REQUIRED, 'Repeat the domain to confirm removal without a prompt');
        }
        if ($this->operation === 'logs') {
            $this->addOption('type', null, InputOption::VALUE_REQUIRED, 'access, error or php', 'error')
                ->addOption('lines', null, InputOption::VALUE_REQUIRED, 'Last 1–1000 lines', '100');
        }
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $value = $input->getArgument('domain');
            if (!is_string($value)) {
                throw new \InvalidArgumentException('Domain is required');
            }
            $domain = new DomainName($value);
            $request = ['operation' => $this->operation,'domain' => $domain->ascii];
            if ($this->operation === 'php') {
                $request['php'] = $input->getArgument('version');
            }
            if ($this->operation === 'edit') {
                $request['php'] = $input->getOption('php');
                $request['document_root'] = $input->getOption('document-root');
                if ($request['php'] === null && $request['document_root'] === null) {
                    throw new \InvalidArgumentException('Specify --php or --document-root. Driver and domain changes require a new site.');
                }
            }
            if ($this->operation === 'logs') {
                $lines = $input->getOption('lines');
                if (!is_string($lines) || !ctype_digit($lines) || (int)$lines < 1 || (int)$lines > 1000) {
                    throw new \InvalidArgumentException('--lines must be between 1 and 1000');
                }
                $request['lines'] = (int)$lines;
                $request['log'] = $input->getOption('type');
            }
            if ($this->operation === 'remove') {
                $request['purge'] = (bool)$input->getOption('purge');
                $confirmation = $input->getOption('confirm');
                if ($confirmation === null && $input->isInteractive() && !$input->getOption('json') && !$output->isQuiet()) {
                    $confirmation = (new SymfonyStyle($input, $output))->ask('Type the domain to '.($request['purge'] ? 'PERMANENTLY DELETE source, runtime and logs' : 'remove site configuration (keep data)'));
                }
                if (!is_string($confirmation) || (new DomainName($confirmation))->ascii !== $domain->ascii) {
                    throw new \InvalidArgumentException('Removal cancelled. Explicit confirmation of the domain is required.');
                }
                $request['confirmed'] = true;
            }
            $response = $this->gateway->request($request);
        } catch (\Throwable $error) {
            $response = ['status' => 'blocked','message' => $error->getMessage()];
        }
        if ($input->getOption('json')) {
            $output->writeln(json_encode($response, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), OutputInterface::OUTPUT_RAW);
        } else {
            foreach (['message','log'] as $key) {
                if (is_string($response[$key] ?? null)) {
                    $output->writeln(preg_replace('/[\x00-\x08\x0b-\x1f\x7f]/', '', $response[$key]) ?? '', OutputInterface::OUTPUT_RAW);
                }
            }
        }
        return $response['status'] === 'completed' ? Command::SUCCESS : Command::FAILURE;
    }
}
