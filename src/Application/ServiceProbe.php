<?php

declare(strict_types=1);

namespace SiteManager\Application;

final readonly class ServiceProbe
{
    public function __construct(private ProcessRunner $processes)
    {
    }
    /** @return array{status:string,startup:string} */
    public function inspect(string $unit): array
    {
        if (!preg_match('/^[a-zA-Z0-9_.@-]+$/D', $unit)) {
            return ['status' => 'unavailable','startup' => 'unavailable'];
        }
        $state = $this->processes->run(['systemctl','show',$unit,'--property=LoadState,ActiveState,UnitFileState','--no-pager']);
        $startup = $this->processes->run(['systemctl','is-enabled',$unit]);
        if ($startup === null && $state !== null && preg_match('/^UnitFileState=(.+)$/m', $state, $match)) {
            $startup = $match[1];
        }
        if (!in_array($startup, ['enabled','enabled-runtime','disabled','static','masked','masked-runtime','indirect','generated','transient','alias','linked','linked-runtime'], true)) {
            $startup = 'unavailable';
        }
        $status = 'unavailable';
        if ($state !== null && str_contains($state, 'LoadState=not-found')) {
            $status = 'not installed';
        } elseif ($state !== null && str_contains($state, 'LoadState=loaded') && preg_match('/^ActiveState=(active|inactive|failed|activating|deactivating|reloading)$/m', $state, $match)) {
            $status = $match[1];
        }
        return ['status' => $status,'startup' => $startup];
    }
}
