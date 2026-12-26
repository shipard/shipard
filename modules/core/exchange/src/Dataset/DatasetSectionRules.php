<?php

declare(strict_types=1);

namespace Shipard\Module\Core\Exchange\Dataset;

use Shipard\Core\Module\ModuleClassRules;
use Shipard\Core\Module\ModuleDefinition;
use Shipard\Module\Core\Exchange\Dataset\E2e\DatasetWalkthrough;
use Shipard\Module\Core\Exchange\Dataset\E2e\Walkthrough;

/**
 * Pravidla deklarací `datasetSections` (#224 U3) jako čistá funkce nad
 * definicemi modulů — test je pouští nad skutečným stromem `modules/`. Tvar
 * deklarace hlídá `ModuleDefinition::fromArray`; tady:
 *  - id sekce je jedinečné napříč moduly a nekoliduje se sekcí jádra
 *    ({@see DatasetManifest::SECTIONS}) ani s vyhrazenou složkou sady,
 *  - třída leží v namespace svého modulu, existuje, implementuje
 *    {@see DatasetSection} a jde vytvořit bez argumentů ({@see ModuleClassRules}),
 *  - schéma formátu sekce ve verzi 1 v adresáři schémat existuje,
 *  - sekce, která nabízí průchod v prohlížeči ({@see DatasetWalkthrough},
 *    #224 U18), jmenuje scénář jménem souboru `*.spec.mjs` a ten v adresáři
 *    scénářů (`tests/e2e/`) existuje — existence jen s předaným adresářem.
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
     * @param ?string $e2eDir adresář scénářů průchodu (`<repo>/tests/e2e`); `null` = existence souboru se nehlídá
     * @return list<string> porušení, anglicky; prázdné = v pořádku
     */
    public static function violations(array $definitions, ?string $e2eDir = null): array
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
                if ($section instanceof DatasetWalkthrough) {
                    $spec = $section->specFile();
                    if (!Walkthrough::isValidSpec($spec)) {
                        $violations[] = "{$where} walkthrough spec '{$spec}' is not a *.spec.mjs file name";
                    } elseif ($e2eDir !== null && !is_file(rtrim($e2eDir, '/') . '/' . $spec)) {
                        $violations[] = "{$where} walkthrough spec '{$spec}' does not exist in {$e2eDir}";
                    }
                }
            }
        }
        return $violations;
    }
}
