<?php

declare(strict_types=1);

namespace UpsGuard;

/**
 * Configuration model: defaults, validation and schema migrations.
 *
 * Stored as JSON in CONFIG_DIR/config.json. Every value coming from the WebGUI or from the
 * file is validated here; invalid configurations are never saved and never executed.
 */
final class Config
{
    public const SCHEMA = 1;
    public const MAX_STAGES = 3;
    public const MAX_SERVICES = 200;
    public const TYPES = ['docker', 'vm', 'shell'];
    public const ACTIONS = ['keep', 'stop', 'pause', 'signal'];
    public const SIGNALS = ['SIGHUP', 'SIGINT', 'SIGQUIT', 'SIGTERM', 'SIGUSR1', 'SIGUSR2', 'SIGKILL', 'SIGWINCH'];

    /** Docker container names: same rule as the Docker daemon. */
    public const RE_DOCKER = '/^[A-Za-z0-9][A-Za-z0-9_.-]{0,127}$/';
    /** libvirt domain names as Unraid creates them (letters, digits, space and a few marks). */
    public const RE_VM = '/^[\p{L}\p{N}][\p{L}\p{N} ._()+-]{0,63}$/u';
    /** UPS name as accepted by nut3: name@host[:port]. */
    public const RE_UPS = '/^[A-Za-z0-9_.-]{1,64}(@[A-Za-z0-9_.:\[\]-]{1,255})?$/';

    /** @return array<string,mixed> */
    public static function defaults(): array
    {
        return [
            'schema_version' => self::SCHEMA,
            'general' => [
                'enabled' => true,
                'dry_run' => true,            // safe default for a fresh install: log only until the user disables it
                'ups_name' => '',             // empty: NAME@IPADDR from nut3.cfg
                'onbatt_delay' => 60,
                'poll_interval' => 5,
                'restore_delay' => 30,
                'restore_gap' => 2,
                'restore_after_reboot' => true,
                'restore_wait' => 600,
                'shutdown_on_lowbatt' => true,
                'shutdown_battery_below' => 0,
                'hook_integration' => true,
                'watchdog' => true,
                'stopping_timeout' => 120,
                'log_level' => 'info',
                'log_max_kb' => 512,
                'log_keep' => 3,
                'history_max' => 200,
            ],
            'stages' => [
                ['id' => 1, 'enabled' => true, 'name' => 'Etap 1', 'after_seconds' => 0, 'battery_below' => 0, 'runtime_below' => 0],
                ['id' => 2, 'enabled' => true, 'name' => 'Etap 2', 'after_seconds' => 300, 'battery_below' => 0, 'runtime_below' => 0],
                ['id' => 3, 'enabled' => true, 'name' => 'Etap 3', 'after_seconds' => 0, 'battery_below' => 40, 'runtime_below' => 0],
            ],
            'services' => [],
            'protected' => [],
        ];
    }

    /** @return array<string,mixed> one service with every field set */
    public static function serviceDefaults(): array
    {
        return [
            'id' => '', 'enabled' => true, 'type' => 'docker', 'target' => '', 'label' => '',
            'action' => 'stop', 'signal' => 'SIGTERM', 'priority' => 50, 'stage' => 1,
            'restore' => true, 'stop_on_shutdown' => true, 'timeout' => 60, 'force' => false,
            'cmd_start' => '', 'cmd_stop' => '', 'cmd_status' => '',
        ];
    }

    public static function file(): string
    {
        return CONFIG_DIR . '/config.json';
    }

    /**
     * Load, migrate and validate. A missing file yields the defaults; an invalid file keeps the
     * plugin safe: it is returned with 'general.enabled' = false and the errors in '_errors'.
     *
     * @return array<string,mixed>
     */
    public static function load(?string $file = null): array
    {
        $file ??= self::file();
        $raw = Fs::readJson($file);
        if ($raw === null) {
            return self::defaults();
        }
        $migrated = self::migrate($raw, $file);
        [$cfg, $errors] = self::validate($migrated);
        if ($errors !== []) {
            $cfg['general']['enabled'] = false;
            $cfg['_errors'] = $errors;
        }
        return $cfg;
    }

    /**
     * @param array<string,mixed> $cfg
     * @return list<string> errors (empty on success)
     */
    public static function save(array $cfg, ?string $file = null): array
    {
        [$clean, $errors] = self::validate($cfg);
        if ($errors !== []) {
            return $errors;
        }
        $file ??= self::file();
        if (is_file($file)) {
            @copy($file, $file . '.bak');
        }
        Fs::writeJson($file, $clean);
        return [];
    }

