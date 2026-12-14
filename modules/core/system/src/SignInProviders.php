<?php

declare(strict_types=1);

namespace Shipard\Module\Core\System;

use Shipard\Core\Config\DataSourceConfig;

/**
 * Název poskytovatele přihlášení pro obrazovku — `label` z politiky
 * přihlášení zdroje dat. Identita si pamatuje jen id poskytovatele; ten
 * mezitím z politiky mohl zmizet (správce ho odebral), proto `null`.
 *
 * Čte ho detail uživatele i akce Odpojit účet — jedno místo, aby obě
 * místa pojmenovala týž účet stejně.
 */
final class SignInProviders
{
    /** Název poskytovatele z politiky; `null`, když v ní není nebo politiku nejde přečíst. */
    public static function label(?DataSourceConfig $dsConfig, string $providerId): ?string
    {
        if ($dsConfig === null || $providerId === '') {
            return null;
        }
        try {
            $provider = $dsConfig->getAuthPolicy()->getProvider($providerId);
        } catch (\RuntimeException) {
            // Neplatná politika zdroj dat zavírá jinde (přihlášení, doctor);
            // přehled účtů kvůli ní nespadne.
            return null;
        }
        if ($provider === null) {
            return null;
        }
        return trim($provider->label) !== '' ? $provider->label : $providerId;
    }
}
