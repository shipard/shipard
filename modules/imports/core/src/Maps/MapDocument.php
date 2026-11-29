<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Maps;

use Shipard\Core\Document\ValidationResult;

/**
 * Mapa uložená z formuláře (#185 D33, task U3, U9): člověk volí politiku pro
 * hodnoty bez cíle a u politiky „výchozí cíl“ ten cíl — referenci
 * přirozeným klíčem do cílové tabulky mapy.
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
