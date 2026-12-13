<?php

declare(strict_types=1);

namespace Shipard\Module\Hosting\Core\AddressKeys;

/**
 * Rezervovaná jména adresních klíčů (#191 D9, D14, D29): infrastrukturní
 * subdomény hostingu a jména vyhrazená pro přesměrování. V registru jsou
 * řádky `kind = reserved` vlastníka `reserved` (zakládá
 * {@see AddressKeysProvisioner}); bez databáze ho čte
 * {@see AddressKeyShape::checkWebId()}.
 */
final class ReservedNames
{
    public const string OWNER = 'reserved';

    public const array WEB_IDS = [
        'www', 'mail', 'smtp', 'imap', 'api', 'portal', 'admin', 'home',
        'ns', 'dev', 'test', 'app', 'auth', 'oidc',
        'hq', 'old',
    ];

    private function __construct()
    {
    }
}
