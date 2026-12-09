<?php

declare(strict_types=1);

namespace SiteManager\Console;

use SiteManager\Application\{DomainName,InspectionResult,Inspector};
use SiteManager\Application\Provisioning\{BlockedSiteExecutor,DriverRegistry,ExecutionResult,SiteExecutor,SiteParameters,SitePlanner};
use SiteManager\Presentation\ResultRenderer;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Completion\{CompletionInput,CompletionSuggestions};
use Symfony\Component\Console\Input\{InputArgument,InputInterface,InputOption,StreamableInputInterface};
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

final class SiteCreateCommand extends Command
{
    public function __construct(
        private readonly SitePlanner $planner,
        private readonly Inspector $inventory,
        private readonly ResultRenderer $renderer = new ResultRenderer(),
        private readonly DriverRegistry $drivers = new DriverRegistry(),
        private readonly SiteExecutor $executor = new BlockedSiteExecutor(),
    ) {
        parent::__construct('create');
    }

    protected function configure(): void
    {
        $this->setDescription('Build a site provisioning plan (privileged execution is security-gated)')
            ->addArgument('domain', InputArgument::OPTIONAL, 'Domain in Unicode or Punycode')
            ->addOption('driver', null, InputOption::VALUE_REQUIRED, 'Application driver: laravel, php or static')
            ->addOption('php', null, InputOption::VALUE_REQUIRED, 'PHP version; installed inventory supplies interactive choices')
            ->addOption('document-root', null, InputOption::VALUE_REQUIRED, 'Relative public subdirectory (default: public; Laravel: public only)')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Plan only; never execute site mutations')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Output JSON only; never prompt')
            ->setHelp(<<<'HELP'
Privileged execution requires independently approved and installed helper authority.
Approvals are currently closed. --dry-run never creates site resources.
Preflight uses the installed fixed helper with sudo -n, or local read-only fallback when absent. Mandatory UNKNOWN checks block readiness.
Architecture approval permits development only. ICU, configtest/reload and execution
activation approvals remain mandatory; profile/baseline checks do not authorize writes.

Examples:
  site create
  site create пример.рф --driver=laravel --php=8.5 --dry-run
  site create example.com --driver=php --php=8.4 --document-root=web --no-interaction
  site create example.com --driver=static --json

Domain and driver are required. PHP drivers also require --php. Missing values are
requested only in an interactive terminal. --json, --quiet, --no-interaction and
non-TTY input never prompt. Static rejects --php. Explicit supported PHP versions
are checked by the planner; inaccessible or missing runtimes block readiness.
READY describes preconditions only, never executed changes. Exit codes:
0 ready dry-run/completed execution, 1 blocked/execution gate/operational failure, 2 invalid input.
HELP);
    }

    public function run(InputInterface $input, OutputInterface $output): int
    {
        try {
            return parent::run($input, $output);
        } catch (\Symfony\Component\Console\Exception\ExceptionInterface) {
            // Ошибка разбора может возникнуть до чтения --json: используем исходные flags.
            $safeInput = new \Symfony\Component\Console\Input\ArrayInput([
                '--json' => $input->hasParameterOption('--json', true),
                '--dry-run' => $input->hasParameterOption('--dry-run', true),
            ], new \Symfony\Component\Console\Input\InputDefinition([
                new InputOption('json', null, InputOption::VALUE_NONE),
                new InputOption('dry-run', null, InputOption::VALUE_NONE),
            ]));
            return $this->failure($safeInput, $output, 'invalid', 'invalid_input', 'Invalid command arguments or options. Use site create --help.', Command::INVALID);
        }
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $domain = $this->text($input->getArgument('domain'));
            $driver = $this->text($input->getOption('driver'));
            $php = $this->text($input->getOption('php'));
            $root = $this->text($input->getOption('document-root'));
            $interactive = $this->canPrompt($input, $output);
            $io = new SymfonyStyle($input, $output);
            if ($domain === null && $interactive) {
                $domain = $io->ask('Domain (Unicode or Punycode)', null, static function (mixed $value): string {
                    if (!is_string($value)) {
                        throw new \InvalidArgumentException('Domain is required');
                    }
                    // QuestionHelper сохраняет маркеры bracketed paste некоторых терминалов.
                    // Снимаем только парную внешнюю оболочку; содержимое проверяет DomainName.
                    if (str_starts_with($value, "\033[200~") && str_ends_with($value, "\033[201~")) {
                        $value = substr($value, 6, -6);
                    }
                    try {
                        return (new DomainName($value))->unicode;
                    } catch (\InvalidArgumentException $exception) {
                        // Не печатаем исходную строку или escape sequences в диагностике.
                        if (preg_match_all('/[\x00-\x1f\x7f]/', $value, $matches)) {
                            $codes = array_unique(array_map(static fn (string $byte): string => sprintf('0x%02X', ord($byte)), $matches[0]));
                            throw new \InvalidArgumentException('Invalid domain: terminal input contains control bytes '.implode(', ', $codes).'.', 0, $exception);
                        }
                        if (!preg_match('//u', $value)) {
                            throw new \InvalidArgumentException('Invalid domain: terminal input is not valid UTF-8.', 0, $exception);
                        }
                        throw $exception;
                    }
                });
            }
            if ($domain === null) {
                throw new \InvalidArgumentException('Domain is required');
            }
            new DomainName($domain);
            if ($driver === null && $interactive) {
                $driver = SafeChoice::ask($io, 'Application driver', $this->drivers->names());
            }
            if ($driver === null) {
                throw new \InvalidArgumentException('--driver is required');
            }
            $driver = strtolower(trim($driver));
            $definition = $this->drivers->get($driver);
            if ($definition->usesPhp() && $php === null) {
                if (!$interactive) {
                    throw new \InvalidArgumentException('--php is required for this driver');
                }
                $choices = $this->phpChoices();
                if ($choices === []) {
                    return $this->failure($input, $output, 'unavailable', 'php_inventory_unavailable', 'No supported installed PHP CLI/FPM runtime is available for selection. Supply --php explicitly to inspect a blocked plan.', Command::FAILURE);
                }
                $php = SafeChoice::ask($io, 'PHP version (installed CLI and FPM)', $choices);
            }
            $site = new SiteParameters($domain, $driver, $php, $root);
        } catch (\InvalidArgumentException $exception) {
            return $this->failure($input, $output, 'invalid', 'invalid_input', $exception->getMessage(), Command::INVALID);
        } catch (\Throwable) {
            return $this->failure($input, $output, 'unavailable', 'input_unavailable', 'Input or runtime requirements are unavailable.', Command::FAILURE);
        }
        $attempted = false;
        try {
            $plan = $this->planner->plan($site);
            $status = $plan->isReady() ? 'ready' : 'blocked';
            $data = array_replace($this->baseData($input), $plan->toArray());
            if (!$input->getOption('dry-run')) {
                $data['execution'] = ['status' => 'blocked', 'reason' => 'plan_blocked', 'operation_id' => null];
                if ($plan->isReady()) {
                    try {
                        $attempted = true;
                        $execution = $this->executor->execute($site);
                    } catch (\Throwable) {
                        $execution = new ExecutionResult('execution_outcome_unknown', 'unavailable');
                    }
                    $data['execution'] = $execution->toArray();
                    $data['execution_supported'] = $execution->supported;
                    if ($execution->status !== 'blocked' || $execution->operationId !== null) {
                        $data['read_only'] = false;
                        $data['mode'] = 'execution';
                    }
                }
                $status = $data['execution']['status'];
            }
            $this->renderer->render(new InspectionResult($status, $data), $input, $output, 'create');
            return in_array($status, ['ready','completed'], true) ? Command::SUCCESS : Command::FAILURE;
        } catch (\Throwable) {
            return $this->failure($input, $output, 'unavailable', $attempted ? 'execution_outcome_unknown' : 'planning_failed', $attempted ? 'Unable to report the operation. Inspect the journal before retrying.' : 'Unable to obtain a provisioning plan. No changes were made.', Command::FAILURE);
        }
    }

    public function complete(CompletionInput $input, CompletionSuggestions $suggestions): void
    {
        if ($input->mustSuggestOptionValuesFor('driver')) {
            $suggestions->suggestValues($this->drivers->names());
        }
        if ($input->mustSuggestOptionValuesFor('document-root')) {
            $suggestions->suggestValue('public');
        }
        if ($input->mustSuggestOptionValuesFor('php') && $input->getOption('driver') !== 'static') {
            $suggestions->suggestValues($this->phpChoices());
        }
    }

    /** @return list<string> */
    private function phpChoices(): array
    {
        try {
            $result = $this->inventory->inspect('php');
            $choices = [];
            foreach ($result->data['versions'] ?? [] as $version) {
                $name = $version['version'] ?? null;
                if (in_array($name, ['8.4','8.5'], true) && ($version['fpm_installed'] ?? false) === true
                    && is_string($version['cli'] ?? null) && preg_match('/^'.preg_quote($name, '/').'\./', $version['cli'])) {
                    $choices[] = $name;
                }
            }
            $choices = array_values(array_unique($choices));
            sort($choices, SORT_STRING);
            return $choices;
        } catch (\Throwable) {
            return [];
        }
    }

    private function text(mixed $value): ?string
    {
        if ($value !== null && !is_string($value)) {
            throw new \InvalidArgumentException('Expected a string argument or option');
        }
        return $value;
    }

    private function canPrompt(InputInterface $input, OutputInterface $output): bool
    {
        if (!$input->isInteractive() || $input->getOption('json') || $output->isQuiet()) {
            return false;
        }
        // В тестах QuestionHelper получает отдельный input stream; в CLI нужен TTY.
        if ($input instanceof StreamableInputInterface && $input->getStream() !== null) {
            return true;
        }
        return defined('STDIN') && stream_isatty(STDIN);
    }

    /** @return array<string,mixed> */
    private function baseData(InputInterface $input): array
    {
        return ['schema_version' => 1, 'mode' => 'plan', 'read_only' => true, 'execution_supported' => false,
            'dry_run_requested' => (bool)$input->getOption('dry-run'), 'readiness' => null,
            'site' => null, 'infrastructure' => null, 'operations' => [], 'preconditions' => [],
            'conflicts' => [], 'unknown' => [], 'warnings' => [], 'errors' => [], 'preflight' => null,
            'preflight_categories' => ['mandatory' => [],'administrative' => [],'diagnostic' => []], 'execution' => null];
    }

    private function failure(InputInterface $input, OutputInterface $output, string $status, string $code, string $message, int $exitCode): int
    {
        $data = $this->baseData($input);
        $data['errors'] = [['code' => $code, 'message' => $message]];
        $this->renderer->render(new InspectionResult($status, $data), $input, $output, 'create');
        return $exitCode;
    }
}
