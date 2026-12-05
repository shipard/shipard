<?php

declare(strict_types=1);

namespace Shipard\Module\Base\Places;

use Shipard\Core\Database\DataSourceConnection;

/**
 * Idempotentní seed druhů míst (#169 D14): jeden druh na typ, se stejným
 * názvem jako typ a bez vlastní ikony (platí ikona typu).
 *
 * Druh se pozná podle `system_code` (= id typu). Existuje-li řádek se
 * stejným kódem v jakémkoli stavu — i v archivu nebo v koši — nic se
 * nedělá: uživatel si druh mohl přejmenovat nebo vyřadit a seed mu ho
 * nevrací ani nepřepisuje. Jinak INSERT rovnou ve stavu V pořádku.
 *
 * Volá se z DsUpgradeCommand; typy dostává už lokalizované v jazyce zdroje
 * dat (zkompilovaný cfgItem `base.places.types`). Vzor: UnitsProvisioner.
 * Co chybí, říká bez zápisu {@see plan()} — čte ho plnič výchozích dat
 * převodu.
 */
class PlaceKindsProvisioner
{
    public const TABLE = 'base_places_kinds';

    /**
     * @param array<string, array<string, mixed>> $types id typu → definice (`name` v jazyce zdroje dat)
     */
    public function __construct(
        private readonly DataSourceConnection $db,
        private readonly array $types,
    ) {
    }

    /**
     * Systémové kódy druhů, které by {@see provision()} založil — jen čte
     * (#185 D121: plnič `placeKinds` převodu). Stejné pravidlo jako zápis:
     * řádek se stejným `system_code` v jakémkoli stavu znamená, že druh je.
     *
     * @return list<string>
     */
    public function plan(): array
    {
        $missing = [];
        foreach ($this->codes() as $code) {
            if (!$this->exists($code)) {
                $missing[] = $code;
            }
        }
        return $missing;
    }

    /** @return array{kinds: array{created: int, existing: int}} */
    public function provision(): array
    {
        $created = 0;
        $existing = 0;

        foreach ($this->codes() as $code) {
            if ($this->exists($code)) {
                $existing++;
                continue;
            }

            $this->db->insertRow(self::TABLE, [
                'name'         => (string) ($this->types[$code]['name'] ?? $code),
                'type'         => $code,
                'icon'         => null,
                'system_code'  => $code,
                'docState'     => 40,
                'docStateMain' => 3,
            ]);
            $created++;
        }

        return ['kinds' => ['created' => $created, 'existing' => $existing]];
    }

    /**
     * Systémové kódy seedu — id typů s platnou definicí, v pořadí konfigurace.
     *
     * @return list<string>
     */
    private function codes(): array
    {
        $codes = [];
        foreach ($this->types as $typeId => $type) {
            $code = (string) $typeId;
            if ($code !== '' && is_array($type)) {
                $codes[] = $code;
            }
        }
        return $codes;
    }

    /** Druh se systémovým kódem už je — v jakémkoli stavu, i v archivu nebo v koši. */
    private function exists(string $code): bool
    {
        return $this->db->fetchRow('SELECT id FROM ' . self::TABLE . ' WHERE system_code = %s', $code) !== null;
    }
}
