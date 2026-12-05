<?php

declare(strict_types=1);

namespace UpsGuard;

/** Reads the UPS through NUT's upsc (one call, all variables). Never throws. */
class UpsReader
{
    public const UPSC = '/usr/bin/upsc';

    public function __construct(private string $ups, private Proc $proc = new Proc(), private string $upsc = self::UPSC)
    {
    }

    /**
     * @return array{available:bool,ups:string,flags:list<string>,status:string,charge:?float,runtime:?int,
     *               load:?float,power:?float,model:string,raw:array<string,string>,error:string}
     */
    public function read(): array
    {
        $r = ['available' => false, 'ups' => $this->ups, 'flags' => [], 'status' => '', 'charge' => null,
            'runtime' => null, 'load' => null, 'power' => null, 'model' => '', 'raw' => [], 'error' => ''];
        if (!$this->proc->exists($this->upsc)) {
            $r['error'] = 'upsc not found - is the NUT (nut3) plugin installed?';
            return $r;
        }
        $res = $this->proc->run([$this->upsc, '--', $this->ups], 10);
        if ($res['code'] !== 0) {
            $r['error'] = trim($res['err']) !== '' ? trim(strtok($res['err'], "\n") ?: '') : 'upsc exited with ' . $res['code'];
            return $r;
        }
        return self::parse($res['out'], $this->ups);
    }

    /** @return array<string,mixed> */
    public static function parse(string $out, string $ups = ''): array
    {
        $raw = [];
        foreach (explode("\n", $out) as $line) {
            $p = strpos($line, ':');
            if ($p === false) {
                continue;
            }
            $k = trim(substr($line, 0, $p));
            if (preg_match('/^[a-z0-9_.]{1,64}$/i', $k)) {
                $raw[$k] = trim(substr($line, $p + 1));
            }
        }
        $num = static fn(string $k): ?float => isset($raw[$k]) && is_numeric($raw[$k]) ? (float)$raw[$k] : null;
        $status = $raw['ups.status'] ?? '';
        $flags = array_values(array_filter(preg_split('/\s+/', strtoupper($status)) ?: []));
        $rt = $num('battery.runtime');
        $model = trim(($raw['device.mfr'] ?? $raw['ups.mfr'] ?? '') . ' ' . ($raw['device.model'] ?? $raw['ups.model'] ?? ''));
        return [
            'available' => $status !== '',
            'ups' => $ups,
            'flags' => $flags,
            'status' => $status,
            'charge' => $num('battery.charge'),
            'runtime' => $rt === null ? null : (int)$rt,
            'load' => $num('ups.load'),
            'power' => $num('ups.realpower') ?? $num('ups.power'),
            'model' => $model,
            'raw' => array_intersect_key($raw, array_flip(['ups.status', 'battery.charge', 'battery.runtime', 'ups.load',
                'ups.realpower', 'ups.power', 'input.voltage', 'output.voltage', 'battery.voltage', 'ups.realpower.nominal',
                'ups.power.nominal', 'device.mfr', 'device.model', 'ups.firmware', 'battery.charge.low', 'battery.runtime.low'])),
            'error' => $status === '' ? 'no ups.status in upsc output' : '',
        ];
    }

    /** online / onbatt / unknown from the status flags (both or neither = unknown, as nut3 does). */
    public static function power(array $u): string
    {
        if (!$u['available']) {
            return 'unknown';
        }
        $ob = in_array('OB', $u['flags'], true);
        $ol = in_array('OL', $u['flags'], true);
        if ($ob && !$ol) {
            return 'onbatt';
        }
        if ($ol && !$ob) {
            return 'online';
        }
        return 'unknown';
    }
}
