<?php

declare(strict_types=1);

namespace UpsGuard;

use UpsGuard\Drivers\DriverInterface;

/**
 * The stage planner / state machine. Pure logic: all I/O goes through injected collaborators,
 * so the transitions ONBATT -> stages -> ONLINE/LOWBATT are unit-tested with mocks.
 *
 * Phases: idle -> onbatt -> (shutdown) -> idle (after confirmed power return + restore).
 * Every action is recorded in the state BEFORE it is executed (pending) and confirmed after, so a
 * crash or reboot in the middle never loses track of what the plugin stopped (idempotency).
 */
class Engine
{
    /** @var array<string,mixed> */
    public array $state;

    /** @var array<string,array<string,mixed>> */
    private array $byId = [];

    /**
     * @param array<string,mixed> $cfg validated configuration
     * @param array<string,DriverInterface> $drivers keyed by service type
     */
    public function __construct(
        private array $cfg,
        private StateStore $store,
        private array $drivers,
        private Logger $log,
        private History $history,
        private Clock $clock
    ) {
        foreach ($cfg['services'] as $s) {
            $this->byId[$s['id']] = $s;
        }
        $this->state = $store->load();
    }

    private function g(string $k): mixed
    {
        return $this->cfg['general'][$k];
    }

    private function dry(): bool
    {
        return (bool)$this->g('dry_run');
    }

    private function save(): void
    {
        $this->store->save($this->state, $this->clock->now());
    }

    private function note(string $type, string $msg, string $level = 'info'): void
    {
        $this->log->log($level, $msg);
        $this->history->add($type, $msg, $level, $this->clock->now());
    }

    private function label(array $s): string
    {
        $kind = ['docker' => 'Docker', 'vm' => 'VM', 'shell' => 'Shell'][$s['type']] ?? $s['type'];
        return $kind . ' "' . ($s['label'] !== '' ? $s['label'] : $s['target']) . '"';
    }

    // ------------------------------------------------------------------ events

    /** Apply one queued event or command. @param array{name:string,args?:array,source?:string} $item */
    public function handle(array $item): void
    {
        $now = $this->clock->now();
        $name = $item['name'];
        $src = $item['source'] ?? 'nut';
        if (in_array($name, EventQueue::EVENTS, true)) {
            $this->state['last_event'] = ['name' => $name, 'at' => $now, 'source' => $src];
        }
        switch ($name) {
            case 'ONBATT':
                $this->onBattery($src);
                break;
            case 'ONLINE':
                $this->state['power'] = 'online';
                $this->state['online_since'] ??= $now;
                if ($this->state['phase'] !== 'idle') {
                    $this->note('online', 'Zasilanie wróciło (ONLINE). Oczekujące etapy anulowane; usługi zostaną przywrócone po '
                        . $this->g('restore_delay') . ' s stabilnego zasilania.');
                }
                break;
            case 'LOWBATT':
                if ($this->g('shutdown_on_lowbatt')) {
                    $this->requestShutdown('LOWBATT (niski poziom baterii)');
                } else {
                    $this->note('lowbatt', 'Otrzymano LOWBATT – etap wyłączenia jest wyłączony w ustawieniach.', 'warning');
                }
                break;
            case 'FSD':
            case 'SHUTDOWN':
            case 'ONBATT_SHUTDOWN':
                $this->requestShutdown($name . ' (NUT wyłącza serwer)');
                break;
            case 'COMMBAD':
            case 'NOCOMM':
                $this->state['comm'] = 'bad';
                $this->note('comm', "$name: utracono komunikację z UPS. Sam ten fakt nie zatrzymuje usług.", 'warning');
                break;
            case 'COMMOK':
                $this->state['comm'] = 'ok';
                $this->note('comm', 'COMMOK: komunikacja z UPS przywrócona.');
                break;
            case 'EARLY_STAGE':
            case 'REPLBATT':
                $this->note(strtolower($name), "Otrzymano zdarzenie NUT $name.", $name === 'REPLBATT' ? 'warning' : 'info');
                break;
            case 'RUN_STAGE':
                $i = (int)($item['args']['stage'] ?? 0);
                if ($i >= 1 && $i <= Config::MAX_STAGES) {
                    $this->note('manual', "Etap $i uruchomiony ręcznie.");
                    $this->runStage($i);
                    if ($this->state['phase'] !== 'idle' && !in_array($i, $this->state['stages_done'], true)) {
                        $this->state['stages_done'][] = $i;
                    }
                }
                break;
            case 'RUN_SHUTDOWN':
                $this->note('manual', 'Etap wyłączenia uruchomiony ręcznie (usługi NIE zostaną przywrócone automatycznie).');
                $this->runShutdown();
                break;
            case 'RESTORE':
                $this->note('manual', 'Przywracanie uruchomione ręcznie.');
                $this->restore();
                if ($this->state['power'] !== 'onbatt') {
                    $this->toIdle();
                }
                break;
        }
        $this->save();
    }

