<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Maps;

use Shipard\Core\Document\ValidationResult;

/**
 * Mapa uložená z formuláře (#185 D33, task U3, U9): člověk volí politiku pro
 * hodnoty bez cíle a u politiky „výchozí cíl“ ten cíl — referenci
 * přirozeným klíčem do cílové tabulky mapy. Politiku `skip` u mapy oblasti
 * plánu převodu formulář nemění: drží ji způsob oblasti (D67).
 */
class MapDocument extends MapsDocument
{
    public function validate(array &$data): ValidationResult
    {
        $result = new ValidationResult();
        $stored = $this->stored(MapStore::MAPS, $data);
        if ($stored === null) {
            $this->refuseInsert($result);
            return $result;
        }

        $policy = MapPolicy::tryFrom((string) self::effective($data, $stored, 'policy'));
        if ($policy === null) {
            $result->addError('policy', 'Vyber politiku mapy.', 'required');
            return $result;
        }
        // Mapu oblasti plánu vypíná a zapíná způsob oblasti (D67) — politika
        // `skip` by se jinak rozešla s tím, co o oblasti říká přehled.
        $storedPolicy = MapPolicy::tryFrom((string) $stored['policy']);
        if (($stored['area'] ?? null) !== null && $policy !== $storedPolicy) {
            if ($policy === MapPolicy::Skip) {
                $result->addError('policy', 'Mapu oblasti nejde vypnout politikou — zvol oblasti způsob „Nepřevádí se“.', 'area_mode');
                return $result;
            }
            if ($storedPolicy === MapPolicy::Skip) {
                $result->addError('policy', 'Oblast této mapy se nepřevádí — politiku vrátí změna způsobu oblasti.', 'area_mode');
                return $result;
            }
        }
        $target = self::effective($data, $stored, 'default_target');
        if ($target === null) {
            if ($policy === MapPolicy::DefaultTarget) {
                $result->addError('default_target', 'U politiky „Použít výchozí cíl“ je výchozí cíl povinný.', 'required');
            }
            return $result;
        }
        $this->checkTarget($result, 'default_target', (string) $stored['target_table'], $target);
        return $result;
    }

    public function beforeSave(array &$data, ?array $originalData = null): void
    {
        if ($originalData === null) {
            return;
        }
        $data['updated'] = self::now();
        if (array_key_exists('default_target', $data)) {
            $data['default_target'] = self::effective($data, $originalData, 'default_target');
        }
    }
}
