<?php

declare(strict_types=1);

namespace UpsGuard;

/** Event history shown on the dashboard (JSON lines, trimmed to history_max entries). */
class History
{
    private string $file;

    public function __construct(private int $max = 200, string $file = '')
    {
        $this->file = $file !== '' ? $file : CONFIG_DIR . '/history.jsonl';
    }

    public function add(string $type, string $message, string $level = 'info', ?int $at = null): void
    {
        $row = ['at' => $at ?? time(), 'type' => $type, 'level' => $level, 'msg' => mb_substr($message, 0, 500)];
        try {
            Fs::ensureDir(dirname($this->file));
            @file_put_contents($this->file, json_encode($row, JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND | LOCK_EX);
            clearstatcache(true, $this->file);
            if (filesize($this->file) > $this->max * 400) {
                $this->trim();
            }
        } catch (\Throwable $e) {
            // history is informational only
        }
    }

    /** @return list<array{at:int,type:string,level:string,msg:string}> newest first */
    public function recent(int $n = 50): array
    {
        if (!is_file($this->file)) {
            return [];
        }
        $lines = @file($this->file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
        $out = [];
        foreach (array_reverse(array_slice($lines, -$n)) as $l) {
            $j = json_decode($l, true);
            if (is_array($j)) {
                $out[] = $j;
            }
        }
        return $out;
    }

    public function clear(): void
    {
        @unlink($this->file);
    }

    private function trim(): void
    {
        $lines = @file($this->file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
        Fs::atomicWrite($this->file, implode("\n", array_slice($lines, -$this->max)) . "\n");
    }
}