    private function onBattery(string $src): void
    {
        $now = $this->clock->now();
        $this->state['power'] = 'onbatt';
        $this->state['online_since'] = null;
        if ($this->state['phase'] === 'idle') {
            $this->state['phase'] = 'onbatt';
            $this->state['onbatt_since'] = $now;
            $this->state['stages_done'] = [];
            $this->state['shutdown_requested'] = false;
            $this->state['shutdown_done'] = false;
            $this->state['shutdown_reason'] = '';
            $this->note('onbatt', 'UPS pracuje na baterii (' . $src . '). Etapy będą sprawdzane po ' . $this->g('onbatt_delay') . ' s.'
                . ($this->dry() ? ' [tryb DRY-RUN]' : ''), 'warning');
        }
    }

    private function requestShutdown(string $reason): void
    {
        if ($this->state['shutdown_requested']) {
            return;
        }
        $this->state['shutdown_requested'] = true;
        $this->state['shutdown_reason'] = $reason;
        if ($this->state['phase'] === 'idle') {
            $this->state['phase'] = 'onbatt';
            $this->state['onbatt_since'] = $this->clock->now();
        }
        $this->note('shutdown', "Żądanie wyłączenia: $reason.", 'error');
    }

    private function toIdle(): void
    {
        $this->state['phase'] = 'idle';
        $this->state['onbatt_since'] = null;
        $this->state['online_since'] = null;
        $this->state['stages_done'] = [];
        $this->state['shutdown_requested'] = false;
        $this->state['shutdown_done'] = false;
        $this->state['shutdown_reason'] = '';
        $this->state['boot_after_shutdown'] = false;
    }

    // ------------------------------------------------------------------ main step

    /**
     * One evaluation step with a fresh UPS reading.
     * @param array<string,mixed> $ups result of UpsReader::read()
     * @return bool true while the runner has to keep polling
     */
    public function tick(array $ups): bool
    {
        $now = $this->clock->now();
        if (!$this->g('enabled')) {
            return false;
        }
        $power = UpsReader::power($ups);
        if ($power === 'onbatt') {
            if ($this->state['phase'] === 'idle') {
                $this->onBattery('odczyt statusu UPS');
            }
            $this->state['power'] = 'onbatt';
            $this->state['online_since'] = null;
            if (in_array('LB', $ups['flags'], true) && $this->g('shutdown_on_lowbatt')) {
                $this->requestShutdown('UPS zgłasza LB (niski poziom baterii)');
            }
            $below = (int)$this->g('shutdown_battery_below');
            if ($below > 0 && $ups['charge'] !== null && $ups['charge'] < $below) {
                $this->requestShutdown("bateria {$ups['charge']}% poniżej progu krytycznego $below%");
            }
        } elseif ($power === 'online') {
            $this->state['power'] = 'online';
            $this->state['online_since'] ??= $now;
        }

        if ($this->state['shutdown_requested'] && !$this->state['shutdown_done']) {
            $this->runShutdown();
            $this->state['shutdown_done'] = true;
            $this->state['phase'] = 'shutdown';
            $this->save();
        }

        $cont = match ($this->state['phase']) {
            'onbatt', 'shutdown' => $this->tickOutage($ups, $now),
            default => false,
        };
        $this->save();
        return $cont;
    }