    /**
     * Upgrade older configurations step by step. Before changing anything the original is kept as
     * config.v<N>.json so a rollback to an older plugin version can restore it.
     *
     * @param array<string,mixed> $raw
     * @return array<string,mixed>
     */
    public static function migrate(array $raw, ?string $file = null): array
    {
        $from = (int)($raw['schema_version'] ?? 0);
        if ($from >= self::SCHEMA) {
            return $raw;
        }
        if ($file !== null && is_file($file)) {
            @copy($file, dirname($file) . "/config.v$from.json");
        }
        $cfg = $raw;
        for ($v = $from; $v < self::SCHEMA; $v++) {
            $cfg = match ($v) {
                0 => self::migrate0to1($cfg),
                default => $cfg,
            };
        }
        $cfg['schema_version'] = self::SCHEMA;
        if ($file !== null) {
            [$clean, $errors] = self::validate($cfg);
            if ($errors === []) {
                Fs::writeJson($file, $clean);
            }
        }
        return $cfg;
    }

    /**
     * Schema 0 = pre-release format (flat keys). Kept as the template for future migrations.
     * @param array<string,mixed> $c
     * @return array<string,mixed>
     */
    private static function migrate0to1(array $c): array
    {
        $d = self::defaults();
        $general = $d['general'];
        foreach ($general as $k => $_) {
            if (array_key_exists($k, $c)) {
                $general[$k] = $c[$k];
            }
        }
        if (isset($c['general']) && is_array($c['general'])) {
            $general = array_merge($general, $c['general']);
        }
        return [
            'schema_version' => 1,
            'general' => $general,
            'stages' => $c['stages'] ?? $d['stages'],
            'services' => $c['services'] ?? [],
            'protected' => $c['protected'] ?? [],
        ];
    }

