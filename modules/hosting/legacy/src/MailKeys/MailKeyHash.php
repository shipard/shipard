<?php

declare(strict_types=1);

namespace Shipard\Module\Hosting\Legacy\MailKeys;

/**
 * Poštovní klíč starého zdroje dat a jeho hash (#191 D23, D25,
 * docs/hosting.md §5.3c → Poštovní klíče) — shodně se starým Shipardem
 * (`config/mailRouter.json`): klíč `shpd_mr_` + 64 hex znaků
 * (`random_bytes(32)`), hash `sha256:` + hex SHA-256 celého klíče.
 * Klíč nikam nevypisovat; do logu a výpisů jde jen hash.
 */
final class MailKeyHash
{
    public const string KEY_PREFIX = 'shpd_mr_';
    public const string HASH_PREFIX = 'sha256:';

    private const string KEY_PATTERN = '/^shpd_mr_[0-9a-f]{64}$/';
    private const string HASH_PATTERN = '/^sha256:[0-9a-f]{64}$/';

    private function __construct()
    {
    }

    public static function generate(): string
    {
        return self::KEY_PREFIX . bin2hex(random_bytes(32));
    }

    public static function of(#[\SensitiveParameter] string $key): string
    {
        return self::HASH_PREFIX . hash('sha256', $key);
    }

    public static function isKey(#[\SensitiveParameter] string $value): bool
    {
        return preg_match(self::KEY_PATTERN, $value) === 1;
    }

    public static function isHash(string $value): bool
    {
        return preg_match(self::HASH_PATTERN, $value) === 1;
    }

    /** Potvrzení ze serveru nese hash aktuálního klíče? Porovnání v konstantním čase. */
    public static function matches(#[\SensitiveParameter] string $key, string $hash): bool
    {
        return hash_equals(self::of($key), $hash);
    }
}