    private function tickOutage(array $ups, int $now): bool
    {
        if ($this->state['power'] === 'online') {
            $since = (int)$this->state['online_since'];
            if ($now - $since < (int)$this->g('restore_delay')) {
                return true;
            }
            $deferred = $this->restore();
            if ($deferred > 0 && $now - $since < (int)$this->g('restore_delay') + (int)$this->g('restore_wait')) {
                return true; // Docker/libvirt not up yet (e.g. right after boot) - try again on the next tick
            }
            if ($deferred > 0) {
                $this->note('restore', "Nie przywrócono $deferred usług(i): Docker/VM nie uruchomiły się na czas.", 'warning');
            }
            $this->note('idle', 'Obsługa zaniku zakończona, powrót do normalnej pracy.');
            $this->toIdle();
            return false;
        }
        if ($this->state['phase'] !== 'onbatt' || $this->state['power'] !== 'onbatt' || $this->state['onbatt_since'] === null) {
            return true; // shutdown phase or unknown power: keep watching for the return of mains power
        }
        $elapsed = $now - (int)$this->state['onbatt_since'];
        if ($elapsed < (int)$this->g('onbatt_delay')) {
            return true;
        }
        $target = 0;
        foreach ($this->cfg['stages'] as $st) {
            if ($st['enabled'] && !in_array($st['id'], $this->state['stages_done'], true) && self::stageDue($st, $elapsed, $ups)) {
                $target = max($target, $st['id']);
            }
        }
        // stages always run in order: a later due stage first runs every earlier stage still pending
        foreach ($this->cfg['stages'] as $st) {
            if ($st['id'] > $target || !$st['enabled'] || in_array($st['id'], $this->state['stages_done'], true)) {
                continue;
            }
            $this->note('stage', "Etap {$st['id']} ({$st['name']}) uruchomiony: " . self::describe($st) . " (na baterii od {$elapsed} s).", 'warning');
            $this->runStage($st['id']);
            $this->state['stages_done'][] = $st['id'];
            $this->save();
        }
        return true;
    }

    /** A stage is due when ANY of its configured conditions is met; with none configured it runs right after the delay. */
    public static function stageDue(array $st, int $elapsed, array $ups): bool
    {
        $any = false;
        if ($st['after_seconds'] > 0) {
            $any = true;
            if ($elapsed >= $st['after_seconds']) {
                return true;
            }
        }
        if ($st['battery_below'] > 0) {
            $any = true;
            if (($ups['charge'] ?? null) !== null && $ups['charge'] < $st['battery_below']) {
                return true;
            }
        }
        if ($st['runtime_below'] > 0) {
            $any = true;
            if (($ups['runtime'] ?? null) !== null && $ups['runtime'] < $st['runtime_below']) {
                return true;
            }
        }
        return !$any;
    }

    public static function describe(array $st): string
    {
        $p = [];
        if ($st['after_seconds'] > 0) {
            $p[] = "po {$st['after_seconds']} s na baterii";
        }
        if ($st['battery_below'] > 0) {
            $p[] = "bateria < {$st['battery_below']}%";
        }
        if ($st['runtime_below'] > 0) {
            $p[] = "czas pracy < {$st['runtime_below']} s";
        }
        return $p === [] ? 'zaraz po opóźnieniu ONBATT' : implode(' lub ', $p);
    }

    // ------------------------------------------------------------------ actions

    /** @return list<array<string,mixed>> enabled services of a stage, in stop order (priority ascending) */
    public function stageServices(int $stage): array
    {
        $l = array_values(array_filter($this->cfg['services'], static fn($s) => $s['enabled'] && $s['stage'] === $stage && $s['action'] !== 'keep'));
        return self::sortStop($l);
    }

    /** @return list<array<string,mixed>> */
    public function shutdownServices(): array
    {
        return self::sortStop(array_values(array_filter($this->cfg['services'], static fn($s) => $s['enabled'] && $s['stop_on_shutdown'])));
    }

    /** @param list<array<string,mixed>> $l @return list<array<string,mixed>> */
    public static function sortStop(array $l): array
    {
        usort($l, static fn($a, $b) => [$a['priority'], $a['target']] <=> [$b['priority'], $b['target']]);
        return $l;
    }

    public function runStage(int $i): void
    {
        foreach ($this->stageServices($i) as $svc) {
            $this->apply($svc, $svc['action'], "stage $i");
        }
    }

    public function runShutdown(): void
    {
        $list = $this->shutdownServices();
        $this->note('shutdown', 'Zatrzymywanie ' . count($list) . ' usług(i) „zatrzymaj przy wyłączeniu” w kolejności priorytetów.', 'warning');
        foreach ($list as $svc) {
            $this->apply($svc, 'stop', 'shutdown');
        }
        $this->note('shutdown', 'Etap wyłączenia zakończony, stan zapisany. NUT może wyłączyć serwer.', 'warning');
    }

