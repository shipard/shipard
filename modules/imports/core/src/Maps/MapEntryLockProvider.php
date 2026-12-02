<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Maps;

use Shipard\Core\Document\AbstractDocumentLockProvider;
use Shipard\Core\Document\DocumentLockReason;
use Shipard\Module\Imports\Core\Areas\AreaStore;

/**
 * Zámek položek mapy podle oblasti převodu (`documentLockProviders` nad
 * `imports_core_map_entries`, #185 D67, task U7): položky mapy, jejíž oblast
 * je označená Hotovo, jdou jen číst — formulář změnu odmítne a nabídne jen
 * zobrazení. Akce položek hlídá {@see EntryDecisions}.
 *
 * Obnova map zapisuje mimo dokument ({@see MapStore}) a zamčené oblasti smí
 * přinést nové položky.
 */
class MapEntryLockProvider extends AbstractDocumentLockProvider
{
    public const SOURCE = 'import_area_locked';

    public function lockReasons(string $tableId, array $data, ?array $original): array
    {
        $mapId = (int) ($original['map'] ?? $data['map'] ?? 0);
        if ($this->db === null || $mapId <= 0) {
            return [];
        }
        $locked = $this->db->query(
            'SELECT COUNT(*) FROM %n m JOIN %n a ON a.[area] = m.[area] WHERE a.[locked] = 1 AND m.[id] = %i',
            MapStore::MAPS,
            AreaStore::TABLE,
            $mapId,
        )->fetchSingle();
        if ((int) $locked === 0) {
            return [];
        }
        $text = EntryDecisions::lockedText($this->config);
        return [new DocumentLockReason(self::SOURCE, $text, $text)];
    }
}
