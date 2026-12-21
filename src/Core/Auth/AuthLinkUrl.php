<?php

declare(strict_types=1);

namespace Shipard\Core\Auth;

/**
 * Odkaz s jednorázovým tokenem — jedna funkce pro pozvánku i obnovu hesla
 * (#220). Skládá se ze základní adresy zdroje dat, jak ji vidí prohlížeč
 * (`Api\RequestBaseUrl`: schéma, host a při adresování cestou `/<ID>`),
 * ne z požadavku — službu pozvánek volá i akce záznamu, která `Request`
 * nezná.
 *
 * Akce `invite` otevře stránku pozvánky s volbou způsobu přihlášení
 * (#44 D8), `set-password` nastavení hesla.
 */
final class AuthLinkUrl
{
    public const ACTION_INVITE = 'invite';
    public const ACTION_SET_PASSWORD = 'set-password';

    private function __construct()
    {
    }

    public static function of(string $baseUrl, string $action, #[\SensitiveParameter] string $token): string
    {
        return rtrim($baseUrl, '/') . '/app/?auth_action=' . $action . '&token=' . rawurlencode($token);
    }
}
