<?php

declare(strict_types=1);

namespace SiteManager\Application;

final readonly class InspectionResult
{
    /** @param array<string, mixed> $data */
    public function __construct(public string $status, public array $data = [])
    {
    }
    /** @return array{status:string,data:array<string,mixed>} */
    public function toArray(): array
    {
        return ['status' => $this->status,'data' => $this->data];
    }
}
