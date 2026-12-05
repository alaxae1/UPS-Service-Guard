<?php

declare(strict_types=1);

// Sandbox every runtime path: the tests must never touch /boot, /etc/nut or /var/run.
$base = sys_get_temp_dir() . '/upsguard-tests-' . getmypid();
@mkdir($base, 0700, true);
putenv("UPSGUARD_CONFIG_DIR=$base/config");
putenv("UPSGUARD_RUN_DIR=$base/run");
putenv("UPSGUARD_NUT_DIR=$base/nut3");
putenv("UPSGUARD_NUT_ETC=$base/etc-nut");
putenv("UPSGUARD_PLUGIN_DIR=$base/plugin");
define('UPSGUARD_TEST_BASE', $base);

require_once __DIR__ . '/../source/upsguard/usr/local/emhttp/plugins/upsguard/include/bootstrap.php';
require_once __DIR__ . '/Fakes.php';

register_shutdown_function(static function () use ($base): void {
    exec('rm -rf ' . escapeshellarg($base));
});
