<?php

/**
 * UPS Service Guard - bootstrap: paths, constants and a tiny PSR-4 style autoloader.
 *
 * All runtime paths can be overridden through environment variables so the unit tests
 * (and a developer sandbox) never touch /boot or /var/run.
 */

declare(strict_types=1);

namespace UpsGuard;

const VERSION = '0.1.0';
const PLUGIN = 'upsguard';

/** Resolve a path from the environment (tests) or fall back to the Unraid default. */
function path(string $env, string $default): string
{
    $v = getenv($env);
    return ($v !== false && $v !== '') ? rtrim($v, '/') : $default;
}

define('UpsGuard\\CONFIG_DIR', path('UPSGUARD_CONFIG_DIR', '/boot/config/plugins/upsguard'));
define('UpsGuard\\RUN_DIR', path('UPSGUARD_RUN_DIR', '/var/run/upsguard'));
define('UpsGuard\\PLUGIN_DIR', path('UPSGUARD_PLUGIN_DIR', '/usr/local/emhttp/plugins/upsguard'));
define('UpsGuard\\NUT_CONFIG_DIR', path('UPSGUARD_NUT_DIR', '/boot/config/plugins/nut3'));
define('UpsGuard\\NUT_ETC_DIR', path('UPSGUARD_NUT_ETC', '/etc/nut'));

spl_autoload_register(static function (string $class): void {
    if (strncmp($class, 'UpsGuard\\', 9) !== 0) {
        return;
    }
    $rel = str_replace('\\', '/', substr($class, 9));
    $file = __DIR__ . '/' . $rel . '.php';
    if (is_file($file)) {
        require_once $file;
    }
});