    /**
     * Validate and normalise. Unknown keys are dropped, missing keys take defaults.
     *
     * @param array<mixed> $in
     * @return array{0: array<string,mixed>, 1: list<string>}
     */
    public static function validate(array $in): array
    {
        $d = self::defaults();
        $err = [];
        $g = is_array($in['general'] ?? null) ? $in['general'] : [];
        $out = ['schema_version' => self::SCHEMA, 'general' => [], 'stages' => [], 'services' => [], 'protected' => []];

        $bools = ['enabled', 'dry_run', 'restore_after_reboot', 'shutdown_on_lowbatt', 'hook_integration', 'watchdog'];
        foreach ($bools as $k) {
            $out['general'][$k] = self::bool($g[$k] ?? $d['general'][$k]);
        }
        $ints = [
            'onbatt_delay' => [0, 3600], 'poll_interval' => [2, 60], 'restore_delay' => [0, 3600],
            'restore_gap' => [0, 60], 'restore_wait' => [0, 7200], 'shutdown_battery_below' => [0, 95],
            'stopping_timeout' => [10, 900], 'log_max_kb' => [64, 8192], 'log_keep' => [1, 10],
            'history_max' => [20, 2000],
        ];
        foreach ($ints as $k => [$min, $max]) {
            $out['general'][$k] = self::int($g[$k] ?? $d['general'][$k], $min, $max, "general.$k", $err);
        }
        $lvl = (string)($g['log_level'] ?? 'info');
        if (!in_array($lvl, ['debug', 'info', 'warning', 'error'], true)) {
            $err[] = 'general.log_level: invalid value';
            $lvl = 'info';
        }
        $out['general']['log_level'] = $lvl;
        $ups = trim((string)($g['ups_name'] ?? ''));
        if ($ups !== '' && !preg_match(self::RE_UPS, $ups)) {
            $err[] = 'general.ups_name: expected name@host, e.g. ups@127.0.0.1';
            $ups = '';
        }
        $out['general']['ups_name'] = $ups;

        // stages: exactly MAX_STAGES entries, ids 1..3
        $stagesIn = is_array($in['stages'] ?? null) ? array_values($in['stages']) : [];
        for ($i = 1; $i <= self::MAX_STAGES; $i++) {
            $s = $d['stages'][$i - 1];
            foreach ($stagesIn as $cand) {
                if (is_array($cand) && (int)($cand['id'] ?? 0) === $i) {
                    $s = array_merge($s, $cand);
                }
            }
            $name = trim((string)$s['name']);
            if ($name === '' || mb_strlen($name) > 40 || preg_match('/[<>\x00-\x1F]/', $name)) {
                $err[] = "stages.$i.name: 1-40 characters, no < > or control characters";
                $name = "Etap $i";
            }
            $out['stages'][] = [
                'id' => $i,
                'enabled' => self::bool($s['enabled']),
                'name' => $name,
                'after_seconds' => self::int($s['after_seconds'], 0, 86400, "stages.$i.after_seconds", $err),
                'battery_below' => self::int($s['battery_below'], 0, 100, "stages.$i.battery_below", $err),
                'runtime_below' => self::int($s['runtime_below'], 0, 86400, "stages.$i.runtime_below", $err),
            ];
        }

        // protected list
        $prot = [];
        foreach (is_array($in['protected'] ?? null) ? $in['protected'] : [] as $p) {
            if (!is_array($p)) {
                continue;
            }
            $type = (string)($p['type'] ?? '');
            $target = trim((string)($p['target'] ?? ''));
            if (!in_array($type, ['docker', 'vm'], true) || !self::validTarget($type, $target)) {
                $err[] = 'protected: invalid entry ' . self::safe($type . ':' . $target);
                continue;
            }
            $prot[$type . ':' . $target] = ['type' => $type, 'target' => $target];
        }
        $out['protected'] = array_values($prot);

        // services
        $ids = [];
        $svcs = is_array($in['services'] ?? null) ? array_values($in['services']) : [];
        if (count($svcs) > self::MAX_SERVICES) {
            $err[] = 'services: at most ' . self::MAX_SERVICES . ' entries';
            $svcs = array_slice($svcs, 0, self::MAX_SERVICES);
        }
        foreach ($svcs as $n => $raw) {
            if (!is_array($raw)) {
                $err[] = "services.$n: not an object";
                continue;
            }
            $s = array_merge(self::serviceDefaults(), array_intersect_key($raw, self::serviceDefaults()));
            $p = 'services.' . ($n + 1);
            $id = (string)$s['id'];
            if ($id === '') {
                $id = 'svc-' . bin2hex(random_bytes(4));
            }
            if (!preg_match('/^[a-z0-9-]{1,40}$/', $id) || isset($ids[$id])) {
                $err[] = "$p.id: invalid or duplicate";
                $id = 'svc-' . bin2hex(random_bytes(4));
            }
            $ids[$id] = true;
            $type = (string)$s['type'];
            if (!in_array($type, self::TYPES, true)) {
                $err[] = "$p.type: must be docker, vm or shell";
                $type = 'docker';
            }
            $action = (string)$s['action'];
            if (!in_array($action, self::ACTIONS, true)) {
                $err[] = "$p.action: invalid";
                $action = 'keep';
            }
            if ($action === 'signal' && $type !== 'docker') {
                $err[] = "$p.action: 'signal' is only available for Docker containers";
            }
            if ($action === 'pause' && $type === 'shell') {
                $err[] = "$p.action: 'pause' is not available for shell services";
            }
            $signal = (string)$s['signal'];
            if (!in_array($signal, self::SIGNALS, true)) {
                $err[] = "$p.signal: not allowed";
                $signal = 'SIGTERM';
            }
            $target = trim((string)$s['target']);
            $label = trim((string)$s['label']);
            if (mb_strlen($label) > 60 || preg_match('/[<>\x00-\x1F]/', $label)) {
                $err[] = "$p.label: max 60 characters, no < > or control characters";
                $label = '';
            }
            if ($type === 'shell') {
                if ($label === '') {
                    $err[] = "$p.label: a name is required for shell services";
                }
                if ($target === '') {
                    $target = $label;
                }
                foreach (['cmd_stop', 'cmd_start', 'cmd_status'] as $ck) {
                    $cmd = trim((string)$s[$ck]);
                    if ($cmd === '' && $ck !== 'cmd_stop') {
                        continue;
                    }
                    $argvErr = self::commandError($cmd);
                    if ($argvErr !== null) {
                        $err[] = "$p.$ck: $argvErr";
                    }
                }
                if (trim((string)$s['cmd_stop']) === '' && $action !== 'keep') {
                    $err[] = "$p.cmd_stop: required";
                }
                if (mb_strlen($target) > 60 || preg_match('/[<>\x00-\x1F]/', $target)) {
                    $err[] = "$p.target: invalid";
                }
            } elseif (!self::validTarget($type, $target)) {
                $err[] = "$p.target: invalid " . ($type === 'vm' ? 'VM' : 'container') . ' name ' . self::safe($target);
            }
            $svc = [
                'id' => $id,
                'enabled' => self::bool($s['enabled']),
                'type' => $type,
                'target' => $target,
                'label' => $label,
                'action' => $action,
                'signal' => $signal,
                'priority' => self::int($s['priority'], 1, 999, "$p.priority", $err),
                'stage' => self::int($s['stage'], 1, self::MAX_STAGES, "$p.stage", $err),
                'restore' => self::bool($s['restore']),
                'stop_on_shutdown' => self::bool($s['stop_on_shutdown']),
                'timeout' => self::int($s['timeout'], 5, 900, "$p.timeout", $err),
                'force' => self::bool($s['force']),
                'cmd_start' => $type === 'shell' ? trim((string)$s['cmd_start']) : '',
                'cmd_stop' => $type === 'shell' ? trim((string)$s['cmd_stop']) : '',
                'cmd_status' => $type === 'shell' ? trim((string)$s['cmd_status']) : '',
            ];
            if (self::isProtected($out['protected'], $svc) && ($svc['action'] !== 'keep' || $svc['stop_on_shutdown'])) {
                $err[] = "$p: " . self::safe($type . ':' . $target) . ' is on the protected list and may not be stopped, paused or signalled';
            }
            $out['services'][] = $svc;
        }
        return [$out, $err];
    }

