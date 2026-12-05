<?php

declare(strict_types=1);

namespace UpsGuard\Drivers;

use UpsGuard\Proc;

/** Docker containers through the docker CLI (argv arrays, no shell). Requires root (docker.sock). */
class DockerDriver implements DriverInterface
{
    /** @var array<string,string>|null name => status */
    private ?array $cache = null;

    public function __construct(
        private Proc $proc = new Proc(),
        private string $bin = '/usr/bin/docker',
        private string $socket = '/var/run/docker.sock'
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
        $r = $this->proc->run([$this->bin, 'ps', '-a', '--format', '{{.Names}}\t{{.State}}'], 20);
        if ($r['code'] !== 0) {
            return $this->cache;
        }
        foreach (explode("\n", trim($r['out'])) as $line) {
            $parts = explode("\t", $line);
            if (count($parts) === 2 && $parts[0] !== '') {
                $this->cache[$parts[0]] = self::map($parts[1]);
            }
        }
        return $this->cache;
    }

    public static function map(string $state): string
    {
        return match (strtolower(trim($state))) {
            'running', 'restarting' => 'running',
            'paused' => 'paused',
            'exited', 'created', 'dead', 'removing' => 'stopped',
            default => 'unknown',
        };
    }

    public function status(array $svc): string
    {
        if (!$this->available()) {
            return 'unknown';
        }
        return $this->all()[(string)$svc['target']] ?? 'missing';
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
    private function cmd(array $args, int $timeout): array
    {
        if (!$this->available()) {
            return ['ok' => false, 'msg' => 'Docker is not running'];
        }
        $r = $this->proc->run(array_merge([$this->bin], $args), $timeout);
        $this->refresh();
        $msg = trim($r['err'] !== '' ? $r['err'] : $r['out']);
        if ($r['timeout']) {
            $msg = 'timed out after ' . $timeout . ' s';
        }
        return ['ok' => $r['code'] === 0, 'msg' => mb_substr($msg, 0, 300)];
    }

    public function stop(array $svc): array
    {
        $t = (int)$svc['timeout'];
        if ($this->status($svc) === 'paused') {
            $this->cmd(['unpause', '--', $svc['target']], 30);
        }
        return $this->cmd(['stop', '-t', (string)$t, '--', $svc['target']], $t + 20);
    }

    public function start(array $svc): array
    {
        return $this->cmd(['start', '--', $svc['target']], 120);
    }

    public function pause(array $svc): array
    {
        return $this->cmd(['pause', '--', $svc['target']], 30);
    }

    public function resume(array $svc): array
    {
        return $this->cmd(['unpause', '--', $svc['target']], 30);
    }

    public function signal(array $svc): array
    {
        return $this->cmd(['kill', '--signal', (string)$svc['signal'], '--', $svc['target']], 30);
    }
}
