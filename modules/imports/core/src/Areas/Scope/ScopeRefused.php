<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas\Scope;

/**
 * Rozsah převodu nejde nastavit (#225 D8, task U9) — odmítnutí služby
 * {@see ScopeSetup} s kódem důvodu. Text pro člověka skládá volající
 * z katalogu (`scope.refused.<kód>`); zpráva výjimky je anglická věta pro
 * konzoli a log. Porušené pravidlo způsobu oblasti hlásí
 * `Areas\AreaRuleException` jako u akce Způsob.
 */
final class ScopeRefused extends \RuntimeException
{
    /** Na zdroji běží úloha. */
    public const JOB_RUNNING = 'jobRunning';
    /** Volba v plánu není, není volbou rozsahu, nebo doplňku chybí jeho volba. */
    public const INVALID_CHOICES = 'invalidChoices';
    /** Druh zdroje nemá ve zdroji dat konektor. */
    public const NO_CONNECTOR = 'noConnector';
    /** Zdroj nemá aktivní snímek. */
    public const NO_SNAPSHOT = 'noSnapshot';
    /** S Doklady v rozsahu chybí první převáděný rok. */
    public const DOCUMENTS_YEAR_MISSING = 'documentsYearMissing';
    /** Zdroj takový fiskální rok nemá. */
    public const YEAR_UNKNOWN = 'yearUnknown';
    /** Používané období by začínalo později než období dokladů. */
    public const USAGE_TOO_LATE = 'usageTooLate';
    /** Mimo režim převodu by změna nechala v oblasti převedená data, která nejde přestavět. */
    public const KEEPS_CONVERTED_DATA = 'keepsConvertedData';

    /** @param array<string, scalar> $params parametry textu (`year`, `areas`, `detail`) */
    public function __construct(public readonly string $reason, string $message, public readonly array $params = [])
    {
        parent::__construct($message);
    }
}
