<?php

declare(strict_types=1);

namespace UpsGuard\Tests;

use PHPUnit\Framework\TestCase;
use UpsGuard\Drivers\DockerDriver;
use UpsGuard\Drivers\ShellDriver;
use UpsGuard\Drivers\VmDriver;
use UpsGuard\EventQueue;
use UpsGuard\Hooks;
use UpsGuard\Logger;
use UpsGuard\Proc;
use UpsGuard\UpsReader;

final class MiscTest extends TestCase
{
    public function testUpscParsing(): void
    {
        $u = UpsReader::parse("battery.charge: 87\nbattery.runtime: 1520\nups.load: 23\nups.status: OB DISCHRG\ndevice.mfr: APC\ndevice.model: Back-UPS\n", 'ups@127.0.0.1');
        $this->assertTrue($u['available']);
        $this->assertSame(87.0, $u['charge']);
        $this->assertSame(1520, $u['runtime']);
        $this->assertSame('onbatt', UpsReader::power($u));
        $this->assertSame('APC Back-UPS', $u['model']);
        $this->assertSame('online', UpsReader::power(UpsReader::parse("ups.status: OL CHRG\n")));
        $this->assertSame('unknown', UpsReader::power(UpsReader::parse("ups.status: OL OB\n")));
        $this->assertSame('unknown', UpsReader::power(UpsReader::parse("")));
    }

    public function testStateMapping(): void
    {
        $this->assertSame('running', DockerDriver::map('running'));
        $this->assertSame('paused', DockerDriver::map('paused'));
        $this->assertSame('stopped', DockerDriver::map('exited'));
        $this->assertSame('stopped', VmDriver::map("shut off\n"));
        $this->assertSame('paused', VmDriver::map('paused'));
    }

    public function testDriversToleratMissingBinaries(): void
    {
        $d = new DockerDriver(new Proc(), '/nonexistent/docker', '/nonexistent.sock');
        $this->assertFalse($d->available());
        $this->assertSame([], $d->discover());
        $this->assertFalse($d->stop(['target' => 'x', 'timeout' => 5])['ok']);
        $v = new VmDriver(new Proc(), new FakeClock(), '/nonexistent/virsh', '/nonexistent.sock');
        $this->assertFalse($v->available());
        $this->assertSame('unknown', $v->status(['target' => 'x']));
    }

    public function testProcRunsWithoutShell(): void
    {
        $r = (new Proc())->run(['/bin/echo', '$(id); `id` | x'], 5);
        $this->assertSame(0, $r['code']);
        $this->assertSame('$(id); `id` | x', trim($r['out']));
        $t = (new Proc())->run(['/bin/sleep', '5'], 1);
        $this->assertTrue($t['timeout']);
    }

    public function testShellDriverRunsCommands(): void
    {
        $s = new ShellDriver();
        $svc = ['cmd_stop' => '/bin/true', 'cmd_start' => '/bin/false', 'cmd_status' => '/bin/true', 'timeout' => 5];
        $this->assertTrue($s->stop($svc)['ok']);
        $this->assertFalse($s->start($svc)['ok']);
        $this->assertSame('running', $s->status($svc));
        $this->assertFalse($s->stop(['cmd_stop' => 'relative/path', 'timeout' => 5])['ok']);
    }

    public function testQueueRejectsUnknownAndDrainsOnce(): void
    {
        $q = new EventQueue(UPSGUARD_TEST_BASE . '/q');
        $this->assertFalse($q->push('REBOOT_NOW'));
        $this->assertTrue($q->push('ONBATT'));
        $this->assertTrue($q->push('RUN_STAGE', ['stage' => 2], 'ui'));
        $this->assertTrue($q->pending());
        $items = $q->drain();
        $this->assertSame(['ONBATT', 'RUN_STAGE'], array_column($items, 'name'));
        $this->assertSame([], $q->drain());
        $this->assertFalse($q->pending());
    }

    public function testLoggerRotatesAndStripsControlChars(): void
    {
        $f = UPSGUARD_TEST_BASE . '/log/test.log';
        $l = new Logger($f, 'info', 300, 2, false);
        for ($i = 0; $i < 20; $i++) {
            $l->info("line $i\nINJECTED");
        }
        $l->debug('hidden');
        $this->assertFileExists("$f.1");
        $this->assertFileDoesNotExist("$f.3");
        $this->assertStringNotContainsString("\nINJECTED", (string)file_get_contents($f));
        $this->assertStringNotContainsString('hidden', implode('', array_column($l->lines, 'msg')));
    }

    public function testHookBlockInstallWrapsAndRemovesCleanly(): void
    {
        $flash = \UpsGuard\NUT_CONFIG_DIR . '/ups/xnut-notify-hooks.sh';
        $live = \UpsGuard\NUT_ETC_DIR . '/xnut-notify-hooks.sh';
        @mkdir(dirname($flash), 0700, true);
        @mkdir(dirname($live), 0700, true);
        $orig = "#!/bin/bash\nONBATT () {\n    echo \"user onbatt\"\n}\n\nONLINE () {\n    echo \"user online\"\n}\n";
        file_put_contents($flash, $orig);
        file_put_contents($live, $orig);
        Hooks::install();
        Hooks::install(); // idempotent
        $t = (string)file_get_contents($flash);
        $this->assertSame(1, substr_count($t, Hooks::BEGIN));
        $this->assertSame(['nut3' => true, 'flash' => true, 'live' => true], Hooks::status());
        // the generated bash must parse and must keep calling the user's function
        $hook = \UpsGuard\PLUGIN_DIR . '/scripts/upsguard-hook';
        @mkdir(dirname($hook), 0700, true);
        file_put_contents($hook, "#!/bin/bash\necho \"guard \$1\"\n");
        chmod($hook, 0700);
        exec('bash -c ' . escapeshellarg("source " . escapeshellarg($flash) . "; ONBATT; LOWBATT; ONLINE") . ' 2>&1', $out, $code);
        $this->assertSame(0, $code, implode("\n", $out));
        $this->assertSame(['guard ONBATT', 'user onbatt', 'guard LOWBATT', 'guard ONLINE', 'user online'], $out);
        Hooks::remove();
        $this->assertSame(rtrim($orig), rtrim((string)file_get_contents($flash)));
        $this->assertFalse(Hooks::status()['flash']);
    }
}
