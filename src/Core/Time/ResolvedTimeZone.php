<?php

declare(strict_types=1);

namespace Shipard\Core\Time;

/**
 * Časová zóna zdroje dat a odkud je (#179 D2, D8): `config` = klíč `timeZone`
 * v `main.json`, `country` = výchozí zóna země zdroje dat.
 */
final readonly class ResolvedTimeZone
{
    public const string SOURCE_CONFIG = 'config';
    public const string SOURCE_COUNTRY = 'country';

    public function __construct(
        public string $zone,
        public string $source,
    ) {
    }
}
