<?php

declare(strict_types=1);

namespace Shipard\Module\Core\Exchange\Dataset;

use Shipard\Core\Module\ModuleClassRules;
use Shipard\Core\Module\ModuleDefinition;

/**
 * Pravidla deklarací `datasetSections` (#224 U3) jako čistá funkce nad
 * definicemi modulů — test je pouští nad skutečným stromem `modules/`. Tvar
 * deklarace hlídá `ModuleDefinition::fromArray`; tady:
 *  - id sekce je jedinečné napříč moduly a nekoliduje se sekcí jádra
 *    ({@see DatasetManifest::SECTIONS}) ani s vyhrazenou složkou sady,
 *  - třída leží v namespace svého modulu, existuje, implementuje
 *    {@see DatasetSection} a jde vytvořit bez argumentů ({@see ModuleClassRules}),
 *  - schéma formátu sekce ve verzi 1 v adresáři schémat existuje.
 */
final class DatasetSectionRules
{
    /** Složky sady, které sekcí být nesmí (`expected/` = očekávání evaluací). */
    public const array RESERVED = ['expected'];

    private function __construct()
    {
    }

    /**
     * @param list<ModuleDefinition> $definitions
     * @return list<string> porušení, anglicky; prázdné = v pořádku
     */
    public static function violations(array $definitions): array
    {
        $byId = [];
        foreach ($definitions as $definition) {
            $byId[$definition->id] = $definition;
        }
        ksort($byId, SORT_STRING);

        $violations = [];
        $owners = [];
        foreach ($byId as $moduleId => $definition) {
            foreach ($definition->datasetSections as $entry) {
                $id = $entry['id'];
                $where = "Module '{$moduleId}': datasetSections '{$id}'";

                if (in_array($id, DatasetManifest::SECTIONS, true)) {
                    $violations[] = "{$where} collides with a core section of the data set";
                } elseif (in_array($id, self::RESERVED, true)) {
                    $violations[] = "{$where} is a reserved folder of the data set";
                }
                if (isset($owners[$id])) {
                    $violations[] = "{$where} is already declared by module '{$owners[$id]}'";
                } else {
                    $owners[$id] = $moduleId;
                }

                $problem = ModuleClassRules::problemOf($moduleId, $entry['class'], DatasetSection::class);
                if ($problem !== null) {
                    $violations[] = "{$where} class '{$entry['class']}' {$problem}";
                    continue;
                }
                /** @var DatasetSection $section */
                $section = new $entry['class']();
                $schema = rtrim($section->schemasDir(), '/') . '/' . $section->formatId() . '.v1.json';
                if (!is_file($schema)) {
                    $violations[] = "{$where} has no schema file {$section->formatId()}.v1.json in {$section->schemasDir()}";
                }
            }
        }
        return $violations;
    }
}
