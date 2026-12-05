<?php

declare(strict_types=1);

namespace UpsGuard;

/**
 * Persistent runtime state (CONFIG_DIR/state.json). Survives a plugin or server restart in the
 * middle of an outage: the runner resumes from it. Only the runner (single instance) writes it.
 */
class StateStore
{
    public function __construct(private string $file = '')
    {
        if ($this->file === '') {
            $this->file = CONFIG_DIR . '/state.json';
        }
    }

    /** @return array<string,mixed> */
    public static function blank(): array
    {
        return [
            'schema' => 1,
            'phase' => 'idle',          // idle | onbatt | shutdown
            'power' => 'online',        // online | onbatt | unknown
            'comm' => 'ok',             // ok | bad
            'onbatt_since' => null,
            'online_since' => null,
            'stages_done' => [],
            'shutdown_requested' => false,
            'shutdown_reason' => '',
            'shutdown_done' => false,
            'boot_after_shutdown' => false,
            'services' => (object)[],   // id => {action, at, stage, dry, pending}
            'last_event' => null,
            'updated' => 0,
        ];
    }

    /** @return array<string,mixed> */
    public function load(): array
    {
        $s = Fs::readJson($this->file);
        $b = self::blank();
        if ($s === null) {
            $b['services'] = [];
            return $b;
        }
        $s = array_merge($b, array_intersect_key($s, $b));
        $s['services'] = is_array($s['services']) ? $s['services'] : [];
        $s['stages_done'] = array_values(array_filter(array_map('intval', (array)$s['stages_done'])));
        if (!in_array($s['phase'], ['idle', 'onbatt', 'shutdown'], true)) {
            $s['phase'] = 'idle';
        }
        return $s;
    }

    /** @param array<string,mixed> $s */
    public function save(array $s, int $now): void
    {
        $s['updated'] = $now;
        $s['services'] = (object)$s['services'];
        Fs::writeJson($this->file, $s);
    }
}
