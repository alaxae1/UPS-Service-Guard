<?php

declare(strict_types=1);

namespace UpsGuard;

use UpsGuard\Drivers\DockerDriver;
use UpsGuard\Drivers\ShellDriver;
use UpsGuard\Drivers\VmDriver;

/**
 * Wiring and process control: builds the engine from the config, owns the locks and runs the
 * runner loop. Used by the CLI (scripts/upsguard) and the WebGUI API.
 *
 * Locks (flock, RUN_DIR):
 *   runner.lock - only one runner process
 *   action.lock - held while the state is read-modified-written (never while sleeping)
 */
class App
{
    public array $cfg;
    public Logger $log;
    public History $history;
    public EventQueue $queue;
    public StateStore $store;
    public Proc $proc;
    public Clock $clock;
    /** @var array<string,\UpsGuard\Drivers\DriverInterface> */
    public array $drivers;

    public function __construct(?array $cfg = null)
    {
        $this->cfg = $cfg ?? Config::load();
        $this->log = Logger::fromConfig($this->cfg['general']);
        $this->history = new History((int)$this->cfg['general']['history_max']);
        $this->queue = new EventQueue();
        $this->store = new StateStore();
        $this->proc = new Proc();
        $this->clock = new Clock();
        // binary/socket paths can be pointed at mocks for development (never set on a real server)
        $this->drivers = [
            'docker' => new DockerDriver($this->proc, path('UPSGUARD_DOCKER', '/usr/bin/docker'), path('UPSGUARD_DOCKER_SOCK', '/var/run/docker.sock')),
            'vm' => new VmDriver($this->proc, $this->clock, path('UPSGUARD_VIRSH', '/usr/bin/virsh'), path('UPSGUARD_LIBVIRT_SOCK', '/var/run/libvirt/libvirt-sock')),
            'shell' => new ShellDriver($this->proc),
        ];
    }

    public function engine(): Engine
    {
        return new Engine($this->cfg, $this->store, $this->drivers, $this->log, $this->history, $this->clock);
    }

    public function ups(): UpsReader
    {
        return new UpsReader(Config::upsName($this->cfg['general']), $this->proc, path('UPSGUARD_UPSC', UpsReader::UPSC));
    }

    /** @return resource|null */
    public static function lock(string $name, bool $wait, int $timeout = 0)
    {
        Fs::ensureDir(RUN_DIR);
        $fh = @fopen(RUN_DIR . "/$name.lock", 'c');
        if ($fh === false) {
            return null;
        }
        $deadline = microtime(true) + $timeout;
        do {
            if (flock($fh, LOCK_EX | LOCK_NB)) {
                return $fh;
            }
            if (!$wait) {
                break;
            }
            usleep(250000);
        } while ($timeout === 0 || microtime(true) < $deadline);
        fclose($fh);
        return null;
    }

    /** @param resource|null $fh */
    public static function unlock($fh): void
    {
        if (is_resource($fh)) {
            flock($fh, LOCK_UN);
            fclose($fh);
        }
    }

    public static function runnerActive(): bool
    {
        $fh = self::lock('runner', false);
        if ($fh === null) {
            return true;
        }
        self::unlock($fh);
        return false;
    }

