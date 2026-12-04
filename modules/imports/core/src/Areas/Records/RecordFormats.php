<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas\Records;

/**
 * Formáty pokynů, které oblast záznamů umí uložit (#185 D113, task
 * import-records U1). Registr je v jádru převodu, ne v plánu — plán formát
 * jen jmenuje (`format` oblasti druhu `records`) a konektor ho potvrzuje
 * v `Connector\RecordDefinition`.
 */
final class RecordFormats
{
    /** Doklad výměnného formátu ukládaný `DocumentApplier`em v importním módu. */
    public const DOCUMENT = 'shpd.docs.document.v1';

    /** Formáty, které převod zná. */
    public const IDS = [self::DOCUMENT];

    public static function has(string $format): bool
    {
        return in_array($format, self::IDS, true);
    }
}
