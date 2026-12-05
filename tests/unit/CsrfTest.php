<?php

declare(strict_types=1);

namespace UpsGuard\Tests;

use PHPUnit\Framework\TestCase;
use UpsGuard\Csrf;

final class CsrfTest extends TestCase
{
    private string $ini;

    protected function setUp(): void
    {
        $this->ini = UPSGUARD_TEST_BASE . '/var-' . bin2hex(random_bytes(3)) . '.ini';
        file_put_contents($this->ini, "NAME=\"Tower\"\ncsrf_token=\"0123456789ABCDEF\"\nmdState=\"STARTED\"\n");
    }

    public function testAcceptsTokenAfterUnraidRemovedCsrfToken(): void
    {
        // what api.php really receives on Unraid: csrf_token unset by local_prepend.php, ug_csrf kept
        $this->assertTrue(Csrf::valid(['ug_csrf' => '0123456789ABCDEF', 'action' => 'save_config'], [], [$this->ini]));
    }

    public function testAcceptsPlainFieldAndHeaderWhereNoPrependRuns(): void
    {
        $this->assertTrue(Csrf::valid(['csrf_token' => '0123456789ABCDEF'], [], [$this->ini]));
        $this->assertTrue(Csrf::valid([], ['HTTP_X_CSRF_TOKEN' => '0123456789ABCDEF'], [$this->ini]));
    }

    public function testRejectsMissingOrWrongToken(): void
    {
        $this->assertFalse(Csrf::valid([], [], [$this->ini]));
        $this->assertFalse(Csrf::valid(['ug_csrf' => 'WRONG'], [], [$this->ini]));
        $this->assertFalse(Csrf::valid(['ug_csrf' => ''], [], [$this->ini]));
        $this->assertFalse(Csrf::valid(['ug_csrf' => ['0123456789ABCDEF']], [], [$this->ini]));
    }

    public function testRejectsWhenVarIniIsMissing(): void
    {
        $this->assertFalse(Csrf::valid(['ug_csrf' => 'x'], [], ['/nonexistent/var.ini']));
    }

    public function testReadsTokenEvenIfVarIniIsNotParseable(): void
    {
        file_put_contents($this->ini, "broken=\"a\"b\"c(\ncsrf_token=\"AABBCC\"\n");
        $this->assertSame('AABBCC', Csrf::expected([$this->ini]));
    }

    public function testFallsBackToSecondLocation(): void
    {
        $this->assertSame('0123456789ABCDEF', Csrf::expected(['/nonexistent/var.ini', $this->ini]));
    }
}
