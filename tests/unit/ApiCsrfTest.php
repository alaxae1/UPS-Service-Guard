<?php

declare(strict_types=1);

namespace UpsGuard\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Regression test for the 0.1.0 bug "invalid CSRF token - reload the page": runs the real api.php
 * behind PHP's built-in server with an emulation of Unraid's local_prepend.php (which removes
 * csrf_token from $_POST after checking it) and posts exactly like js/upsguard.js does.
 */
final class ApiCsrfTest extends TestCase
{
    private static $server;
    private static int $port = 0;
    private static string $dir = '';
    private const TOKEN = 'FEEDFACE0123456789';

    public static function setUpBeforeClass(): void
    {
        self::$dir = UPSGUARD_TEST_BASE . '/api';
        @mkdir(self::$dir . '/config', 0700, true);
        file_put_contents(self::$dir . '/var.ini', 'csrf_token="' . self::TOKEN . "\"\n");
        self::$port = 20000 + random_int(0, 20000);
        $root = dirname(__DIR__, 2);
        $env = array_merge(getenv(), [
            'UPSGUARD_CONFIG_DIR' => self::$dir . '/config', 'UPSGUARD_RUN_DIR' => self::$dir . '/run',
            'UPSGUARD_NUT_DIR' => self::$dir . '/nut3', 'UPSGUARD_NUT_ETC' => self::$dir . '/etcnut',
            'UPSGUARD_VAR_INI' => self::$dir . '/var.ini', 'UPSGUARD_UPSC' => $root . '/tests/mocks/upsc',
            'UPSGUARD_DOCKER' => '/nonexistent', 'UPSGUARD_VIRSH' => '/nonexistent', 'MOCK_DIR' => self::$dir,
        ]);
        self::$server = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . self::$port, $root . '/tests/dev/router.php'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            null,
            $env
        );
        for ($i = 0; $i < 50; $i++) {
            if (@fsockopen('127.0.0.1', self::$port)) {
                return;
            }
            usleep(100000);
        }
        self::fail('built-in server did not start');
    }

    public static function tearDownAfterClass(): void
    {
        if (is_resource(self::$server)) {
            proc_terminate(self::$server);
            proc_close(self::$server);
        }
    }

    /** @return array{0:int,1:array<string,mixed>} */
    private function post(string $action, array $fields, array $headers = []): array
    {
        $body = http_build_query(array_merge(['action' => $action, 'data' => json_encode([])], $fields));
        $ctx = stream_context_create(['http' => [
            'method' => 'POST', 'ignore_errors' => true, 'timeout' => 10,
            'header' => array_merge(['Content-Type: application/x-www-form-urlencoded'], $headers),
            'content' => $body,
        ]]);
        $out = (string)file_get_contents('http://127.0.0.1:' . self::$port . '/plugins/upsguard/api.php?action=' . $action, false, $ctx);
        preg_match('#HTTP/\S+ (\d{3})#', $http_response_header[0] ?? '', $m);
        return [(int)($m[1] ?? 0), (array)json_decode($out, true)];
    }

    public function testPostLikeTheWebGuiSucceedsBehindUnraidPrepend(): void
    {
        [$code, $res] = $this->post('simulate', ['csrf_token' => self::TOKEN, 'ug_csrf' => self::TOKEN], ['X-CSRF-Token: ' . self::TOKEN]);
        $this->assertSame(200, $code, json_encode($res));
        $this->assertTrue($res['ok']);
        $this->assertArrayHasKey('plan', $res);
    }

    public function testOldClientWithoutUgCsrfIsTheReportedBug(): void
    {
        // 0.1.0 page: only csrf_token, which Unraid removes before api.php runs
        [$code, $res] = $this->post('simulate', ['csrf_token' => self::TOKEN]);
        $this->assertSame(403, $code);
        $this->assertStringContainsString('CSRF', (string)$res['error']);
    }

    public function testWrongTokenIsRejectedByUnraidLayer(): void
    {
        [$code] = $this->post('simulate', ['csrf_token' => 'NOPE', 'ug_csrf' => 'NOPE']);
        $this->assertSame(403, $code);
    }

    public function testForgedSecondFieldIsRejected(): void
    {
        [$code] = $this->post('simulate', ['csrf_token' => self::TOKEN, 'ug_csrf' => 'NOPE']);
        $this->assertSame(403, $code);
    }
}
