<?php

declare(strict_types=1);

namespace UpsGuard;

/** Small filesystem helpers: atomic writes and locked JSON I/O. */
final class Fs
{
    public static function ensureDir(string $dir, int $mode = 0700): void
    {
        if (!is_dir($dir) && !@mkdir($dir, $mode, true) && !is_dir($dir)) {
            throw new \RuntimeException("Cannot create directory $dir");
        }
    }

    /** Write via temp file + fsync + rename so a power loss never leaves a half-written file. */
    public static function atomicWrite(string $file, string $data, int $mode = 0600): void
    {
        self::ensureDir(dirname($file));
        $tmp = $file . '.tmp.' . getmypid();
        $fh = @fopen($tmp, 'wb');
        if ($fh === false) {
            throw new \RuntimeException("Cannot write $tmp");
        }
        try {
            if (fwrite($fh, $data) !== strlen($data)) {
                throw new \RuntimeException("Short write to $tmp");
            }
            fflush($fh);
            if (function_exists('fsync')) {
                fsync($fh);
            }
        } finally {
            fclose($fh);
        }
        @chmod($tmp, $mode);
        if (!@rename($tmp, $file)) {
            @unlink($tmp);
            throw new \RuntimeException("Cannot replace $file");
        }
    }

    /** @return array<mixed>|null */
    public static function readJson(string $file): ?array
    {
        if (!is_file($file)) {
            return null;
        }
        $raw = @file_get_contents($file);
        if ($raw === false || trim($raw) === '') {
            return null;
        }
        $data = json_decode($raw, true);
        return is_array($data) ? $data : null;
    }

    /** @param array<mixed> $data */
    public static function writeJson(string $file, array $data): void
    {
        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json === false) {
            throw new \RuntimeException('JSON encode failed: ' . json_last_error_msg());
        }
        self::atomicWrite($file, $json . "\n");
    }
}
