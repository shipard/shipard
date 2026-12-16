<?php

declare(strict_types=1);

namespace Shipard\Core\Auth;

/**
 * Odpojení účtu by poslednímu aktivnímu správci zdroje dat vzalo poslední
 * způsob přihlášení (#44 D11) — {@see UserIdentities::unlink()} ho odmítne.
 * Break-glass zůstává `shpd-ds auth-emergency-login`.
 */
final class LastAdminLoginException extends \RuntimeException
{
    public function __construct(public readonly int $userId)
    {
        parent::__construct(
            "User {$userId} is the last active administrator and this is their only way to sign in",
        );
    }
}
