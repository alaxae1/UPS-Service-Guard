<?php

declare(strict_types=1);

namespace UpsGuard\Tests;

use UpsGuard\Clock;
use UpsGuard\Drivers\DriverInterface;

/** Deterministic clock: sleep() only advances time. */
final class FakeClock extends Clock
{
    public function __construct(public int $t = 1_000_000)
    {
    }

    public function now(): int
    {
        return $this->t;
    }

    public function sleep(int $seconds): void
    {
        $this->t += max(0, $seconds);
    }

    public function advance(int $s): void
    {
        $this->t += $s;
    }
}

/** In-memory service backend that records every call (mock for Docker / libvirt / shell). */
final class FakeDriver implements DriverInterface
{
    /** @var array<string,string> target => status */
    public array $states = [];
    /** @var list<string> */
    public array $calls = [];
    public bool $up = true;
    /** @var array<string,bool> "action:target" => fail */
    public array $fail = [];

    public function available(): bool
    {
        return $this->up;
    }

    public function status(array $svc): string
    {
        return $this->states[$svc['target']] ?? 'missing';
    }

    public function discover(): array
    {
        return [];
    }

    public function refresh(): void
    {
    }

    private function act(string $a, array $svc, string $to): array
    {
        $this->calls[] = "$a:{$svc['target']}";
        if (!empty($this->fail["$a:{$svc['target']}"])) {
            return ['ok' => false, 'msg' => 'simulated failure'];
        }
        $this->states[$svc['target']] = $to;
        return ['ok' => true, 'msg' => ''];
    }

    public function stop(array $svc): array
    {
        return $this->act('stop', $svc, 'stopped');
    }

    public function start(array $svc): array
    {
        return $this->act('start', $svc, 'running');
    }

    public function pause(array $svc): array
    {
        return $this->act('pause', $svc, 'paused');
    }

    public function resume(array $svc): array
    {
        return $this->act('resume', $svc, 'running');
    }

    public function signal(array $svc): array
    {
        return $this->act('signal', $svc, $this->states[$svc['target']] ?? 'running');
    }
}