    /** Execute one action idempotently. Returns true if the service is now in the wanted state (or would be, dry-run). */
    public function apply(array $svc, string $action, string $ctx): bool
    {
        $id = $svc['id'];
        $what = $this->label($svc);
        if (Config::isProtected($this->cfg['protected'], $svc)) {
            $this->note('blocked', "$what jest chroniona – odmowa akcji $action ($ctx).", 'warning');
            return false;
        }
        $drv = $this->drivers[$svc['type']] ?? null;
        if ($drv === null || !$drv->available()) {
            $this->note('skip', "$what: " . ($svc['type'] === 'vm' ? 'usługa VM' : 'Docker') . " niedostępna, pominięto $action ($ctx).", 'warning');
            return false;
        }
        $rec = $this->state['services'][$id] ?? null;
        if (is_array($rec) && empty($rec['pending'])) {
            if ($rec['action'] === $action || $rec['action'] === 'stop' || $action !== 'stop') {
                $this->log->debug("$what already handled ({$rec['action']}), nothing to do ($ctx).");
                return true;
            }
            // paused/signalled earlier, now it has to be stopped for the shutdown: fall through
        }
        $status = $drv->status($svc);
        if ($status === 'missing') {
            $this->note('skip', "$what nie istnieje, pominięto ($ctx).", 'warning');
            return false;
        }
        $already = match ($action) {
            'stop' => $status === 'stopped',
            'pause' => $status === 'paused' || $status === 'stopped',
            'signal' => $status !== 'running' && $status !== 'unknown',
            default => true,
        };
        if ($already && !is_array($rec)) {
            // not ours: the user stopped it before the outage, so it must not be "restored" later
            $this->log->info("$what is already $status, not managed by upsguard ($ctx).");
            return true;
        }
        if ($already) {
            unset($this->state['services'][$id]['pending']);
            return true;
        }
        $verb = ['stop' => 'zatrzymaj', 'pause' => 'wstrzymaj', 'signal' => 'wyślij ' . $svc['signal'] . ' do'][$action] ?? $action;
        $record = ['action' => $action, 'at' => $this->clock->now(), 'ctx' => $ctx, 'prev' => $status, 'dry' => $this->dry()];
        if ($this->dry()) {
            $this->state['services'][$id] = $record;
            $this->note('dry', "[DRY-RUN] Wykonałbym: $verb $what ($ctx, priorytet {$svc['priority']}).");
            return true;
        }
        $this->state['services'][$id] = $record + ['pending' => true];
        $this->save();
        $res = match ($action) {
            'stop' => $drv->stop($svc),
            'pause' => $drv->pause($svc),
            'signal' => $drv->signal($svc),
            default => ['ok' => false, 'msg' => 'unknown action'],
        };
        $drv->refresh();
        if ($res['ok']) {
            unset($this->state['services'][$id]['pending']);
            $this->note('action', ucfirst($verb) . " $what: OK ($ctx)." . ($res['msg'] !== '' ? ' ' . $res['msg'] : ''));
            $this->save();
            return true;
        }
        $now = $drv->status($svc);
        if (($action === 'stop' && $now === 'stopped') || ($action === 'pause' && $now === 'paused')) {
            unset($this->state['services'][$id]['pending']);
        } else {
            unset($this->state['services'][$id]);
        }
        $this->note('error', "Błąd ($verb $what, $ctx): " . $res['msg'], 'error');
        $this->save();
        return false;
    }

    /**
     * Restore every service the plugin stopped/paused, in reverse stop order.
     * @return int number of services deferred because their backend is not available yet
     */
    public function restore(): int
    {
        $recs = $this->state['services'];
        if ($recs === []) {
            return 0;
        }
        $order = array_keys($recs);
        usort($order, function ($a, $b) {
            $pa = $this->byId[$a]['priority'] ?? 0;
            $pb = $this->byId[$b]['priority'] ?? 0;
            return [$pb, $b] <=> [$pa, $a];
        });
        $deferred = 0;
        $first = true;
        foreach ($order as $id) {
            $rec = $recs[$id];
            $svc = $this->byId[$id] ?? null;
            if ($svc === null) {
                $this->log->info("Service $id was removed from the configuration, not restored.");
                unset($this->state['services'][$id]);
                continue;
            }
            $what = $this->label($svc);
            if ($rec['action'] === 'signal') {
                unset($this->state['services'][$id]);
                continue;
            }
            if (!$svc['restore']) {
                $this->note('restore', "$what pozostaje zatrzymana (przywracanie wyłączone).");
                unset($this->state['services'][$id]);
                continue;
            }
            if (!empty($rec['dry'])) {
                $this->note('dry', "[DRY-RUN] Wykonałbym: " . ($rec['action'] === 'pause' ? 'wznów' : 'uruchom') . " $what.");
                unset($this->state['services'][$id]);
                continue;
            }
            if ($this->dry()) {
                $this->note('dry', "[DRY-RUN] Wykonałbym: przywróć $what (była naprawdę zatrzymana, więc pozostaje w rejestrze).");
                continue;
            }
            $drv = $this->drivers[$svc['type']] ?? null;
            if ($drv === null || !$drv->available()) {
                $deferred++;
                continue;
            }
            $status = $drv->status($svc);
            if ($status === 'running') {
                $this->log->info("$what is already running.");
                unset($this->state['services'][$id]);
                continue;
            }
            if ($status === 'missing') {
                $this->note('restore', "$what już nie istnieje, nie przywrócono.", 'warning');
                unset($this->state['services'][$id]);
                continue;
            }
            if (!$first) {
                $this->clock->sleep((int)$this->g('restore_gap'));
            }
            $first = false;
            $res = ($rec['action'] === 'pause' && $status === 'paused') ? $drv->resume($svc) : $drv->start($svc);
            $drv->refresh();
            unset($this->state['services'][$id]);
            if ($res['ok']) {
                $this->note('restore', "Przywrócono $what.");
            } else {
                $this->note('error', "Błąd przywracania $what: " . $res['msg'], 'error');
            }
            $this->save();
        }
        return $deferred;
    }