    /** @param list<array{type:string,target:string}> $protected @param array<string,mixed> $svc */
    public static function isProtected(array $protected, array $svc): bool
    {
        foreach ($protected as $p) {
            if ($p['type'] === $svc['type'] && strcasecmp($p['target'], (string)$svc['target']) === 0) {
                return true;
            }
        }
        return false;
    }

    public static function validTarget(string $type, string $target): bool
    {
        return match ($type) {
            'docker' => (bool)preg_match(self::RE_DOCKER, $target),
            'vm' => (bool)preg_match(self::RE_VM, $target),
            default => false,
        };
    }

    /**
     * Split a command line into argv WITHOUT any shell semantics: whitespace separates words,
     * single or double quotes group them, nothing is expanded.
     *
     * @return list<string>|null null on unbalanced quotes
     */
    public static function splitCommand(string $cmd): ?array
    {
        $argv = [];
        $cur = '';
        $have = false;
        $quote = '';
        $len = strlen($cmd);
        for ($i = 0; $i < $len; $i++) {
            $c = $cmd[$i];
            if ($quote !== '') {
                if ($c === $quote) {
                    $quote = '';
                } else {
                    $cur .= $c;
                }
                continue;
            }
            if ($c === '"' || $c === "'") {
                $quote = $c;
                $have = true;
            } elseif ($c === ' ' || $c === "\t") {
                if ($have) {
                    $argv[] = $cur;
                    $cur = '';
                    $have = false;
                }
            } else {
                $cur .= $c;
                $have = true;
            }
        }
        if ($quote !== '') {
            return null;
        }
        if ($have) {
            $argv[] = $cur;
        }
        return $argv;
    }

    /** Validation message for a shell-type service command, or null if it is acceptable. */
    public static function commandError(string $cmd): ?string
    {
        if ($cmd === '' || strlen($cmd) > 1024) {
            return 'empty or longer than 1024 characters';
        }
        if (preg_match('/[\x00-\x1F\x7F]/', $cmd)) {
            return 'control characters are not allowed';
        }
        $argv = self::splitCommand($cmd);
        if ($argv === null || $argv === []) {
            return 'unbalanced quotes';
        }
        $bin = $argv[0];
        if (!preg_match('#^/[A-Za-z0-9._/+-]+$#', $bin) || str_contains($bin, '/../') || str_ends_with($bin, '/..')) {
            return 'the program must be an absolute path (e.g. /boot/config/plugins/upsguard/scripts/stop-x.sh); no shell syntax is interpreted';
        }
        return null;
    }

    public static function bool(mixed $v): bool
    {
        return $v === true || $v === 1 || $v === '1' || $v === 'true' || $v === 'on' || $v === 'yes';
    }

    /** @param list<string> $err */
    private static function int(mixed $v, int $min, int $max, string $key, array &$err): int
    {
        if (is_int($v) || (is_string($v) && preg_match('/^-?\d{1,9}$/', trim($v))) || (is_float($v) && floor($v) === $v)) {
            $i = (int)$v;
            if ($i >= $min && $i <= $max) {
                return $i;
            }
        }
        $err[] = "$key: expected a whole number $min-$max";
        return max($min, min($max, is_numeric($v) ? (int)$v : $min));
    }

    public static function safe(string $s): string
    {
        return htmlspecialchars(mb_substr($s, 0, 80), ENT_QUOTES);
    }

    /** UPS to query: configured value or NAME@IPADDR from nut3.cfg. */
    public static function upsName(array $general): string
    {
        if (($general['ups_name'] ?? '') !== '') {
            return $general['ups_name'];
        }
        $nut = NUT_CONFIG_DIR . '/nut3.cfg';
        $name = 'ups';
        $ip = '127.0.0.1';
        if (is_file($nut)) {
            $ini = @parse_ini_file($nut, false, INI_SCANNER_RAW) ?: [];
            if (isset($ini['NAME']) && preg_match('/^[A-Za-z0-9_.-]{1,64}$/', trim((string)$ini['NAME'], '"'))) {
                $name = trim((string)$ini['NAME'], '"');
            }
            if (isset($ini['IPADDR']) && preg_match('/^[A-Za-z0-9_.:\[\]-]{1,255}$/', trim((string)$ini['IPADDR'], '"'))) {
                $ip = trim((string)$ini['IPADDR'], '"');
            }
        }
        return "$name@$ip";
    }
}
