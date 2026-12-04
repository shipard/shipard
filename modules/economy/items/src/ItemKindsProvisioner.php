<?php

declare(strict_types=1);

namespace Shipard\Module\Economy\Items;

use Shipard\Core\Database\DataSourceConnection;

/**
 * Idempotentní seed systémových druhů položek do tabulky `economy_items_kinds`.
 * Stejný pattern jako `UnitsProvisioner` — `system_code` je marker systémového záznamu.
 *
 * Systémový druh vzniká i s kódem (přirozený klíč, #185 D105) rovným
 * systémovému kódu. Kdy druh seedu v tabulce chybí, říká režim
 * {@see ItemKindsRule} (#185 D108):
 *
 * - **podle kódu** — druh drží řádek se stejným `system_code` **nebo se
 *   stejným kódem**, v jakémkoli stavu. Kód může držet druh převzatý
 *   převodem (typ zdroje `service` založený ze zdroje): druhý řádek s týmž
 *   kódem unikátní index nedovolí a existující řádek provisioner nemění.
 * - **podle typu** (výchozí) — navíc druh nechybí, když jeho typ položky už
 *   nějaký druh mimo koš má. Zdroj dat s druhy na míru tak nedostane vedle
 *   nich systémový druh stejného významu (vzor číselných řad —
 *   `NumberSeriesProvisioner`). Archivovaný druh typ obsazuje, druh v koši ne.
 *
 * Podle typu ho volá `DsUpgradeCommand`, podle kódu plnič výchozích dat
 * převodu (`ItemKindsFill`).
 */
class ItemKindsProvisioner
{
    private const TABLE = 'economy_items_kinds';
    private const DELETED = 90;

    public function __construct(
        private readonly DataSourceConnection $db,
        private readonly string $seedFilePath,
    ) {}

    /** Cesta k seedu systémových druhů modulu; null = soubor chybí. */
    public static function defaultSeedFile(): ?string
    {
        return ItemKindsSeed::defaultFile();
    }

    /** Provisioner nad seedem modulu; null = seed soubor není. */
    public static function forDefaultSeed(DataSourceConnection $db): ?self
    {
        $seedFile = self::defaultSeedFile();
        return $seedFile === null ? null : new self($db, $seedFile);
    }

    /**
     * Co by {@see self::provision()} ve stejném režimu založil — jen čte
     * (#185 D105). Jeden dotaz na kódy; podle typu druhý na obsazené typy,
     * a jen když podle kódu něco chybí.
     *
     * @return list<string> systémové kódy seedu, které v tabulce chybí
     */
    public function plan(ItemKindsRule $rule = ItemKindsRule::ByType): array
    {
        return array_column($this->toCreate($rule), 'system_code');
    }

    /**
     * Systémové kódy seedu bez ohledu na tabulku — jen čte soubor. Jsou to
     * zároveň kódy (přirozené klíče) systémových druhů; převod podle nich
     * pozná „založit“, které by s výchozími druhy kolidovalo (#185 D91).
     *
     * @return list<string> každý kód jednou, v pořadí seedu
     */
    public function codes(): array
    {
        return $this->seed()->codes();
    }

    /**
     * Druh seedu, který se nezakládá — existuje, nebo jeho typ drží jiný
     * druh —, se počítá jako `existing`.
     *
     * @return array{kinds: array{created: int, existing: int}}
     */
    public function provision(ItemKindsRule $rule = ItemKindsRule::ByType): array
    {
        $created = 0;
        foreach ($this->toCreate($rule) as $entry) {
            $code = $entry['system_code'];
            $this->db->insertRow(self::TABLE, [
                'name'         => (string) ($entry['name:cs'] ?? $entry['name'] ?? $code),
                'item_type'    => $entry['item_type'],
                'system_code'  => $code,
                'code'         => $code,
                'docState'     => 40,
                'docStateMain' => 3,
            ]);
            $created++;
        }

        return ['kinds' => [
            'created'  => $created,
            'existing' => count($this->seed()->entries()) - $created,
        ]];
    }

    /**
     * Záznamy seedu k založení v pořadí seedu — jediné místo pravidla,
     * `plan()` i `provision()` čtou totéž.
     *
     * @return list<array<string, mixed>>
     */
    private function toCreate(ItemKindsRule $rule): array
    {
        $missing = $this->missingByCode();
        if ($missing === []) {
            return [];
        }
        $occupied = $rule === ItemKindsRule::ByType ? $this->occupiedTypes() : null;

        $entries = [];
        foreach ($this->seed()->entries() as $entry) {
            $code = $entry['system_code'];
            if (!isset($missing[$code])) {
                continue;
            }
            if ($occupied !== null) {
                if (isset($occupied[$entry['item_type']])) {
                    continue;
                }
                // Druh založený v tomto běhu typ obsadí pro další záznam seedu.
                $occupied[$entry['item_type']] = true;
            }
            // Kód, který je v seedu dvakrát, se zakládá jen jednou.
            unset($missing[$code]);
            $entries[] = $entry;
        }
        return $entries;
    }

    /**
     * Systémové kódy seedu, které nedrží žádný řádek — `system_code` ani
     * kódem, v jakémkoli stavu (i v archivu nebo v koši).
     *
     * @return array<string, true>
     */
    private function missingByCode(): array
    {
        $codes = $this->codes();
        if ($codes === []) {
            return [];
        }
        $existing = [];
        $rows = $this->db->fetchAll(
            'SELECT system_code, code FROM ' . self::TABLE . ' WHERE system_code IN %in OR code IN %in',
            $codes,
            $codes,
        );
        foreach ($rows as $row) {
            foreach (['system_code', 'code'] as $column) {
                if (($row[$column] ?? null) !== null && $row[$column] !== '') {
                    $existing[strtolower((string) $row[$column])] = true;
                }
            }
        }
        $missing = [];
        foreach ($codes as $code) {
            if (!isset($existing[strtolower($code)])) {
                $missing[$code] = true;
            }
        }
        return $missing;
    }

    /**
     * Typy položek, které mají druh mimo koš (archiv typ obsazuje).
     *
     * @return array<int, true>
     */
    private function occupiedTypes(): array
    {
        $types = [];
        $rows = $this->db->fetchAll(
            'SELECT DISTINCT item_type FROM ' . self::TABLE . ' WHERE docState != %i',
            self::DELETED,
        );
        foreach ($rows as $row) {
            if (($row['item_type'] ?? null) !== null) {
                $types[(int) $row['item_type']] = true;
            }
        }
        return $types;
    }

    private function seed(): ItemKindsSeed
    {
        return ItemKindsSeed::fromFile($this->seedFilePath);
    }
}
