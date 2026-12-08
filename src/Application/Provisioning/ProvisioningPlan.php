<?php

declare(strict_types=1);

namespace SiteManager\Application\Provisioning;

final readonly class ProvisioningPlan
{
    /**
     * @param list<PlanOperation> $operations
     * @param list<PlanCheck> $preconditions
     * @param list<string> $warnings
     */
    public function __construct(public SiteInfrastructure $infrastructure, public array $operations, public array $preconditions, public array $warnings, public ?\SiteManager\Application\Privilege\PreflightResponse $preflight = null)
    {
    }
    /** @return array<string,mixed> */
    public function toArray(): array
    {
        $site = $this->infrastructure->site;
        $checks = array_map(static fn (PlanCheck $check): array => ['resource' => $check->resource,'state' => $check->state->value,'reason' => $check->reason], $this->preconditions);
        $operations = [];
        foreach ($this->operations as $index => $operation) {
            $operations[] = ['sequence' => $index + 1,'type' => $operation->type->value,'target' => $operation->target,'settings' => $operation->settings];
        }
        $paths = $this->infrastructure;
        return [
            'readiness' => $this->isReady() ? 'ready' : 'blocked',
            'site' => ['domain_ascii' => $site->domain,'domain_unicode' => $site->domainName->unicode,'driver' => $site->driver,'php_version' => $site->phpVersion,'document_root' => $site->documentRoot,'runtime_identity' => $site->identity],
            'infrastructure' => ['source' => $paths->source,'document_root' => $paths->publicRoot,'runtime' => $paths->runtime,'logs' => $paths->logs,'nginx' => $paths->nginx,'nginx_enabled' => $paths->enabled,'registry' => $paths->registry,'fpm_pool' => $paths->pool,'fpm_socket' => $paths->socket],
            'operations' => $operations,
            'preconditions' => $checks,
            'conflicts' => array_values(array_filter($checks, static fn (array $check): bool => $check['state'] === 'conflict')),
            'unknown' => array_values(array_filter($checks, static fn (array $check): bool => $check['state'] === 'unknown')),
            'warnings' => $this->warnings,
            'preflight' => $this->preflight === null ? null : json_decode(\SiteManager\Application\Privilege\PreflightCodec::encodeResponse($this->preflight), true, 16, JSON_THROW_ON_ERROR),
            'preflight_categories' => $this->categories(),
        ];
    }
    /** @return array<string,list<string>> */
    private function categories(): array
    {
        $categories = ['mandatory' => [],'administrative' => [],'diagnostic' => []];
        foreach ($this->preflight->checks ?? [] as $check) {
            $categories[$check->category()][] = $check->id;
        }
        return $categories;
    }
    /** @return list<PlanCheck> */ public function conflicts(): array
    {
        return array_values(array_filter($this->preconditions, static fn (PlanCheck $check): bool => $check->state === CheckState::Conflict));
    }
    public function isReady(): bool
    {
        foreach ($this->preconditions as $check) {
            if ($check->state !== CheckState::Clear) {
                return false;
            }
        } return true;
    }
}
