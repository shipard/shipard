<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Core\Server;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Server\OsUser;

/** Uživatel systému pro evidenci změn z konzole (#178 D11). */
class OsUserTest extends TestCase
{
    private string|false $sudoUser;

    protected function setUp(): void
    {
        $this->sudoUser = getenv('SUDO_USER');
    }

    protected function tearDown(): void
    {
        $this->sudoUser === false ? putenv('SUDO_USER') : putenv('SUDO_USER=' . $this->sudoUser);
    }

    public function testUnderSudoItIsTheUserWhoCalledSudo(): void
    {
        putenv('SUDO_USER=jana');
        $this->assertSame('jana', OsUser::current());
    }

    public function testWithoutSudoItIsTheProcessOwner(): void
    {
        putenv('SUDO_USER');
        $expected = posix_getpwuid(posix_geteuid())['name'] ?? (string) posix_geteuid();
        $this->assertSame($expected, OsUser::current());

        putenv('SUDO_USER=');
        $this->assertSame($expected, OsUser::current());
    }
}
