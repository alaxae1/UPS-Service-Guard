<?php

declare(strict_types=1);

namespace UpsGuard;

/**
 * CSRF check for api.php, compatible with Unraid's request pipeline.
 *
 * Unraid's auto-prepended local_prepend.php validates `csrf_token` (POST field or X-CSRF-Token header)
 * for every POST and then UNSETS $_POST['csrf_token'] and HTTP_X_CSRF_TOKEN. A plugin endpoint therefore
 * never sees that field. The WebGUI sends the same token a second time as `ug_csrf`, which we verify
 * ourselves (defence in depth, and protection where the prepend file is not active).
 */
final class Csrf
{
    public const FIELD = 'ug_csrf';

    /** var.ini locations: Unraid's own relative path (cwd /usr/local/emhttp) and the absolute one. */
    public static function iniFiles(): array
    {
        $env = getenv('UPSGUARD_VAR_INI');
        if ($env !== false && $env !== '') {
            return [$env];
        }
        return ['/var/local/emhttp/var.ini', '/usr/local/emhttp/state/var.ini'];
    }

    public static function expected(?array $files = null): string
    {
        foreach ($files ?? self::iniFiles() as $f) {
            if (!is_file($f)) {
                continue;
            }
            $ini = @parse_ini_file($f);
            if (is_array($ini) && isset($ini['csrf_token']) && (string)$ini['csrf_token'] !== '') {
                return (string)$ini['csrf_token'];
            }
            // var.ini may contain values that the INI parser rejects: read the one line we need
            $raw = (string)@file_get_contents($f);
            if (preg_match('/^csrf_token="?([A-Za-z0-9]+)"?\s*$/m', $raw, $m)) {
                return $m[1];
            }
        }
        return '';
    }

    /**
     * @param array<string,mixed> $post   $_POST after Unraid's prepend (csrf_token usually removed)
     * @param array<string,mixed> $server $_SERVER
     */
    public static function valid(array $post, array $server, ?array $files = null): bool
    {
        $want = self::expected($files);
        if ($want === '') {
            return false;
        }
        foreach ([$post[self::FIELD] ?? null, $post['csrf_token'] ?? null, $server['HTTP_X_CSRF_TOKEN'] ?? null] as $got) {
            if (is_string($got) && $got !== '' && hash_equals($want, $got)) {
                return true;
            }
        }
        return false;
    }
}