    /** Start the runner in its own session (detached), unless one is running. */
    public function spawnRunner(): void
    {
        if (self::runnerActive()) {
            return;
        }
        $script = (string)realpath(__DIR__ . '/../scripts/upsguard');
        $php = PHP_BINARY !== '' ? PHP_BINARY : '/usr/bin/php';
        $argv = is_executable('/usr/bin/setsid') ? ['/usr/bin/setsid', '-f', $php, $script, 'runner'] : [$php, $script, 'runner'];
        $spec = [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']];
        $p = @proc_open($argv, $spec, $pipes);
        if (is_resource($p)) {
            if ($argv[0] !== '/usr/bin/setsid') {
                return; // fallback: keep it running as our child (CLI only)
            }
            proc_close($p);
        } else {
            $this->log->error('Could not start the runner process.');
        }
    }

    /** Queue an event/command and make sure the runner processes it. */
    public function dispatch(string $name, array $args = [], string $source = 'nut'): bool
    {
        if (!$this->queue->push($name, $args, $source)) {
            return false;
        }
        $this->spawnRunner();
        return true;
    }

    /** The runner: processes the queue and ticks while an outage is being handled, then exits. */
    public function runLoop(): int
    {
        $runner = self::lock('runner', false);
        if ($runner === null) {
            return 0;
        }
        $this->log->debug('runner started');
        while (true) {
            // pick up configuration changes saved in the WebGUI during an outage
            $this->cfg = Config::load();
            $reader = $this->ups();
            $act = self::lock('action', true, 600);
            if ($act === null) {
                $this->log->error('runner: could not acquire the action lock in 10 minutes');
                break;
            }
            try {
                $engine = $this->engine();
                foreach ($this->queue->drain() as $item) {
                    $engine->handle($item);
                }
                $cont = $engine->tick($reader->read());
            } catch (\Throwable $e) {
                $this->log->error('runner error: ' . $e->getMessage());
                $cont = true;
            } finally {
                self::unlock($act);
            }
            if (!$cont && !$this->queue->pending()) {
                break;
            }
            $wait = (int)$this->cfg['general']['poll_interval'];
            for ($i = 0; $i < $wait && !$this->queue->pending(); $i++) {
                sleep(1);
            }
        }
        self::unlock($runner);
        // an event that arrived between the last check and the unlock must not be lost
        if ($this->queue->pending()) {
            $this->spawnRunner();
        }
        $this->log->debug('runner finished');
        return 0;
    }

    /**
     * Array stop / poweroff (Unraid event "stopping", BLOCKING): if a UPS outage is being handled,
     * finish the ordered shutdown stop here, before Unraid stops VMs and Docker itself.
     */
    public function stopping(): int
    {
        $state = $this->store->load();
        if (!$this->cfg['general']['enabled'] || $state['phase'] === 'idle' || $state['power'] === 'online') {
            return 0; // a normal array stop: nothing to do
        }
        $timeout = (int)$this->cfg['general']['stopping_timeout'];
        $act = self::lock('action', true, $timeout);
        if ($act === null) {
            $this->log->error("stopping: action lock not free after $timeout s, letting Unraid continue");
            return 0;
        }
        try {
            $engine = $this->engine();
            if (!$engine->state['shutdown_done']) {
                $engine->handle(['name' => 'SHUTDOWN', 'source' => 'array stop']);
                $engine->tick($this->ups()->read());
            }
        } finally {
            self::unlock($act);
        }
        return 0;
    }

    /** Plugin start (boot / install / update). */
    public function boot(): int
    {
        Fs::ensureDir(CONFIG_DIR);
        Fs::ensureDir(RUN_DIR);
        $this->writeCron();
        if ($this->cfg['general']['hook_integration']) {
            foreach (Hooks::install() as $m) {
                $this->log->info($m);
            }
        }
        $act = self::lock('action', true, 30);
        try {
            $resume = $this->engine()->boot();
        } finally {
            self::unlock($act);
        }
        $this->log->info('UPS Service Guard ' . VERSION . ' started' . ($this->cfg['general']['dry_run'] ? ' (DRY-RUN mode)' : ''));
        if ($resume && $this->cfg['general']['enabled']) {
            $this->spawnRunner();
        }
        return 0;
    }

    /** Cron watchdog (every minute): catches missed hook events and re-installs a lost hook block. */
    public function watchdog(): int
    {
        $g = $this->cfg['general'];
        if (!$g['enabled'] || !$g['watchdog']) {
            return 0;
        }
        if ($g['hook_integration']) {
            $st = Hooks::status();
            if ($st['nut3'] && (!$st['flash'] || !$st['live'])) {
                foreach (Hooks::install() as $m) {
                    $this->log->warning("watchdog: $m");
                }
            }
        }
        $state = $this->store->load();
        if (self::runnerActive()) {
            return 0;
        }
        if ($state['phase'] !== 'idle') {
            $this->spawnRunner();
            return 0;
        }
        $ups = $this->ups()->read();
        if (UpsReader::power($ups) === 'onbatt') {
            $this->log->warning('watchdog: UPS is on battery but no event was received - starting outage handling');
            $this->dispatch('ONBATT', [], 'watchdog');
        }
        return 0;
    }

    public function writeCron(): void
    {
        $file = CONFIG_DIR . '/upsguard.cron';
        $want = $this->cfg['general']['watchdog'] && $this->cfg['general']['enabled']
            ? "# UPS Service Guard watchdog\n* * * * * " . PLUGIN_DIR . "/scripts/upsguard watchdog >/dev/null 2>&1\n"
            : '';
        $have = is_file($file) ? (string)file_get_contents($file) : '';
        if ($want === $have) {
            return;
        }
        if ($want === '') {
            @unlink($file);
        } else {
            Fs::atomicWrite($file, $want, 0600);
        }
        if (is_executable('/usr/local/sbin/update_cron')) {
            $this->proc->run(['/usr/local/sbin/update_cron'], 30);
        }
    }

    public function removeCron(): void
    {
        @unlink(CONFIG_DIR . '/upsguard.cron');
        if (is_executable('/usr/local/sbin/update_cron')) {
            $this->proc->run(['/usr/local/sbin/update_cron'], 30);
        }
    }
}
