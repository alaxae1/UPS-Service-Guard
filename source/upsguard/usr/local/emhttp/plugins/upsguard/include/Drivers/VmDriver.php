<?php

declare(strict_types=1);

namespace UpsGuard\Drivers;

use UpsGuard\Clock;
use UpsGuard\Proc;

/** libvirt/KVM virtual machines through virsh (argv arrays, no shell). Requires root. */
class VmDriver implements DriverInterface
{
    /** @var array<string,string>|null */
    private ?array $cache = null;

    public function __construct(
        private Proc $proc = new Proc(),
        private Clock $clock = new Clock(),
        private string $bin = '/usr/bin/virsh',
        private string $socket = '/var/run/libvirt/libvirt-sock'
    ) {
    }

    public function available(): bool
    {
        return $this->proc->exists($this->bin) && file_exists($this->socket);
    }

    public function refresh(): void
    {
        $this->cache = null;
    }

    public static function map(string $state): string
    {
        return match (strtolower(trim($state))) {
            'running', 'idle', 'in shutdown', 'blocked' => 'running',
            'paused', 'pmsuspended' => 'paused',
            'shut off', 'shutoff', 'crashed' => 'stopped',
            default => 'unknown',
        };
    }

    /** @return array<string,string> */
    private function all(): array
    {
        if ($this->cache !== null) {
            return $this->cache;
        }
        $this->cache = [];
        if (!$this->available()) {
            return $this->cache;
        }
        $r = $this->proc->run([$this->bin, '-q', 'list', '--all', '--name'], 20);
        if ($r['code'] !== 0) {
            return $this->cache;
        }
        foreach (explode("\n", $r['out']) as $name) {
            $name = trim($name);
            if ($name !== '') {
                $this->cache[$name] = $this->domstate($name);
            }
        }
        return $this->cache;
    }

    private function domstate(string $name): string
    {
        $r = $this->proc->run([$this->bin, '-q', 'domstate', '--domain', $name], 15);
        return $r['code'] === 0 ? self::map($r['out']) : 'unknown';
    }

    public function status(array $svc): string
    {
        if (!$this->available()) {
            return 'unknown';
        }
        if ($this->cache !== null) {
            return $this->cache[(string)$svc['target']] ?? 'missing';
        }
        $r = $this->proc->run([$this->bin, '-q', 'domstate', '--domain', (string)$svc['target']], 15);
        if ($r['code'] !== 0) {
            return str_contains(strtolower($r['err']), 'failed to get domain') ? 'missing' : 'unknown';
        }
        return self::map($r['out']);
    }

    public function discover(): array
    {
        $out = [];
        foreach ($this->all() as $name => $state) {
            $out[] = ['name' => $name, 'state' => $state];
        }
        usort($out, static fn($a, $b) => strcasecmp($a['name'], $b['name']));
        return $out;
    }

    /** @param list<string> $args @return array{ok:bool,msg:string} */
    private function cmd(array $args, int $timeout = 30): array
    {
        if (!$this->available()) {
            return ['ok' => false, 'msg' => 'libvirt (VM service) is not running'];
        }
        $r = $this->proc->run(array_merge([$this->bin], $args), $timeout);
        $this->refresh();
        return ['ok' => $r['code'] === 0, 'msg' => mb_substr(trim($r['err'] !== '' ? $r['err'] : $r['out']), 0, 300)];
    }

    /** Graceful ACPI shutdown, waits up to the timeout; optionally forces it off (virsh destroy). */
    public function stop(array $svc): array
    {
        $name = (string)$svc['target'];
        if ($this->status($svc) === 'paused') {
            $this->cmd(['resume', '--domain', $name]);
        }
        $r = $this->cmd(['shutdown', '--domain', $name]);
        if (!$r['ok']) {
            return $r;
        }
        $deadline = $this->clock->now() + (int)$svc['timeout'];
        while ($this->clock->now() < $deadline) {
            $this->clock->sleep(2);
            if ($this->status($svc) === 'stopped') {
                return ['ok' => true, 'msg' => 'shut down'];
            }
        }
        if (!empty($svc['force'])) {
            $f = $this->cmd(['destroy', '--domain', $name]);
            return ['ok' => $f['ok'], 'msg' => 'did not shut down in time, forced off (virsh destroy). ' . $f['msg']];
        }
        return ['ok' => false, 'msg' => 'did not shut down within ' . (int)$svc['timeout'] . ' s (force off disabled)'];
    }

    public function start(array $svc): array
    {
        return $this->cmd(['start', '--domain', (string)$svc['target']], 60);
    }

    public function pause(array $svc): array
    {
        return $this->cmd(['suspend', '--domain', (string)$svc['target']]);
    }

    public function resume(array $svc): array
    {
        return $this->cmd(['resume', '--domain', (string)$svc['target']]);
    }

    public function signal(array $svc): array
    {
        return ['ok' => false, 'msg' => 'signals are not supported for VMs'];
    }
}
