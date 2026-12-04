<?php

declare(strict_types=1);

namespace Shipard\Module\Economy\Items;

use Shipard\Core\Database\DataSourceConnection;

/**
 * Druhy položek — co o nich potřebuje vědět kód mimo formulář druhu.
 *
 * **Výchozí druh typu položky** (#185 D108) je jediné místo, které říká,
 * do jakého druhu patří položka, když ho nikdo nevybral — druh podle typu
 * ve výměnném formátu (`KindResolver`), druh účetních položek
 * (`AccountingItemMaterializer`) a předvyplnění nové položky (`ItemsForm`):
 *
 * 1. živý systémový druh typu — řádek typu se `system_code` ze seedu pro
 *    tento typ,
 * 2. jinak živý druh typu s nejnižším id,
 * 3. jinak `null`.
 *
 * Zdroj dat s druhy na míru (převedenými ze zdroje) systémový druh typu
 * mít nemusí — provisioner ho zakládá jen typu bez druhu. Kód, který by
 * hledal přímo `system_code`, by v něm potichu selhal.
 */
final class ItemKinds
{
    /**
     * Stavy živého druhu (Koncept, V pořádku, Archiv k nahlédnutí) —
     * archivovaný (70) a smazaný (90) druh se nenabízí ani nehledá.
     */
    public const LIVE_STATES = [10, 40, 80];

    private const TABLE = 'economy_items_kinds';

    /**
     * @param ItemKindsSeed|null $seed seed místo výchozího — pro testy
     */
    public function __construct(
        private readonly DataSourceConnection $db,
        private readonly ?ItemKindsSeed $seed = null,
    ) {
    }

    /**
     * Výchozí druh typu položky; `null` = typ nemá žádný živý druh.
     * Jeden dotaz — volající, který ho potřebuje opakovaně, si výsledek
     * pamatuje.
     *
     * Systémový druh se bere jen s typem, kterému v seedu patří: druh,
     * kterému někdo typ změnil, výchozím druhem původního typu není.
     */
    public function defaultFor(int $itemType): ?int
    {
        $systemCodes = ($this->seed ?? ItemKindsSeed::default())?->codesForType($itemType) ?? [];

        if ($systemCodes === []) {
            $id = $this->db->fetchSingle(
                'SELECT id FROM ' . self::TABLE
                . ' WHERE item_type = %i AND docState IN %in'
                . ' ORDER BY id ASC LIMIT 1',
                $itemType,
                self::LIVE_STATES,
            );
        } else {
            $id = $this->db->fetchSingle(
                'SELECT id FROM ' . self::TABLE
                . ' WHERE item_type = %i AND docState IN %in'
                . ' ORDER BY (system_code IS NOT NULL AND system_code IN %in) DESC, id ASC LIMIT 1',
                $itemType,
                self::LIVE_STATES,
                $systemCodes,
            );
        }
        return $id ? (int) $id : null;
    }
}
