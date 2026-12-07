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
        $io->title('Site Manager');
        $io->text('Status: '.$result->status);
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
                    $io->text($name.': '.self::usage($total, max(0, $total - $free)));
                }
            }
            $disk = $result->data['disk'] ?? null;
            if (is_array($disk) && is_int($disk['total_bytes'] ?? null) && is_int($disk['used_bytes'] ?? null)) {
                $io->text('Disk: '.self::usage($disk['total_bytes'], $disk['used_bytes']));
            }
        }
        $data = $result->data;
        if ($topic === 'services') {
            $rows = [];
            foreach ($data['checks'] ?? [] as $unit => $state) {
                $rows[] = [$unit,$state,$data['startup'][$unit] ?? 'unavailable'];
            }
            $this->table($output, ['Service','Status','Startup'], $rows);
            return;
        }
        if ($topic === 'doctor') {
            $this->table($output, ['Check','Result','Detail'], array_map(static fn (array $row): array => [$row['check'],$row['status'],$row['detail']], $data['diagnostics'] ?? []));
            return;
        }
        if ($topic === 'php') {
            $rows = [];
            foreach ($data['versions'] ?? [] as $version) {
                $rows[] = [$version['version'],$version['cli'] ?? null,($version['fpm_installed'] ?? false) ? 'present' : 'unavailable',$version['default_cli'] ?? null,$version['fpm']];
            }
            $this->table($output, ['Version','CLI','FPM','Default CLI','FPM status'], $rows);
            return;
        }
        if ($topic === 'site-list') {
            $rows = [];
            foreach ($data['sites'] ?? [] as $site) {
                $rows[] = [$site['domain'],$site['driver'],$site['php_version'],$site['enabled']];
            }
            $this->table($output, ['Domain','Driver','PHP','Enabled'], $rows);
            return;
        }
        if ($topic === 'discover') {
            foreach (['site' => 'Sites','system' => 'System virtual hosts','template' => 'Templates'] as $category => $title) {
                $io->section($title);
                $rows = [];
                foreach ($data['hosts'] ?? [] as $host) {
                    if (($host['category'] ?? 'site') === $category) {
                        $rows[] = [implode(', ', $host['server_names']),implode(', ', $host['document_roots']),$host['enabled'] ?? 'unavailable'];
                    }
                }
                $this->table($output, ['Names','Document roots','Enabled declaration'], $rows);
            } return;
        }
        if (in_array($topic, ['site-info','inspect'], true)) {
            $discovery = $data['discovery'] ?? $data;
            $io->section('General');
            $this->table($output, ['Property','Value'], [['Domain',$data['domain'] ?? $input->getArgument('domain')],['Path',$data['path'] ?? null]]);
            $io->section('Nginx');
            $rows = [];
            $pools = [];
            $registration = [];
            foreach ($discovery['hosts'] ?? [] as $host) {
                $rows[] = [implode(', ', $host['server_names']),implode(', ', $host['document_roots']),$host['enabled'] ?? 'unavailable',$host['activation']];
                foreach ($host['pools'] as $pool) {
                    $pools[] = [$pool['name'],$pool['php_version'],$pool['user'],$pool['socket']];
                }
                foreach ($host['registration'] as $name => $state) {
                    $registration[] = [$name,$state];
                }
            }
            $this->table($output, ['Names','Root','Enabled declaration','Loaded state'], $rows);
            $io->section('PHP Runtime');
            $this->table($output, ['Pool','PHP','User','Socket'], $pools);
            $io->section('Background Services');
            $rows = [];
            foreach ($discovery['units'] ?? [] as $unit) {
                if ($unit['relevant'] ?? true) {
                    $rows[] = [$unit['name'],$unit['kind'] ?? 'timer',$unit['runtime']['status'] ?? null,$unit['runtime']['startup'] ?? null];
                }
            }
            $this->table($output, ['Unit','Role','Runtime','Startup'], $rows);
            $io->section('Registration');
            $this->table($output, ['Domain','Registration'], $registration);
            return;
        }
        if ($topic === 'status') {
            $this->table($output, ['Metric','Value'], [['CPU count',$data['logical_cpus'] ?? null],['Load average',$data['load_average'] ?? null]]);
            return;
        }
        if ($topic === 'info') {
            $rows = [];
            foreach (['hostname' => 'Hostname','os_release' => 'OS','kernel' => 'Kernel','architecture' => 'Architecture','uptime' => 'Uptime (seconds / idle)','cli_version' => 'PHP CLI','composer' => 'Composer','site_manager_version' => 'Site Manager'] as $key => $label) {
                $value = $data[$key] ?? null;
                if ($key === 'os_release' && is_string($value) && preg_match('/^PRETTY_NAME="?([^"\n]+)"?$/m', $value, $match)) {
                    $value = $match[1];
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
    /** @param list<string> $headers @param list<list<mixed>> $rows */
    private function table(OutputInterface $output, array $headers, array $rows): void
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
        $table = (new Table($output))->setHeaders($headers)->setRows($safe);
        $width = max(8, (int) floor(((new Terminal())->getWidth() - count($headers) * 3 - 1) / count($headers)));
        foreach (array_keys($headers) as $column) {
            $table->setColumnMaxWidth($column, $width);
        }
        $table->render();
    }
    /** @param array<mixed> $values @param list<array{string,string}> $rows */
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
