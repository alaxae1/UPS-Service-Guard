<?php

declare(strict_types=1);

namespace UpsGuard;

/**
 * Runs external programs WITHOUT a shell: the command is an argv array passed to proc_open,
 * so names coming from the configuration can never be interpreted as shell syntax.
 */
class Proc
{
    /**
     * @param list<string> $argv
     * @return array{code:int,out:string,err:string,timeout:bool}
     */
    public function run(array $argv, int $timeout = 30): array
    {
        if ($argv === [] || !is_string($argv[0]) || $argv[0] === '') {
            return ['code' => 127, 'out' => '', 'err' => 'empty command', 'timeout' => false];
        }
        $spec = [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $proc = @proc_open(array_values($argv), $spec, $pipes, null, null);
        if (!is_resource($proc)) {
            return ['code' => 127, 'out' => '', 'err' => 'cannot start ' . $argv[0], 'timeout' => false];
        }
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $out = $err = '';
        $deadline = microtime(true) + max(1, $timeout);
        $timedOut = false;
        $code = -1;
        while (true) {
            $r = [$pipes[1], $pipes[2]];
            $w = $e = null;
            if (@stream_select($r, $w, $e, 0, 200000) > 0) {
                foreach ($r as $p) {
                    $chunk = fread($p, 65536);
                    if ($chunk !== false && strlen($out) + strlen($err) < 1048576) {
                        if ($p === $pipes[1]) {
                            $out .= $chunk;
                        } else {
                            $err .= $chunk;
                        }
                    }
                }
            }
            $st = proc_get_status($proc);
            if (!$st['running']) {
                $code = (int)$st['exitcode'];
                $out .= (string)stream_get_contents($pipes[1]);
                $err .= (string)stream_get_contents($pipes[2]);
                break;
            }
            if (microtime(true) > $deadline) {
                $timedOut = true;
                proc_terminate($proc, 15);
                usleep(500000);
                $st = proc_get_status($proc);
                if ($st['running']) {
                    proc_terminate($proc, 9);
                }
                break;
            }
        }
        fclose($pipes[1]);
        fclose($pipes[2]);
        $closed = proc_close($proc);
        if ($code === -1) {
            $code = $timedOut ? 124 : $closed;
        }
        return ['code' => $code, 'out' => $out, 'err' => $err, 'timeout' => $timedOut];
    }

    public function exists(string $bin): bool
    {
        return is_file($bin) && is_executable($bin);
    }
}
