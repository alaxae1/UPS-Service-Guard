<?php

declare(strict_types=1);

namespace UpsGuard\Drivers;

use UpsGuard\Config;
use UpsGuard\Proc;

/**
 * User-defined start/stop/status commands. Commands are split into argv without a shell
 * (Config::splitCommand) and run directly. The program must be an absolute path to an executable
 * that is not group/world writable. Runs as root - only the WebGUI administrator can define them.
 */
class ShellDriver implements DriverInterface
{
    public function __construct(private Proc $proc = new Proc())
    {
    }

    public function available(): bool
    {
        return true;
    }

    public function refresh(): void
    {
    }

    public function discover(): array
    {
        return [];
    }

    /** @return array{ok:bool,msg:string,argv?:list<string>} */
    public function prepare(string $cmd): array
    {
        $e = Config::commandError($cmd);
        if ($e !== null) {
            return ['ok' => false, 'msg' => $e];
        }
        $argv = Config::splitCommand($cmd) ?? [];
        $bin = $argv[0];
        if (!$this->proc->exists($bin)) {
            return ['ok' => false, 'msg' => "$bin does not exist or is not executable"];
        }
        $perm = @fileperms($bin);
        if ($perm !== false && ($perm & 0022) && !self::onFlash($bin)) {
            return ['ok' => false, 'msg' => "$bin is group/world writable - refusing to run it"];
        }
        return ['ok' => true, 'msg' => '', 'argv' => $argv];
    }

    /** The FAT flash drive cannot store permissions; programs there are trusted like the config itself. */
    private static function onFlash(string $bin): bool
    {
        return str_starts_with($bin, '/boot/');
    }

    /** @return array{ok:bool,msg:string} */
    private function exec(string $cmd, int $timeout): array
    {
        $p = $this->prepare($cmd);
        if (!$p['ok']) {
            return ['ok' => false, 'msg' => $p['msg']];
        }
        $r = $this->proc->run($p['argv'], $timeout);
        $msg = trim($r['err'] !== '' ? $r['err'] : $r['out']);
        if ($r['timeout']) {
            $msg = "timed out after $timeout s";
        }
        return ['ok' => $r['code'] === 0, 'msg' => mb_substr($msg, 0, 300)];
    }

    public function status(array $svc): string
    {
        $cmd = (string)($svc['cmd_status'] ?? '');
        if ($cmd === '') {
            return 'unknown';
        }
        $p = $this->prepare($cmd);
        if (!$p['ok']) {
            return 'unknown';
        }
        $r = $this->proc->run($p['argv'], 15);
        return $r['timeout'] ? 'unknown' : ($r['code'] === 0 ? 'running' : 'stopped');
    }

    public function stop(array $svc): array
    {
        return $this->exec((string)$svc['cmd_stop'], (int)$svc['timeout']);
    }

    public function start(array $svc): array
    {
        if ((string)$svc['cmd_start'] === '') {
            return ['ok' => false, 'msg' => 'no start command defined'];
        }
        return $this->exec((string)$svc['cmd_start'], (int)$svc['timeout']);
    }

    public function pause(array $svc): array
    {
        return ['ok' => false, 'msg' => 'pause is not supported for shell services'];
    }

    public function resume(array $svc): array
    {
        return $this->start($svc);
    }

    public function signal(array $svc): array
    {
        return ['ok' => false, 'msg' => 'signals are not supported for shell services'];
    }
}
