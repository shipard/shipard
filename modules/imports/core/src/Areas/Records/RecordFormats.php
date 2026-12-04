<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas\Records;

use Shipard\Module\Imports\Core\Areas\Records\Format\DocumentRecordFormat;
use Shipard\Module\Imports\Core\Areas\Records\Format\RecordFormat;
use Shipard\Module\Imports\Core\Areas\Records\Format\RecordFormatContext;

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

    /**
     * Formát pro jeden běh převodu.
     *
     * @throws \InvalidArgumentException formát převod nezná
     */
    public static function create(string $format, RecordFormatContext $context): RecordFormat
    {
        return match ($format) {
            self::DOCUMENT => new DocumentRecordFormat($context),
            default => throw new \InvalidArgumentException("Unknown record format '{$format}'."),
        };
    }
}
