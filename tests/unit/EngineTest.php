<?php

declare(strict_types=1);

namespace UpsGuard\Tests;

use PHPUnit\Framework\TestCase;
use UpsGuard\Config;
use UpsGuard\Engine;
use UpsGuard\History;
use UpsGuard\Logger;
use UpsGuard\StateStore;

final class EngineTest extends TestCase
{
    private FakeClock $clock;
    private FakeDriver $docker;
    private FakeDriver $vm;
    private StateStore $store;
    private History $history;
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = UPSGUARD_TEST_BASE . '/engine-' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0700, true);
        $this->clock = new FakeClock();
        $this->docker = new FakeDriver();
        $this->vm = new FakeDriver();
        $this->store = new StateStore($this->dir . '/state.json');
        $this->history = new History(200, $this->dir . '/history.jsonl');
        $this->docker->states = ['plex' => 'running', 'jellyfin' => 'running', 'pihole' => 'running', 'old' => 'stopped', 'nextcloud' => 'running'];
        $this->vm->states = ['Windows 11' => 'running'];
    }

    /** @return array<string,mixed> */
    private function cfg(array $general = [], ?array $services = null, array $protected = []): array
    {
        $c = Config::defaults();
        $c['general'] = array_merge($c['general'], ['dry_run' => false, 'restore_gap' => 0], $general);
        $c['services'] = $services ?? [
            ['id' => 'plex', 'type' => 'docker', 'target' => 'plex', 'action' => 'stop', 'stage' => 1, 'priority' => 20],
            ['id' => 'jelly', 'type' => 'docker', 'target' => 'jellyfin', 'action' => 'pause', 'stage' => 1, 'priority' => 10],
            ['id' => 'win', 'type' => 'vm', 'target' => 'Windows 11', 'action' => 'stop', 'stage' => 2, 'priority' => 5],
            ['id' => 'nc', 'type' => 'docker', 'target' => 'nextcloud', 'action' => 'keep', 'stage' => 1, 'priority' => 90, 'stop_on_shutdown' => true],
            ['id' => 'old', 'type' => 'docker', 'target' => 'old', 'action' => 'stop', 'stage' => 1, 'priority' => 30],
        ];
        $c['protected'] = $protected;
        [$clean, $err] = Config::validate($c);
        $this->assertSame([], $err, implode('; ', $err));
        return $clean;
    }

    private function engine(array $cfg): Engine
    {
        $log = new Logger('', 'debug', 0, 1, false);
        return new Engine(
            $cfg,
            $this->store,
            ['docker' => $this->docker, 'vm' => $this->vm, 'shell' => new FakeDriver()],
            $log,
            $this->history,
            $this->clock
        );
    }

    private static function ups(string $status, ?float $charge = 100, ?int $runtime = 1800): array
    {
        return ['available' => $status !== '', 'flags' => array_values(array_filter(explode(' ', $status))), 'status' => $status,
            'charge' => $charge, 'runtime' => $runtime];
    }

    public function testOnBatteryWaitsForDelayThenRunsStage1InPriorityOrder(): void
    {
        $e = $this->engine($this->cfg());
        $e->handle(['name' => 'ONBATT']);
        $this->assertSame('onbatt', $e->state['phase']);
        $this->clock->advance(30);
        $this->assertTrue($e->tick(self::ups('OB DISCHRG')));
        $this->assertSame([], $this->docker->calls, 'nothing before the 60 s delay');
        $this->clock->advance(31);
        $e->tick(self::ups('OB DISCHRG'));
        // priority 10 (pause jellyfin) before 20 (stop plex); "old" was already stopped -> untouched
        $this->assertSame(['pause:jellyfin', 'stop:plex'], $this->docker->calls);
        $this->assertSame([1], $e->state['stages_done']);
        $this->assertArrayNotHasKey('old', $e->state['services']);
        $this->assertSame([], $this->vm->calls, 'stage 2 not due yet');
    }

    public function testShortOutageIsIgnored(): void
    {
        $e = $this->engine($this->cfg());
        $e->handle(['name' => 'ONBATT']);
        $this->clock->advance(20);
        $e->handle(['name' => 'ONLINE']);
        $this->clock->advance(40);
        $e->tick(self::ups('OL CHRG'));
        $this->assertSame([], $this->docker->calls);
        $this->assertFalse($e->tick(self::ups('OL CHRG')));
        $this->assertSame('idle', $e->state['phase']);
    }

    public function testTimeStageAndBatteryStage(): void
    {
        $e = $this->engine($this->cfg());
        $e->handle(['name' => 'ONBATT']);
        $this->clock->advance(61);
        $e->tick(self::ups('OB'));
        $this->clock->advance(240); // 301 s on battery -> stage 2 (after 300 s)
        $e->tick(self::ups('OB', 80));
        $this->assertSame(['stop:Windows 11'], $this->vm->calls);
        $this->assertSame([1, 2], $e->state['stages_done']);
        $e->tick(self::ups('OB', 39)); // stage 3: battery < 40 %
        $this->assertSame([1, 2, 3], $e->state['stages_done']);
    }

    public function testLaterStageRunsEarlierPendingStagesFirst(): void
    {
        $e = $this->engine($this->cfg());
        $e->handle(['name' => 'ONBATT']);
        $this->clock->advance(61);
        // battery collapses immediately: stage 3 is due, stages 1 and 2 must run before it
        $e->tick(self::ups('OB', 30));
        $this->assertSame([1, 2, 3], $e->state['stages_done']);
        $this->assertSame(['stop:Windows 11'], $this->vm->calls);
    }

    public function testOnlineCancelsPendingStagesAndRestoresInReverseOrder(): void
    {
        $e = $this->engine($this->cfg());
        $e->handle(['name' => 'ONBATT']);
        $this->clock->advance(61);
        $e->tick(self::ups('OB'));
        $e->handle(['name' => 'ONLINE']);
        $this->clock->advance(10);
        $this->assertTrue($e->tick(self::ups('OL')), 'waits restore_delay');
        $this->clock->advance(25);
        $this->assertFalse($e->tick(self::ups('OL')));
        // restore order = reverse stop order: plex (20) first, then jellyfin (10, resumed)
        $this->assertSame(['pause:jellyfin', 'stop:plex', 'start:plex', 'resume:jellyfin'], $this->docker->calls);
        $this->assertSame([], $this->vm->calls, 'stage 2 never ran');
        $this->assertSame('idle', $e->state['phase']);
        $this->assertSame([], $e->state['services']);
    }

    public function testPowerFlickerDuringRestoreDelayKeepsOutage(): void
    {
        $e = $this->engine($this->cfg());
        $e->handle(['name' => 'ONBATT']);
        $this->clock->advance(61);
        $e->tick(self::ups('OB'));
        $e->handle(['name' => 'ONLINE']);
        $this->clock->advance(10);
        $e->tick(self::ups('OL'));
        $e->handle(['name' => 'ONBATT']);
        $this->clock->advance(30);
        $e->tick(self::ups('OB'));
        $this->assertSame('onbatt', $e->state['phase']);
        $this->assertNotContains('start:plex', $this->docker->calls);
    }

    public function testLowBattStopsShutdownServicesInPriorityOrderAndSavesState(): void
    {
        $e = $this->engine($this->cfg());
        $e->handle(['name' => 'ONBATT']);
        $this->clock->advance(61);
        $e->tick(self::ups('OB'));
        $this->docker->calls = [];
        $e->handle(['name' => 'LOWBATT']);
        $e->tick(self::ups('OB LB', 10));
        // win (5) VM, jellyfin (10, paused -> stopped), plex already stopped (skip), old (not ours), nextcloud (90)
        $this->assertSame(['stop:Windows 11'], $this->vm->calls);
        $this->assertSame(['stop:jellyfin', 'stop:nextcloud'], $this->docker->calls);
        $this->assertTrue($e->state['shutdown_done']);
        $this->assertSame('shutdown', $e->state['phase']);
        $saved = $this->store->load();
        $this->assertTrue($saved['shutdown_done']);
        $this->assertSame('stop', $saved['services']['jelly']['action']);
    }

    public function testActionsAreIdempotentAcrossRepeatedEventsAndRestart(): void
    {
        $cfg = $this->cfg();
        $e = $this->engine($cfg);
        $e->handle(['name' => 'ONBATT']);
        $this->clock->advance(61);
        $e->tick(self::ups('OB'));
        $e->handle(['name' => 'ONBATT']);
        $e->tick(self::ups('OB'));
        // "plugin restart": a brand-new engine resumes from the state on disk
        $e2 = $this->engine($cfg);
        $e2->tick(self::ups('OB'));
        $e2->handle(['name' => 'RUN_STAGE', 'args' => ['stage' => 1]]);
        $this->assertSame(['pause:jellyfin', 'stop:plex'], $this->docker->calls);
    }

    public function testCrashDuringActionIsRecovered(): void
    {
        $cfg = $this->cfg();
        $e = $this->engine($cfg);
        $e->handle(['name' => 'ONBATT']);
        // simulate: record written as pending, process died before the stop completed
        $e->state['services']['plex'] = ['action' => 'stop', 'at' => 1, 'ctx' => 'stage 1', 'prev' => 'running', 'dry' => false, 'pending' => true];
        $this->store->save($e->state, $this->clock->now());
        $e2 = $this->engine($cfg);
        $this->clock->advance(61);
        $e2->tick(self::ups('OB'));
        $this->assertContains('stop:plex', $this->docker->calls);
        $this->assertArrayNotHasKey('pending', $e2->state['services']['plex']);
    }

    public function testDryRunExecutesNothing(): void
    {
        $e = $this->engine($this->cfg(['dry_run' => true]));
        $e->handle(['name' => 'ONBATT']);
        $this->clock->advance(400);
        $e->tick(self::ups('OB', 20));
        $e->handle(['name' => 'LOWBATT']);
        $e->tick(self::ups('OB LB', 5));
        $e->handle(['name' => 'ONLINE']);
        $this->clock->advance(60);
        $e->tick(self::ups('OL'));
        $this->assertSame([], $this->docker->calls);
        $this->assertSame([], $this->vm->calls);
        $msgs = implode("\n", array_column($this->history->recent(100), 'msg'));
        $this->assertStringContainsString('[DRY-RUN] Wykonałbym: zatrzymaj Docker "plex"', $msgs);
        $this->assertStringContainsString('[DRY-RUN] Wykonałbym: uruchom Docker "plex"', $msgs);
        $this->assertSame('idle', $e->state['phase']);
    }

    public function testProtectedServiceIsNeverStopped(): void
    {
        $cfg = $this->cfg([], [
            ['id' => 'ha', 'type' => 'docker', 'target' => 'pihole', 'action' => 'keep', 'stop_on_shutdown' => false],
        ], [['type' => 'docker', 'target' => 'pihole']]);
        // even a hand-edited config that slips past validation is refused by the engine
        $cfg['services'][0]['action'] = 'stop';
        $cfg['services'][0]['stop_on_shutdown'] = true;
        $e = $this->engine($cfg);
        $e->handle(['name' => 'ONBATT']);
        $this->clock->advance(61);
        $e->tick(self::ups('OB'));
        $e->handle(['name' => 'FSD']);
        $e->tick(self::ups('OB LB'));
        $this->assertSame([], $this->docker->calls);
        $this->assertContains('blocked', array_column($this->history->recent(50), 'type'));
    }

    public function testProtectedServiceRejectedByValidation(): void
    {
        $c = Config::defaults();
        $c['protected'] = [['type' => 'docker', 'target' => 'homeassistant']];
        $c['services'] = [['type' => 'docker', 'target' => 'HomeAssistant', 'action' => 'stop']];
        [, $err] = Config::validate($c);
        $this->assertNotEmpty($err);
        $this->assertStringContainsString('protected', implode(' ', $err));
    }

    public function testMissingBackendIsSkippedWithoutError(): void
    {
        $this->docker->up = false;
        $this->vm->up = false;
        $e = $this->engine($this->cfg());
        $e->handle(['name' => 'ONBATT']);
        $this->clock->advance(400);
        $this->assertTrue($e->tick(self::ups('OB', 10)));
        $this->assertSame([], $this->docker->calls);
        $this->assertSame([], $e->state['services']);
    }

    public function testRestoreDefersUntilBackendIsUpAfterReboot(): void
    {
        $cfg = $this->cfg();
        $e = $this->engine($cfg);
        $e->handle(['name' => 'ONBATT']);
        $this->clock->advance(61);
        $e->tick(self::ups('OB'));
        $e->handle(['name' => 'FSD']);
        $e->tick(self::ups('OB LB'));
        // --- server powers off, boots again, Docker not started yet
        $this->docker->up = false;
        $this->docker->calls = [];
        $e2 = $this->engine($cfg);
        $this->assertTrue($e2->boot());
        $this->clock->advance(5);
        $e2->tick(self::ups('OL CHRG'));
        $this->clock->advance(40);
        $this->assertTrue($e2->tick(self::ups('OL CHRG')), 'deferred while Docker is down');
        $this->docker->up = true;
        $this->clock->advance(10);
        $this->assertFalse($e2->tick(self::ups('OL CHRG')));
        $this->assertContains('start:nextcloud', $this->docker->calls);
        $this->assertContains('start:plex', $this->docker->calls);
        $this->assertSame('idle', $e2->state['phase']);
    }

    public function testRestoreDisabledServiceStaysStopped(): void
    {
        $cfg = $this->cfg([], [['id' => 'plex', 'type' => 'docker', 'target' => 'plex', 'action' => 'stop', 'restore' => false]]);
        $e = $this->engine($cfg);
        $e->handle(['name' => 'ONBATT']);
        $this->clock->advance(61);
        $e->tick(self::ups('OB'));
        $e->handle(['name' => 'ONLINE']);
        $this->clock->advance(31);
        $e->tick(self::ups('OL'));
        $this->assertSame(['stop:plex'], $this->docker->calls);
    }

    public function testFailedStopIsNotRecordedAsOurs(): void
    {
        $this->docker->fail['stop:plex'] = true;
        $e = $this->engine($this->cfg());
        $e->handle(['name' => 'ONBATT']);
        $this->clock->advance(61);
        $e->tick(self::ups('OB'));
        $this->assertArrayNotHasKey('plex', $e->state['services']);
        $this->assertContains('error', array_column($this->history->recent(50), 'level'));
        $this->assertSame('running', $this->docker->states['plex']);
    }

    public function testWatchdogStylePollDetectsOutageWithoutEvent(): void
    {
        $e = $this->engine($this->cfg());
        $this->assertTrue($e->tick(self::ups('OB DISCHRG')));
        $this->assertSame('onbatt', $e->state['phase']);
    }

    public function testCriticalBatteryThresholdRequestsShutdown(): void
    {
        $e = $this->engine($this->cfg(['shutdown_battery_below' => 25]));
        $e->handle(['name' => 'ONBATT']);
        $this->clock->advance(10);
        $e->tick(self::ups('OB', 24));
        $this->assertTrue($e->state['shutdown_done']);
    }

    public function testCommBadDoesNotStopAnything(): void
    {
        $e = $this->engine($this->cfg());
        $e->handle(['name' => 'COMMBAD']);
        $this->assertFalse($e->tick(self::ups('')));
        $this->assertSame('bad', $e->state['comm']);
        $this->assertSame([], $this->docker->calls);
    }

    public function testDisabledPluginDoesNothing(): void
    {
        $e = $this->engine($this->cfg(['enabled' => false]));
        $this->assertFalse($e->tick(self::ups('OB LB', 5)));
        $this->assertSame([], $this->docker->calls);
    }

    public function testSimulationIsReadOnly(): void
    {
        $e = $this->engine($this->cfg([], null, []));
        $plan = $e->simulate();
        $this->assertSame([], $this->docker->calls);
        $this->assertCount(3, $plan['stages']);
        $this->assertSame(['jelly', 'plex', 'old'], array_column($plan['stages'][0]['actions'], 'id'));
        $this->assertSame('already stopped - not managed', $plan['stages'][0]['actions'][2]['note']);
        $this->assertSame('idle', $this->store->load()['phase']);
    }
}
