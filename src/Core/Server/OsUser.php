<?php

declare(strict_types=1);

namespace Shipard\Core\Server;

/**
 * Uživatel systému, který příkaz spustil — pro evidenci „kdo“ u změn
 * z konzole (#178 D11). Pod `sudo` je to ten, kdo `sudo` zavolal
 * (`SUDO_USER`), jinak vlastník procesu.
 */
final class OsUser
{
    private function __construct()
    {
    }

    public static function current(): string
    {
        $sudoUser = getenv('SUDO_USER');
        if (is_string($sudoUser) && $sudoUser !== '') {
            return $sudoUser;
        }
        if (!function_exists('posix_geteuid')) {
            return 'unknown';
        }
        $uid = posix_geteuid();
        return posix_getpwuid($uid)['name'] ?? (string) $uid;
    }
}
