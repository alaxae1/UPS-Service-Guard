<?php

declare(strict_types=1);

namespace UpsGuard;

/**
 * Integration with nut3's user hook file xnut-notify-hooks.sh.
 *
 * nut3 sources /etc/nut/xnut-notify-hooks.sh from nut-notify (NOTIFYCMD) and nut-upssched-cmd and
 * calls the shell function named after the event, in the background (non-blocking). nut3 installs
 * the file with `cp -n`, so plugin updates keep it; only "Reset config" in nut3 overwrites it (the
 * watchdog then re-installs this block).
 *
 * We append a marked block that WRAPS existing user functions (they keep working, called after
 * ours) and never edits anything outside the markers. Both the flash copy and the live /etc/nut copy
 * are updated, so no NUT restart is needed.
 */
final class Hooks
{
    public const BEGIN = '# >>> upsguard (managed by UPS Service Guard - do not edit inside this block) >>>';
    public const END = '# <<< upsguard <<<';
    public const EVENTS = 'ONBATT ONLINE ONBATT_SHUTDOWN LOWBATT FSD SHUTDOWN COMMBAD COMMOK NOCOMM EARLY_STAGE REPLBATT';

    /** @return list<string> */
    public static function files(): array
    {
        return [NUT_CONFIG_DIR . '/ups/xnut-notify-hooks.sh', NUT_ETC_DIR . '/xnut-notify-hooks.sh'];
    }

    public static function block(): string
    {
        $hook = PLUGIN_DIR . '/scripts/upsguard-hook';
        return self::BEGIN . "\n"
            . "# Forwards NUT events to UPS Service Guard, then runs the original function (if any).\n"
            . "if [ -x $hook ]; then\n"
            . "    for __ug_ev in " . self::EVENTS . "; do\n"
            . "        if [ \"\$(type -t \"\$__ug_ev\")\" = function ] && [ \"\$(type -t \"__ug_orig_\$__ug_ev\")\" != function ]; then\n"
            . "            eval \"\$(declare -f \"\$__ug_ev\" | sed \"1s/^\$__ug_ev /__ug_orig_\$__ug_ev /\")\"\n"
            . "        fi\n"
            . "        eval \"\$__ug_ev () { $hook \$__ug_ev; if [ \\\"\\\$(type -t __ug_orig_\$__ug_ev)\\\" = function ]; then __ug_orig_\$__ug_ev; fi; }\"\n"
            . "    done\n"
            . "    unset __ug_ev\n"
            . "fi\n"
            . self::END . "\n";
    }

    public static function strip(string $text): string
    {
        $re = '/\n?' . preg_quote(self::BEGIN, '/') . '.*?' . preg_quote(self::END, '/') . '\n?/s';
        return (string)preg_replace($re, "\n", $text);
    }

    public static function installedIn(string $file): bool
    {
        if (!is_file($file)) {
            return false;
        }
        $t = (string)@file_get_contents($file);
        return str_contains($t, self::BEGIN) && str_contains($t, self::block());
    }

    /** @return array{nut3:bool,flash:bool,live:bool} */
    public static function status(): array
    {
        [$flash, $live] = self::files();
        return ['nut3' => is_dir(NUT_CONFIG_DIR), 'flash' => self::installedIn($flash), 'live' => self::installedIn($live)];
    }

    /** @return list<string> messages */
    public static function install(): array
    {
        $msg = [];
        foreach (self::files() as $f) {
            if (!is_file($f)) {
                $msg[] = "$f not found (nut3 not installed or not started yet) - skipped";
                continue;
            }
            if (self::installedIn($f)) {
                continue;
            }
            $t = rtrim(self::strip((string)file_get_contents($f)), "\n");
            if (!str_contains($t, '#!/bin/bash') && !str_contains($t, 'ONBATT')) {
                $msg[] = "$f does not look like a nut3 hook file - skipped";
                continue;
            }
            $bak = $f . '.upsguard.bak';
            if (!is_file($bak)) {
                @copy($f, $bak);
            }
            Fs::atomicWrite($f, $t . "\n\n" . self::block(), str_starts_with($f, '/etc/') ? 0640 : 0600);
            if (str_starts_with($f, '/etc/nut/')) {
                @chgrp($f, 'nut');
            }
            $msg[] = "hook installed in $f";
        }
        return $msg;
    }

    /** @return list<string> */
    public static function remove(): array
    {
        $msg = [];
        foreach (self::files() as $f) {
            if (!is_file($f)) {
                continue;
            }
            $t = (string)file_get_contents($f);
            if (!str_contains($t, self::BEGIN)) {
                continue;
            }
            Fs::atomicWrite($f, rtrim(self::strip($t), "\n") . "\n", str_starts_with($f, '/etc/') ? 0640 : 0600);
            if (str_starts_with($f, '/etc/nut/')) {
                @chgrp($f, 'nut');
            }
            $msg[] = "hook removed from $f";
        }
        return $msg;
    }
}
