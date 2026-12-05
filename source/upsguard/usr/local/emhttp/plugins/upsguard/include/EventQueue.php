<?php

declare(strict_types=1);

namespace UpsGuard;

/**
 * Inbox of the runner. Hooks, the watchdog and the WebGUI append commands here; the runner is
 * the only consumer and the only writer of the state, so nothing races on state.json.
 * Lives in RUN_DIR (RAM): after a reboot stale commands must not be replayed.
 */
class EventQueue
{
    public const EVENTS = ['ONBATT', 'ONLINE', 'LOWBATT', 'FSD', 'SHUTDOWN', 'ONBATT_SHUTDOWN', 'COMMBAD', 'COMMOK',
        'NOCOMM', 'EARLY_STAGE', 'REPLBATT'];
    public const COMMANDS = ['RUN_STAGE', 'RUN_SHUTDOWN', 'RESTORE', 'RESUME'];

    private string $file;

    public function __construct(string $dir = '')
    {
        $this->file = ($dir !== '' ? $dir : RUN_DIR) . '/queue.jsonl';
    }

    public function push(string $name, array $args = [], string $source = 'nut'): bool
    {
        if (!in_array($name, self::EVENTS, true) && !in_array($name, self::COMMANDS, true)) {
            return false;
        }
        Fs::ensureDir(dirname($this->file));
        $line = json_encode(['name' => $name, 'args' => $args, 'source' => $source, 'at' => time()]) . "\n";
        return @file_put_contents($this->file, $line, FILE_APPEND | LOCK_EX) !== false;
    }

    /** Atomically take every queued item. @return list<array{name:string,args:array,source:string,at:int}> */
    public function drain(): array
    {
        if (!is_file($this->file)) {
            return [];
        }
        $fh = @fopen($this->file, 'c+');
        if ($fh === false) {
            return [];
        }
        $items = [];
        if (flock($fh, LOCK_EX)) {
            $raw = stream_get_contents($fh) ?: '';
            ftruncate($fh, 0);
            fflush($fh);
            flock($fh, LOCK_UN);
            foreach (explode("\n", $raw) as $l) {
                $j = json_decode($l, true);
                if (is_array($j) && isset($j['name']) && is_string($j['name'])) {
                    $items[] = ['name' => $j['name'], 'args' => is_array($j['args'] ?? null) ? $j['args'] : [],
                        'source' => (string)($j['source'] ?? ''), 'at' => (int)($j['at'] ?? 0)];
                }
            }
        }
        fclose($fh);
        return $items;
    }

    public function pending(): bool
    {
        clearstatcache(true, $this->file);
        return is_file($this->file) && filesize($this->file) > 0;
    }
}
