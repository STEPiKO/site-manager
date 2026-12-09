<?php

declare(strict_types=1);

namespace SiteManager\Application\Provisioning;

final readonly class ExecutionResult
{
    public function __construct(public string $reason = 'privileged_execution_not_approved', public string $status = 'blocked', public ?string $operationId = null, public bool $supported = false, public ?string $message = null)
    {
        if (!preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $reason) || !in_array($status, ['blocked','completed','rolled_back','recovery_required','unavailable','timeout','invalid','busy'], true)
            || ($operationId !== null && !preg_match('/^[a-f0-9]{32}$/D', $operationId))
            || (in_array($status, ['completed','rolled_back','recovery_required'], true) && ($operationId === null || !$supported))) {
            throw new \InvalidArgumentException('Invalid execution reason');
        }
    }

    /** @return array{status: string, reason: string, operation_id: string|null, message?: string} */
    public function toArray(): array
    {
        return ['status' => $this->status, 'reason' => $this->reason, 'operation_id' => $this->operationId] + ($this->message === null ? [] : ['message' => $this->message]);
    }
}
