<?php

declare(strict_types=1);

namespace Shipard\Core\Auth;

/**
 * Pozvánku pro uživatele vydat nejde (#220 D2): pozvat lze jen aktivního
 * ne-systémového uživatele s e-mailem — stejné pravidlo pro pozvánku
 * e-mailem i odkazem. `reason` je strojový důvod pro volajícího (endpoint
 * z něj dělá chybový kód, akce záznamu text).
 */
final class InvitationException extends \RuntimeException
{
    public const USER_NOT_FOUND = 'userNotFound';
    public const USER_NOT_ACTIVE = 'userNotActive';
    public const NO_EMAIL = 'noEmail';

    private function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }

    public static function userNotFound(): self
    {
        return new self(self::USER_NOT_FOUND, 'User not found');
    }

    public static function userNotActive(): self
    {
        return new self(self::USER_NOT_ACTIVE, 'User is not active');
    }

    public static function noEmail(): self
    {
        return new self(self::NO_EMAIL, 'User has no e-mail address');
    }
}
