<?php

declare(strict_types=1);

namespace UpsGuard\Drivers;

/**
 * A service backend. Every mutating method returns ['ok' => bool, 'msg' => string] and must be
 * safe to call when the backend (Docker, libvirt) is not installed or not running.
 * Status values: running | paused | stopped | missing | unknown.
 */
interface DriverInterface
{
    public function available(): bool;

    /** @param array<string,mixed> $svc */
    public function status(array $svc): string;

    /** @return list<array{name:string,state:string}> */
    public function discover(): array;

    /** @param array<string,mixed> $svc @return array{ok:bool,msg:string} */
    public function stop(array $svc): array;

    /** @param array<string,mixed> $svc @return array{ok:bool,msg:string} */
    public function start(array $svc): array;

    /** @param array<string,mixed> $svc @return array{ok:bool,msg:string} */
    public function pause(array $svc): array;

    /** @param array<string,mixed> $svc @return array{ok:bool,msg:string} */
    public function resume(array $svc): array;

    /** @param array<string,mixed> $svc @return array{ok:bool,msg:string} */
    public function signal(array $svc): array;

    /** Forget cached status (after an action). */
    public function refresh(): void;
}
