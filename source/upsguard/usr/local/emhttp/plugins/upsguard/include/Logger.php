<?php

declare(strict_types=1);

namespace UpsGuard;

/**
 * Logs to syslog (tag "upsguard") and to a size-rotated file on the flash drive.
 * Writes to the flash are small and only happen on events, never in an idle loop.
 */
class Logger
{
    private const LEVELS = ['debug' => 0, 'info' => 1, 'warning' => 2, 'error' => 3];

    /** @var list<array{level:string,msg:string}> in-memory copy (tests, API responses) */
    public array $lines = [];

    public function __construct(
        private string $file = '',
        private string $minLevel = 'info',
        private int $maxBytes = 524288,
        private int $keep = 3,
        private bool $syslog = true
    ) {
    }

    public static function fromConfig(array $general): self
    {
        return new self(
            CONFIG_DIR . '/logs/upsguard.log',
            (string)($general['log_level'] ?? 'info'),
            max(64, (int)($general['log_max_kb'] ?? 512)) * 1024,
            max(1, (int)($general['log_keep'] ?? 3))
        );
    }

    public function debug(string $m): void
    {
        $this->log('debug', $m);
    }

    public function info(string $m): void
    {
        $this->log('info', $m);
    }

    public function warning(string $m): void
    {
        $this->log('warning', $m);
    }

    public function error(string $m): void
    {
        $this->log('error', $m);
    }

    public function log(string $level, string $msg): void
    {
        $level = isset(self::LEVELS[$level]) ? $level : 'info';
        if (self::LEVELS[$level] < (self::LEVELS[$this->minLevel] ?? 1)) {
            return;
        }
        // never let control characters from external output forge log lines
        $msg = preg_replace('/[\x00-\x1F\x7F]+/', ' ', $msg) ?? '';
        $this->lines[] = ['level' => $level, 'msg' => $msg];
        if ($this->syslog) {
            $prio = ['debug' => LOG_DEBUG, 'info' => LOG_INFO, 'warning' => LOG_WARNING, 'error' => LOG_ERR][$level];
            openlog('upsguard', LOG_PID, LOG_DAEMON);
            syslog($prio, $msg);
        }
        if ($this->file !== '') {
            $this->writeFile(sprintf("%s [%s] %s\n", date('Y-m-d H:i:s'), strtoupper($level), $msg));
        }
    }

    private function writeFile(string $line): void
    {
        try {
            Fs::ensureDir(dirname($this->file));
            clearstatcache(true, $this->file);
            if (is_file($this->file) && filesize($this->file) + strlen($line) > $this->maxBytes) {
                $this->rotate();
            }
            @file_put_contents($this->file, $line, FILE_APPEND | LOCK_EX);
            @chmod($this->file, 0600);
        } catch (\Throwable $e) {
            // logging must never break an action; syslog already has the line
        }
    }

    private function rotate(): void
    {
        for ($i = $this->keep - 1; $i >= 1; $i--) {
            if (is_file("{$this->file}.$i")) {
                @rename("{$this->file}.$i", "{$this->file}." . ($i + 1));
            }
        }
        @unlink("{$this->file}.{$this->keep}");
        @rename($this->file, "{$this->file}.1");
    }

    /** Last $n lines of the current log file (for the UI). @return list<string> */
    public function tail(int $n = 200): array
    {
        if ($this->file === '' || !is_file($this->file)) {
            return [];
        }
        $lines = @file($this->file, FILE_IGNORE_NEW_LINES) ?: [];
        return array_slice($lines, -$n);
    }
}