    // ------------------------------------------------------------------ boot / sync shutdown / simulation

    /** Called once when the plugin starts (boot or update). */
    public function boot(): bool
    {
        if ($this->state['phase'] === 'idle') {
            return false;
        }
        $this->state['boot_after_shutdown'] = true;
        $this->state['power'] = 'unknown';
        $this->state['online_since'] = null;
        $this->state['stages_done'] = [];
        $this->state['shutdown_requested'] = false;
        $this->state['shutdown_done'] = false;
        $this->state['onbatt_since'] = $this->clock->now();
        $this->state['phase'] = 'onbatt';
        if (!$this->g('restore_after_reboot')) {
            $this->state['services'] = [];
            $this->note('boot', 'Wtyczka uruchomiona w trakcie/po zdarzeniu UPS. Przywracanie po restarcie wyłączone – rejestr wyczyszczony.');
        } else {
            $this->note('boot', 'Wtyczka uruchomiona w trakcie/po zdarzeniu UPS: usługi zostaną przywrócone po potwierdzeniu zasilania sieciowego.');
        }
        $this->save();
        return true;
    }

    /**
     * Read-only plan of what would happen (WebGUI "dry-run test"). Queries service status, changes nothing.
     * @return array<string,mixed>
     */
    public function simulate(): array
    {
        $statusOf = function (array $svc): string {
            $d = $this->drivers[$svc['type']] ?? null;
            return ($d === null || !$d->available()) ? 'unavailable' : $d->status($svc);
        };
        $row = function (array $svc, string $action) use ($statusOf): array {
            $st = $statusOf($svc);
            $note = '';
            if (Config::isProtected($this->cfg['protected'], $svc)) {
                $note = 'protected - refused';
            } elseif ($st === 'unavailable') {
                $note = 'backend not available - skipped';
            } elseif ($st === 'missing') {
                $note = 'not found - skipped';
            } elseif ($action === 'stop' && $st === 'stopped') {
                $note = 'already stopped - not managed';
            }
            return ['id' => $svc['id'], 'name' => $this->label($svc), 'type' => $svc['type'], 'action' => $action,
                'signal' => $svc['signal'], 'priority' => $svc['priority'], 'status' => $st, 'note' => $note,
                'restore' => $svc['restore']];
        };
        $plan = ['delay' => $this->g('onbatt_delay'), 'stages' => [], 'shutdown' => [], 'restore' => [], 'dry_run' => $this->dry()];
        foreach ($this->cfg['stages'] as $st) {
            $plan['stages'][] = ['id' => $st['id'], 'name' => $st['name'], 'enabled' => $st['enabled'], 'trigger' => self::describe($st),
                'actions' => array_map(fn($s) => $row($s, $s['action']), $this->stageServices($st['id']))];
        }
        $plan['shutdown'] = array_map(fn($s) => $row($s, 'stop'), $this->shutdownServices());
        $restore = array_values(array_filter($this->cfg['services'], static fn($s) => $s['enabled'] && $s['restore']
            && ($s['action'] === 'stop' || $s['action'] === 'pause' || $s['stop_on_shutdown'])));
        $plan['restore'] = array_map(fn($s) => $row($s, 'start'), array_reverse(self::sortStop($restore)));
        $n = array_sum(array_map(static fn($s) => count($s['actions']), $plan['stages'])) + count($plan['shutdown']);
        $this->note('simulate', "[SYMULACJA] Obliczono plan: $n akcji w etapach i przy wyłączeniu, nic nie zostało wykonane.");
        return $plan;
    }
}
