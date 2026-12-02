<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Maps;

use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Document\AbstractDocumentLockProvider;
use Shipard\Core\Document\DocumentLockReason;
use Shipard\Module\Imports\Core\Areas\ConversionPlan;

/**
 * Zámek položek mapy podle oblasti převodu (`documentLockProviders` nad
 * `imports_core_map_entries`, #185 D67, task U7): položky mapy, jejíž oblast
 * je označená Hotovo, jdou jen číst — formulář změnu odmítne a nabídne jen
 * zobrazení. Stejně tak položky mapy, o kterých rozhoduje plán převodu
 * místo člověka (`decisions`, etapa 3b — fiskální roky podle prvního
 * převáděného roku). Akce položek hlídá {@see EntryDecisions}.
 *
 * Obnova map zapisuje mimo dokument ({@see MapStore}) a zamčené oblasti smí
 * přinést nové položky.
 */
class MapEntryLockProvider extends AbstractDocumentLockProvider
{
    public const SOURCE = 'import_area_locked';
    public const SOURCE_DERIVED = 'import_decisions_derived';

    public function lockReasons(string $tableId, array $data, ?array $original): array
    {
        $mapId = (int) ($original['map'] ?? $data['map'] ?? 0);
        if ($this->db === null || $mapId <= 0) {
            return [];
        }
        $reason = (new MapStore(new DataSourceConnection($this->db)))
            ->readOnlyReason($mapId, ConversionPlan::fromConfig($this->config));
        if ($reason === null) {
            return [];
        }
        $text = EntryDecisions::readOnlyText($this->config, $reason);
        return [new DocumentLockReason(
            $reason === MapStore::READ_ONLY_DERIVED ? self::SOURCE_DERIVED : self::SOURCE,
            $text,
            $text,
        )];
    }
}
