<?php

declare(strict_types=1);

namespace UpsGuard\Tests;

use PHPUnit\Framework\TestCase;
use UpsGuard\Config;
use UpsGuard\Fs;

final class ConfigTest extends TestCase
{
    public function testDefaultsAreValid(): void
    {
        [$c, $err] = Config::validate(Config::defaults());
        $this->assertSame([], $err);
        $this->assertTrue($c['general']['dry_run'], 'fresh installs start in dry-run mode');
        $this->assertCount(3, $c['stages']);
    }

    /** @dataProvider badNames */
    public function testRejectsDangerousTargets(string $type, string $name): void
    {
        $c = Config::defaults();
        $c['services'] = [['type' => $type, 'target' => $name, 'action' => 'stop']];
        [, $err] = Config::validate($c);
        $this->assertNotEmpty($err, "accepted: $name");
    }

    public static function badNames(): array
    {
        return [
            ['docker', 'plex; rm -rf /'], ['docker', '$(reboot)'], ['docker', '-v'], ['docker', ''],
            ['docker', 'a`id`'], ['vm', '--help'], ['vm', "win\nreboot"], ['vm', 'x|y'], ['vm', '../etc'],
        ];
    }

    public function testAcceptsTypicalNames(): void
    {
        $c = Config::defaults();
        $c['services'] = [
            ['type' => 'docker', 'target' => 'binhex-plex_pass.1', 'action' => 'stop'],
            ['type' => 'vm', 'target' => 'Windows 11 (Gaming)', 'action' => 'pause'],
        ];
        [$out, $err] = Config::validate($c);
        $this->assertSame([], $err);
        $this->assertMatchesRegularExpression('/^svc-[0-9a-f]{8}$/', $out['services'][0]['id']);
    }

    public function testNumbersAreRangeChecked(): void
    {
        $c = Config::defaults();
        $c['general']['onbatt_delay'] = '99999';
        $c['general']['poll_interval'] = 'abc';
        $c['stages'][0]['battery_below'] = 150;
        [$out, $err] = Config::validate($c);
        $this->assertCount(3, $err);
        $this->assertSame(3600, $out['general']['onbatt_delay']);
    }

    public function testSignalOnlyForDockerAndPauseNotForShell(): void
    {
        $c = Config::defaults();
        $c['services'] = [
            ['type' => 'vm', 'target' => 'win', 'action' => 'signal'],
            ['type' => 'shell', 'label' => 'x', 'action' => 'pause', 'cmd_stop' => '/bin/true'],
        ];
        [, $err] = Config::validate($c);
        $this->assertCount(2, $err);
    }

    public function testCommandSplittingHasNoShellSemantics(): void
    {
        $this->assertSame(['/bin/bash', '/boot/x y.sh', '$HOME', ';', 'a'], Config::splitCommand("/bin/bash '/boot/x y.sh' \$HOME ; a"));
        $this->assertNull(Config::splitCommand('/bin/echo "unterminated'));
        $this->assertNull(Config::commandError('/usr/bin/systemctl stop x'));
        $this->assertNotNull(Config::commandError('rm -rf /'));
        $this->assertNotNull(Config::commandError('/bin/../bin/sh'));
        $this->assertNotNull(Config::commandError("/bin/true\nreboot"));
    }

    public function testMigrationFromSchema0KeepsValuesAndBacksUp(): void
    {
        $dir = UPSGUARD_TEST_BASE . '/mig';
        @mkdir($dir, 0700, true);
        $file = "$dir/config.json";
        Fs::writeJson($file, ['onbatt_delay' => 120, 'dry_run' => false, 'services' => [['type' => 'docker', 'target' => 'plex', 'action' => 'stop']]]);
        $c = Config::load($file);
        $this->assertSame(1, $c['schema_version']);
        $this->assertSame(120, $c['general']['onbatt_delay']);
        $this->assertFalse($c['general']['dry_run']);
        $this->assertFileExists("$dir/config.v0.json");
        $this->assertSame(1, json_decode((string)file_get_contents($file), true)['schema_version']);
    }

    public function testInvalidFileDisablesThePlugin(): void
    {
        $dir = UPSGUARD_TEST_BASE . '/bad';
        @mkdir($dir, 0700, true);
        Fs::writeJson("$dir/config.json", ['schema_version' => 1, 'services' => [['type' => 'docker', 'target' => '$(x)', 'action' => 'stop']]]);
        $c = Config::load("$dir/config.json");
        $this->assertFalse($c['general']['enabled']);
        $this->assertNotEmpty($c['_errors']);
    }

    public function testSaveRefusesInvalidConfig(): void
    {
        $dir = UPSGUARD_TEST_BASE . '/save';
        @mkdir($dir, 0700, true);
        $c = Config::defaults();
        $c['general']['onbatt_delay'] = -5;
        $this->assertNotEmpty(Config::save($c, "$dir/config.json"));
        $this->assertFileDoesNotExist("$dir/config.json");
        $this->assertSame([], Config::save(Config::defaults(), "$dir/config.json"));
        $this->assertFileExists("$dir/config.json");
    }
}
