<?php

declare(strict_types=1);

namespace SiteManager\Presentation;

use SiteManager\Application\InspectionResult;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Terminal;

final class ResultRenderer
{
    public function __construct(private ?int $width = null, private ?bool $unicode = null)
    {
    }
    private function width(): int
    {
        return $this->width ?? (new Terminal())->getWidth();
    }
    private function unicode(): bool
    {
        return $this->unicode ?? (bool) preg_match('/utf-?8/i', (string)(getenv('LC_ALL') ?: getenv('LC_CTYPE') ?: getenv('LANG')));
    }

    public function render(InspectionResult $result, InputInterface $input, OutputInterface $output, string $topic = ''): void
    {
        if ($output->isQuiet()) {
            return;
        }
        if ($input->getOption('json')) {
            $output->writeln(json_encode($result->toArray(), JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), OutputInterface::OUTPUT_RAW);
            return;
        }
        $io = new SymfonyStyle($input, $output);
        $titles = ['info' => 'Server information','status' => 'Server overview','services' => 'System services','doctor' => 'System diagnostics','php' => 'PHP runtimes','site-list' => 'Registered sites','discover' => 'Discovered sites','inspect' => 'Site inspection','site-info' => 'Site information','create' => 'Site provisioning plan'];
        $output->writeln('<info>'.($titles[$topic] ?? 'Inspection').'</info>');
        $output->writeln('');
        if ($result->status !== 'available' && $topic !== 'create') {
            $output->writeln($this->color($result->status));
        }
        if ($topic === 'create') {
            $this->provisioning($result, $output);
            return;
        }
        if (($result->data['sites'] ?? null) === []) {
            $io->text('No registered sites.');
            return;
        }
        if (isset($result->data['memory_bytes'])) {
            $memory = $result->data['memory_bytes'];
            foreach (['RAM' => ['MemTotal','MemAvailable'], 'Swap' => ['SwapTotal','SwapFree']] as $name => $keys) {
                $total = $memory[$keys[0]] ?? null;
                $free = $memory[$keys[1]] ?? null;
                if (is_int($total) && is_int($free)) {
                    $output->writeln('  '.$name.': '.$this->bar($total, max(0, $total - $free)));
                }
            }
            $disk = $result->data['disk'] ?? null;
            if (is_array($disk) && is_int($disk['total_bytes'] ?? null) && is_int($disk['used_bytes'] ?? null)) {
                $output->writeln('  Disk: '.$this->bar($disk['total_bytes'], $disk['used_bytes']));
            }
        }
        $data = $result->data;
        if ($topic === 'services') {
            $rows = [];
            foreach ($data['checks'] ?? [] as $unit => $state) {
                $rows[] = [$output->isVerbose() ? $unit : self::serviceName($unit),$state,$data['startup'][$unit] ?? 'unavailable'];
            }
            $this->table($output, ['Service','Status','Startup'], $rows);
            $this->summary($output, array_values($data['checks'] ?? []));
            return;
        }
        if ($topic === 'doctor') {
            $groups = [];
            $states = [];
            foreach ($data['diagnostics'] ?? [] as $row) {
                $name = $row['check'];
                $category = str_ends_with($name, '.service') ? 'Services' : (str_starts_with($name, '/usr/') ? 'Binaries' : (str_starts_with($name, '/') ? 'Directories' : (str_contains($name, 'RAM') || str_contains($name, 'disk') || $name === 'resources' ? 'Resources' : 'Configuration')));
                $groups[$category][] = [$name,$row['status'],$row['detail']];
                $states[] = $row['status'];
            }
            foreach ($groups as $title => $rows) {
                $this->section($output, $title);
                $this->table($output, ['Check','Result','Detail'], $rows);
            }
            $this->summary($output, $states);
            return;
        }
        if ($topic === 'php') {
            $rows = [];
            foreach ($data['versions'] ?? [] as $version) {
                $rows[] = [$version['version'],$version['cli'] ?? null,($version['fpm_installed'] ?? false) ? 'present' : 'unavailable',($version['default_cli'] ?? null) === true ? 'default' : ($version['default_cli'] ?? null),$version['fpm']];
            }
            $this->table($output, ['Version','CLI','FPM','Default CLI','FPM status'], $rows);
            return;
        }
        if ($topic === 'site-list') {
            $rows = [];
            foreach ($data['sites'] ?? [] as $site) {
                $rows[] = [self::displayDomain($site['domain']),$site['driver'],$site['php_version'],$site['enabled']];
            }
            $this->table($output, ['Domain','Driver','PHP','Enabled'], $rows);
            return;
        }
        if ($topic === 'discover') {
            foreach (['site' => 'Sites','system' => 'System virtual hosts','template' => 'Templates'] as $category => $title) {

                $rows = [];
                foreach ($data['hosts'] ?? [] as $host) {
                    if (($host['category'] ?? 'site') === $category) {
                        $rows[] = [implode(', ', array_map(self::displayDomain(...), $host['server_names'])),implode(', ', $host['document_roots']),$host['enabled'] ?? 'unavailable'];
                    }
                }
                if ($rows !== []) {
                    $this->section($output, $title);
                    $this->table($output, ['Names','Observed document roots','Enabled declaration'], $rows);
                }
            } return;
        }
        if (in_array($topic, ['site-info','inspect'], true)) {
            $discovery = $data['discovery'] ?? $data;
            $this->section($output, 'General');
            $this->table($output, ['Property','Value'], [['Domain',self::displayDomain((string)($data['domain'] ?? $input->getArgument('domain')))],['Registered path',$data['path'] ?? null]]);

            $rows = [];
            $pools = [];
            $registration = [];
            foreach ($discovery['hosts'] ?? [] as $host) {
                $rows[] = [implode(', ', array_map(self::displayDomain(...), $host['server_names'])),implode(', ', $host['document_roots']),$host['enabled'] ?? 'unavailable',$host['activation']];
                foreach ($host['pools'] as $pool) {
                    $pools[] = [$pool['name'],$pool['php_version'],$pool['user'],$pool['socket']];
                }
                foreach ($host['registration'] as $name => $state) {
                    $registration[] = [$name,$state];
                }
            }
            if ($rows !== []) {
                $this->section($output, 'Nginx');
                $this->table($output, ['Names','Observed root','Enabled declaration','Loaded state'], $rows);
            }

            if ($pools !== []) {
                $this->section($output, 'PHP Runtime');
                $this->table($output, ['Pool','PHP','User','Socket'], $pools);
            }

            $rows = [];
            foreach ($discovery['units'] ?? [] as $unit) {
                if ($unit['relevant'] ?? true) {
                    $rows[] = [$unit['name'],$unit['kind'] ?? 'timer',$unit['runtime']['status'] ?? null,$unit['runtime']['startup'] ?? null];
                }
            }
            if ($rows !== []) {
                $this->section($output, 'Background Services');
                $this->table($output, ['Unit','Role','Runtime','Startup'], $rows);
            }

            if ($registration !== []) {
                $this->section($output, 'Registration');
                $this->table($output, ['Domain','Registration'], $registration);
            }
            return;
        }
        if ($topic === 'status') {
            $this->table($output, ['Metric','Value'], [['CPU count',$data['logical_cpus'] ?? null],['Load average',isset($data['load_average']) ? implode(' / ', array_map(static fn (float $value): string => sprintf('%.2f', $value), $data['load_average'])) : null]]);
            return;
        }
        if ($topic === 'info') {
            $rows = [];
            foreach (['hostname' => 'Hostname','os_release' => 'OS','kernel' => 'Kernel','architecture' => 'Architecture','uptime' => 'Uptime','cli_version' => 'PHP CLI','composer' => 'Composer','site_manager_version' => 'Site Manager'] as $key => $label) {
                $value = $data[$key] ?? null;
                if ($key === 'os_release' && is_string($value) && preg_match('/^PRETTY_NAME="?([^"\n]+)"?$/m', $value, $match)) {
                    $value = $match[1];
                }
                if ($key === 'uptime') {
                    $value = self::uptime(is_string($value) ? $value : null);
                }
                if ($key === 'composer') {
                    $value = is_string($value) && preg_match('/Composer(?: version)? (\d+\.\d+\.\d+(?:[-+][^ ]+)?)/', $value, $match) ? $match[1] : 'unavailable';
                }
                $rows[] = [$label,$value];
            } $this->table($output, ['Property','Value'], $rows);
            return;
        }
        $rows = [];
        $this->flatten($result->data, '', $rows);
        $table = new Table($output);
        $table->setHeaders(['Property','Value'])->setRows($rows)->setColumnMaxWidth(0, 30)->setColumnMaxWidth(1, max(15, (new Terminal())->getWidth() - 38))->render();
    }
    private function provisioning(InspectionResult $result, OutputInterface $output): void
    {
        $data = $result->data;
        if (($data['mode'] ?? 'plan') === 'execution') {
            $output->writeln('Execution result: '.OutputFormatter::escape($data['execution']['status'] ?? 'unavailable'));
            $output->writeln('Operation: '.OutputFormatter::escape($data['execution']['operation_id'] ?? 'unknown; inspect sites.pending'));

        } else {
            $output->writeln('Read-only plan. No changes were made.');
        }
        if (is_string($data['execution']['message'] ?? null)) {
            $output->writeln(OutputFormatter::escape($data['execution']['message']));
        }
        if (($data['execution']['status'] ?? null) === 'blocked') {
            $output->writeln('Execution: BLOCKED (helper unavailable or preconditions failed).');
        }
        if ($data['errors'] !== []) {
            $this->section($output, 'Errors');
            $this->table($output, ['Code','Message'], array_map(static fn (array $error): array => [$error['code'],$error['message']], array_values($data['errors'])));
            $output->writeln('<fg=red>BLOCKED</> (no plan)');
            return;
        }
        $site = $data['site'];
        $this->section($output, 'Site');
        $this->table($output, ['Property','Value'], [
            ['Domain (Unicode)',$site['domain_unicode']],['Domain (ASCII)',$site['domain_ascii']],
            ['Driver',$site['driver']],['PHP',$site['php_version'] ?? 'not required'],
            ['Document root (relative)',$site['document_root']],['Runtime user/group',$site['runtime_identity']],
        ]);
        $this->section($output, 'Infrastructure paths');
        $paths = [];
        foreach ($data['infrastructure'] as $name => $path) {
            $paths[] = [$name,$this->planPath($path ?? 'not applicable', $output)];
        }
        $this->table($output, ['Property','Value'], $paths, true);
        $this->section($output, ($data['mode'] ?? 'plan') === 'execution' ? 'Provisioning operations' : 'Ordered operations (not executed)');
        $operations = [];
        foreach ($data['operations'] as $operation) {
            $operations[] = [$operation['sequence'],$operation['type'],$this->planPath($operation['target'], $output)];
        }
        $this->table($output, ['Step','Operation','Target'], $operations);
        if ($output->isVerbose()) {
            foreach ($data['operations'] as $operation) {
                $this->section($output, 'Step '.$operation['sequence'].' parameters');
                $settings = [];
                foreach ($operation['settings'] as $key => $value) {
                    $settings[] = [$key,is_array($value) ? implode(', ', $value) : ($value ?? (in_array($site['driver'], ['static','nuxt'], true) && in_array($key, ['php','php_version'], true) ? 'not applicable' : null))];
                }
                if ($settings !== []) {
                    $this->table($output, ['Property','Value'], $settings, true);
                }
            }
        }
        $counts = ['clear' => 0,'conflict' => 0,'unknown' => 0];
        $checks = [];
        foreach ($data['preconditions'] as $check) {
            ++$counts[$check['state']];
            if ($output->isVerbose() || $check['state'] !== 'clear') {
                $checks[] = $check;
            }
        }
        $this->section($output, $output->isVerbose() ? 'Preconditions' : 'Blocking observations');
        // Одинаковые причины объединены; каждый затронутый ресурс остаётся видимым.
        $groups = [];
        foreach ($checks as $check) {
            $key = $check['state']."\0".$check['reason'];
            $groups[$key]['state'] = $check['state'];
            $groups[$key]['reason'] = $check['reason'];
            $groups[$key]['resources'][] = $check['resource'];
        }
        foreach ($groups as $group) {
            $this->table($output, ['Property','Value'], [[$group['state'],$group['reason']]], true);
            foreach ($group['resources'] as $resource) {
                $this->table($output, ['Property','Value'], [['Resource',$this->planPath($resource, $output)]], true);
            }
        }
        $warnings = array_values(array_unique($data['warnings']));
        // Эта гарантия уже явно показана в начале вывода; JSON сохраняет исходный список.
        $warnings = array_values(array_filter($warnings, static fn (string $warning): bool => $warning !== 'Read-only proposal; privileged execution is disabled and no resource is created.'));
        if ($warnings !== []) {
            $this->section($output, 'Warnings');
            foreach ($warnings as $warning) {
                $output->writeln('  '.OutputFormatter::escape(wordwrap($warning, max(20, $this->width() - 2), "\n  ")));
            }
        }
        $this->section($output, ($data['mode'] ?? 'plan') === 'execution' ? 'Preflight readiness (before execution)' : 'Readiness');
        $output->writeln(sprintf('Clear: %d  Conflict: %d  Unknown: %d', $counts['clear'], $counts['conflict'], $counts['unknown']));
        $output->writeln('<options=bold>['.$this->color(strtoupper($data['readiness'])).']</>');
        if (($data['mode'] ?? 'plan') === 'execution') {
            $output->writeln('Final result: '.OutputFormatter::escape(strtoupper($data['execution']['status'] ?? 'unavailable')));
        }
        if (!$output->isVerbose()) {
            $output->writeln('Use -v for operation parameters and full paths; --json for the complete plan.');
        }

    }
    private function planPath(string $value, OutputInterface $output): string
    {
        $limit = max(20, $this->width() - 12);
        if ($output->isVerbose() || mb_strlen($value) <= $limit) {
            return $value;
        }
        $marker = $this->unicode() ? '…' : '...';
        $side = intdiv($limit - mb_strlen($marker), 2);
        return mb_substr($value, 0, $side).$marker.mb_substr($value, -$side);
    }
    /**
     * @param list<string> $headers
     * @param list<list<mixed>> $rows
     */
    private function table(OutputInterface $output, array $headers, array $rows, bool $adaptive = false): void
    {
        if ($rows === []) {
            $output->writeln('No available entries.');
            return;
        }
        $safe = [];
        foreach ($rows as $row) {
            $cells = [];
            foreach ($row as $value) {
                $text = $value === null ? 'unavailable' : (is_bool($value) ? ($value ? 'yes' : 'no') : (is_scalar($value) ? (string)$value : json_encode($value, JSON_THROW_ON_ERROR)));
                $cells[] = OutputFormatter::escape(preg_replace('/[\x00-\x1f\x7f]/', ' ', $text) ?? '');
            } $safe[] = $cells;
        }
        $widths = array_map('strlen', $headers);
        foreach ($safe as $row) {
            foreach ($row as $i => $cell) {
                $widths[$i] = max($widths[$i], mb_strlen($cell));
            }
        }
        if ($headers === ['Property','Value'] || $headers === ['Metric','Value']) {
            $padding = max(array_map(static fn (array $row): int => mb_strlen($row[0]), $safe));
            foreach ($safe as $row) {
                if ($adaptive && $padding + mb_strlen($row[1]) + 4 > $this->width()) {
                    $output->writeln(['  '.$row[0].':','    '.$this->color($row[1])]);
                } else {
                    $output->writeln('  '.str_pad($row[0], $padding).'  '.$this->color($row[1]));
                }
            } return;
        }
        if (array_sum($widths) + count($headers) * 3 > $this->width()) {
            foreach ($safe as $row) {
                foreach ($row as $i => $cell) {
                    $output->writeln('  '.$headers[$i].': '.$this->color($cell));
                } $output->writeln('');
            } return;
        }
        $safe = array_map(fn (array $row): array => array_map($this->color(...), $row), $safe);
        (new Table($output))->setStyle('compact')->setHeaders($headers)->setRows($safe)->render();
    }
    private static function displayDomain(string $domain): string
    {
        try {
            return (new \SiteManager\Application\DomainName($domain))->unicode;
        } catch (\InvalidArgumentException) {
            return $domain;
        }
    }
    private function color(string $value): string
    {
        $color = match($value) {
            'active','PASS','default','READY','clear' => 'green','WARN' => 'yellow','FAIL','failed','BLOCKED','conflict' => 'red','inactive','SKIP','unavailable','not installed','not-observed','unknown' => 'gray',default => null
        };
        return $color === null ? $value : '<fg='.$color.'>'.$value.'</>';
    }
    private function section(OutputInterface $output, string $title): void
    {
        $output->writeln(['','<info>'.$title.'</info>']);
    }
    /** @param list<string> $states */
    private function summary(OutputInterface $output, array $states): void
    {
        $parts = [];
        foreach (array_count_values($states) as $state => $count) {
            $parts[] = $this->color($state).': '.$count;
        }
        if ($parts !== []) {
            $output->writeln(['',implode('  ', $parts)]);
        }
    }
    private static function serviceName(string $unit): string
    {
        return ['nginx.service' => 'Nginx','mariadb.service' => 'MariaDB','redis-server.service' => 'Redis cache','redis-server@persistent.service' => 'Redis persistent','ssh.service' => 'SSH','nftables.service' => 'nftables','fail2ban.service' => 'Fail2ban','openntpd.service' => 'OpenNTPD'][$unit] ?? (preg_match('/^php([0-9.]+)-fpm.service$/', $unit, $m) ? 'PHP '.$m[1].' FPM' : $unit);
    }
    public static function uptime(?string $value): string
    {
        if ($value === null || !preg_match('/^(\d+)(?:\.\d+)?(?:\s|$)/', $value, $m)) {
            return 'unavailable';
        }
        $seconds = (int)$m[1];
        return sprintf('%dd %dh %dm %ds', intdiv($seconds, 86400), intdiv($seconds % 86400, 3600), intdiv($seconds % 3600, 60), $seconds % 60);
    }
    private function bar(int $total, int $used): string
    {
        if ($total <= 0) {
            return self::usage($total, $used);
        }
        $percent = 100 * min($total, max(0, $used)) / $total;
        $length = max(4, min(30, $this->width() - 48));
        $filled = (int)round($length * $percent / 100);
        $bar = str_repeat($this->unicode() ? '█' : '#', $filled).str_repeat($this->unicode() ? '░' : '-', $length - $filled);
        $color = $percent >= 90 ? 'red' : ($percent >= 75 ? 'yellow' : 'green');
        return '<fg='.$color.'>'.$bar.'</> '.self::bytes(min($total, max(0, $used))).' / '.self::bytes($total).sprintf(' %.1f%%', $percent);
    }
    /**
     * @param array<mixed> $values
     * @param list<array{string,string}> $rows
     */
    private function flatten(array $values, string $prefix, array &$rows): void
    {
        foreach ($values as $key => $value) {
            if ($key === 'unavailable_sources') {
                continue;
            }
            $label = $prefix.(string)$key;
            if (is_array($value)) {
                $this->flatten($value, $label.'.', $rows);
                continue;
            }
            $text = $value === null ? 'unavailable' : (is_bool($value) ? ($value ? 'yes' : 'no') : (string)$value);
            $text = preg_replace('/[\x00-\x08\x0b-\x1f\x7f]/', '', $text) ?? '';
            $rows[] = [OutputFormatter::escape($label),OutputFormatter::escape($text)];
        }
    }
    public static function usage(int $total, int $used): string
    {
        if ($total <= 0) {
            return '0 B (not configured)';
        }
        $used = min($total, max(0, $used));
        $percent = 100 * $used / $total;
        $filled = (int) round($percent / 10);
        return self::bytes($used).' / '.self::bytes($total).sprintf(' %.1f%% ', $percent).'['.str_repeat('#', $filled).str_repeat('-', 10 - $filled).']';
    }
    public static function bytes(int $bytes): string
    {
        $value = max(0, $bytes);
        $unit = 0;
        while ($value >= 1024 && $unit < 4) {
            $value /= 1024;
            ++$unit;
        }
        return sprintf('%.1f %s', $value, ['B','KiB','MiB','GiB','TiB'][$unit]);
    }
}
