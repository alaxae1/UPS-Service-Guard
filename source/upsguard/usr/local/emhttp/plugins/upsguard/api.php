<?php

/**
 * UPS Service Guard - JSON API for the WebGUI page.
 *
 * Reached only through the authenticated Unraid WebGUI (/plugins/upsguard/api.php).
 * GET  = read-only actions. POST = changes; Unraid validates csrf_token for every POST and we
 * check it again here. All input is validated by Config::validate() / whitelists.
 */

declare(strict_types=1);

require_once __DIR__ . '/include/bootstrap.php';

use UpsGuard\App;
use UpsGuard\Config;
use UpsGuard\Fs;
use UpsGuard\Hooks;
use UpsGuard\UpsReader;

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

function reply(array $data, int $code = 200): never
{
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function csrf_ok(): bool
{
    $ini = @parse_ini_file(UpsGuard\path('UPSGUARD_VAR_INI', '/var/local/emhttp/var.ini'));
    $want = is_array($ini) ? (string)($ini['csrf_token'] ?? '') : '';
    $got = (string)($_POST['csrf_token'] ?? '');
    return $want !== '' && $got !== '' && hash_equals($want, $got);
}

/** Small RAM cache so a dashboard refresh every few seconds costs at most one docker/virsh/upsc call. */
function cached(string $key, int $ttl, callable $fn): mixed
{
    $f = UpsGuard\RUN_DIR . "/cache-$key.json";
    clearstatcache(true, $f);
    if (is_file($f) && time() - (int)filemtime($f) < $ttl) {
        $d = json_decode((string)file_get_contents($f), true);
        if (is_array($d)) {
            return $d['v'];
        }
    }
    $v = $fn();
    try {
        Fs::atomicWrite($f, (string)json_encode(['v' => $v]));
    } catch (Throwable $e) {
        // cache is optional
    }
    return $v;
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$action = (string)($_GET['action'] ?? $_POST['action'] ?? '');
if (!preg_match('/^[a-z_]{1,32}$/', $action)) {
    reply(['ok' => false, 'error' => 'invalid action'], 400);
}
$writes = ['save_config', 'simulate', 'run_stage', 'restore', 'hook', 'clear_history', 'test_command'];
if (in_array($action, $writes, true)) {
    if ($method !== 'POST') {
        reply(['ok' => false, 'error' => 'POST required'], 405);
    }
    if (!csrf_ok()) {
        reply(['ok' => false, 'error' => 'invalid CSRF token - reload the page'], 403);
    }
}
$input = [];
if (isset($_POST['data'])) {
    if (strlen((string)$_POST['data']) > 512 * 1024) {
        reply(['ok' => false, 'error' => 'payload too large'], 413);
    }
    $input = json_decode((string)$_POST['data'], true);
    if (!is_array($input)) {
        reply(['ok' => false, 'error' => 'invalid JSON payload'], 400);
    }
}

try {
    $app = new App();
    switch ($action) {
        case 'status':
            $ups = cached('ups', 3, fn() => $app->ups()->read());
            $state = $app->store->load();
            $svc = cached('svc', 8, function () use ($app) {
                $out = [];
                foreach ($app->cfg['services'] as $s) {
                    $d = $app->drivers[$s['type']];
                    $out[$s['id']] = $d->available() ? ($s['type'] === 'shell' && $s['cmd_status'] === '' ? 'unknown' : $d->status($s)) : 'unavailable';
                }
                return $out;
            });
            reply([
                'ok' => true,
                'version' => UpsGuard\VERSION,
                'now' => time(),
                'ups' => $ups + ['power_state' => UpsReader::power($ups)],
                'state' => $state,
                'services' => $svc,
                'runner' => App::runnerActive(),
                'hook' => Hooks::status(),
                'dry_run' => $app->cfg['general']['dry_run'],
                'enabled' => $app->cfg['general']['enabled'],
                'config_errors' => $app->cfg['_errors'] ?? [],
                'history' => $app->history->recent(40),
            ]);
            // no break: reply() terminates the request
        case 'config':
            $cfg = $app->cfg;
            unset($cfg['_errors']);
            reply(['ok' => true, 'config' => $cfg, 'errors' => $app->cfg['_errors'] ?? [], 'ups_default' => Config::upsName(['ups_name' => '']),
                'signals' => Config::SIGNALS]);
            // no break: reply() terminates the request
        case 'discover':
            $res = cached('discover', 10, function () use ($app) {
                $d = $app->drivers['docker'];
                $v = $app->drivers['vm'];
                return ['docker' => ['available' => $d->available(), 'items' => $d->discover()],
                    'vm' => ['available' => $v->available(), 'items' => $v->discover()]];
            });
            reply(['ok' => true] + $res);
            // no break: reply() terminates the request
        case 'log':
            reply(['ok' => true, 'lines' => $app->log->tail(300)]);
            // no break: reply() terminates the request
        case 'save_config':
            $errors = Config::save($input);
            if ($errors !== []) {
                reply(['ok' => false, 'errors' => $errors], 422);
            }
            $app = new App();
            $app->writeCron();
            if ($app->cfg['general']['hook_integration']) {
                Hooks::install();
            }
            @unlink(UpsGuard\RUN_DIR . '/cache-svc.json');
            $app->log->info('Configuration saved from the WebGUI.');
            reply(['ok' => true]);
            // no break: reply() terminates the request
        case 'simulate':
            reply(['ok' => true, 'plan' => $app->engine()->simulate()]);
            // no break: reply() terminates the request
        case 'run_stage':
            $st = (string)($input['stage'] ?? '');
            if ($st === 'shutdown') {
                $app->dispatch('RUN_SHUTDOWN', [], 'webgui');
            } elseif (preg_match('/^[1-3]$/', $st)) {
                $app->dispatch('RUN_STAGE', ['stage' => (int)$st], 'webgui');
            } else {
                reply(['ok' => false, 'error' => 'invalid stage'], 400);
            }
            reply(['ok' => true, 'queued' => true]);
            // no break: reply() terminates the request
        case 'restore':
            $app->dispatch('RESTORE', [], 'webgui');
            reply(['ok' => true, 'queued' => true]);
            // no break: reply() terminates the request
        case 'hook':
            $op = (string)($input['op'] ?? '');
            $msg = match ($op) {
                'install' => Hooks::install(),
                'remove' => Hooks::remove(),
                default => null,
            };
            if ($msg === null) {
                reply(['ok' => false, 'error' => 'invalid operation'], 400);
            }
            foreach ($msg as $m) {
                $app->log->info($m);
            }
            reply(['ok' => true, 'messages' => $msg, 'hook' => Hooks::status()]);
            // no break: reply() terminates the request
        case 'clear_history':
            $app->history->clear();
            reply(['ok' => true]);
            // no break: reply() terminates the request
        case 'test_command':
            // validates a shell-service command and reports whether the program exists - does NOT run it
            $cmd = (string)($input['cmd'] ?? '');
            $err = Config::commandError($cmd);
            if ($err === null) {
                $argv = Config::splitCommand($cmd) ?? [];
                $err = is_executable($argv[0]) ? null : $argv[0] . ' does not exist or is not executable';
            }
            reply(['ok' => $err === null, 'error' => $err]);
            // no break: reply() terminates the request
        default:
            reply(['ok' => false, 'error' => 'unknown action'], 404);
    }
} catch (Throwable $e) {
    reply(['ok' => false, 'error' => 'internal error: ' . $e->getMessage()], 500);
}
