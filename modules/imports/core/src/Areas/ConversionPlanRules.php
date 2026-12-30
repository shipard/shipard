<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas;

use Shipard\Core\Database\ColumnDefinition;
use Shipard\Core\Database\RecordLineage;
use Shipard\Core\Database\TableDefinition;
use Shipard\Core\Module\ModuleDefinition;
use Shipard\Core\Settings\LayerCParameters;
use Shipard\Core\Settings\LayerCParameterWriter;
use Shipard\Module\Imports\Core\Areas\Preview\PreviewColumn;
use Shipard\Module\Imports\Core\Areas\Preview\PreviewKinds;
use Shipard\Module\Imports\Core\Areas\Records\RecordFormats;
use Shipard\Module\Imports\Core\Areas\Standard\StandardFills;

/**
 * Pravidla plánu převodu (#185 D66, D67, task U1):
 *
 * - id kroků a oblastí jsou jedinečná — oblast je tím nejvýš v jednom kroku,
 * - `requires` míří jen na existující kroky a netvoří cyklus,
 * - cílová tabulka oblasti existuje, má přirozený klíč (`exchangeKey`)
 *   a umí nést původ záznamu (D70) — podle něj Převést páruje řádky,
 * - závislá tabulka (`children`, etapa 3b) je v oblasti nejvýš jednou,
 *   existuje, má Document třídu a původ záznamu a její `foreignKey` je
 *   sloupec s referencí na tabulku oblasti; její `requiresModules` (D157)
 *   jsou id modulů — kontroly tabulky běží nad plánem se všemi moduly,
 * - `decisions` má známou hodnotu a nese ho nejvýš jedna oblast — první
 *   převáděný rok je jeden,
 * - oblast `settings` (D73) má aspoň jeden parametr, každý je klíč vrstvy C
 *   ({@see LayerCParameters}), jeho modul je mezi `requiresModules` oblasti
 *   a v plánu je nejvýš jednou; nemá tabulku, závislé tabulky ani
 *   `decisions` a není volitelná. Oblast `table` parametry nemá,
 * - oblast `records` (D113) má tabulku hlavičky záznamu s původem záznamu
 *   (přirozený klíč nepotřebuje — páruje se podle původu) a formát pokynu
 *   z registru ({@see RecordFormats}); nemá závislé tabulky, `decisions`,
 *   plniče, parametry ani `modeParameters`, není volitelná a plní ji jen
 *   zdroj. `skipWhenNotConverted` i `requiredReferences` (D144) jsou
 *   podmnožiny `references` a oblast nesmí být v obou — odkaz na položku
 *   „nepřevádět“ buď záznam vyřadí, nebo je nález. Nad její tabulkou nesmí
 *   být jiná oblast — „zmizelé“ záznamy poznává podle původu druhu zdroje
 *   v celé tabulce. Jiná oblast `format`, `skipWhenNotConverted` ani
 *   `requiredReferences` nemá,
 * - výchozí data Shipardu (D84, D85): plnič v `standard` i `ensure` existuje
 *   ({@see StandardFills}), jeho modul je mezi `requiresModules` oblasti
 *   a oblast ho jmenuje nejvýš jednou; oblast `settings` plniče nemá,
 * - `fromSource: false` — oblast, kterou zdroj převodu neplní: jen oblast
 *   s tabulkou, bez závislých tabulek a bez `decisions` (obojí stojí na
 *   mapě). Její tabulka nemusí mít přirozený klíč ani původ záznamu,
 * - `sourceMode: false` (D137) — mapa bez způsobu „ze zdroje“: jen oblast
 *   s tabulkou, kterou zdroj plní (`fromSource: true`), a s vlastním
 *   plničem `standard` — bez výchozích dat by mapa neměla k čemu dodávat
 *   hodnoty navíc. Oblasti `settings` a `records` ho mít nesmějí,
 * - `modeParameters`: způsob je oblasti dostupný (`source` ne
 *   u `fromSource: false` ani `sourceMode: false`, `standard` jen
 *   s plničem, `skip` jen u volitelné),
 *   klíč je parametr vrstvy C, jeho modul je mezi `requiresModules`, hodnota
 *   projde validací Nastavení a klíč nepatří oblasti `settings` ani jiné
 *   oblasti — o parametru rozhoduje jedno místo plánu,
 * - náhled oblasti (`preview`, D99): druh je v registru ({@see PreviewKinds}),
 *   oblast `settings` má druh `parameters`, oblast `records` druh `records`
 *   a oblast s tabulkou jiný; sloupce
 *   má právě druh `table` — aspoň jeden, s jedinečným id, sloupce `count`
 *   a `list` s popiskem. Druh psaný pro jednu tabulku smí jen oblast nad ní.
 *   Sloupec cílové tabulky existuje (mimo `optional` — sloupec z rozšíření
 *   modulu), závislá tabulka sloupců `count` a `list` existuje a její
 *   `foreignKey` odkazuje na tabulku oblasti, sloupec `origin` chce tabulku
 *   s původem záznamu,
 * - odkazované oblasti (`references`, D104): id je oblast plánu, ne oblast
 *   sama, ne oblast `settings` a ne oblast `records` (ty nemají mapu),
 *   v seznamu nejvýš jednou; odkazovaná oblast
 *   je v kroku, na kterém krok oblasti stojí (`requires`, i tranzitivně),
 *   nebo dřív ve stejném kroku — pořadí oblastí v kroku je pořadí Převést
 *   vše. Oblast `settings` na nic neodkazuje,
 * - oblast se stromem (`treeColumn`, D123): jen oblast s tabulkou plněná
 *   ze zdroje (ne `settings`, ne `records`, ne `fromSource: false`, ne
 *   `sourceMode: false`);
 *   sloupec v tabulce oblasti existuje, má `reference` na **tutéž**
 *   tabulku, není přirozeným klíčem a je nullable (kořen stromu nadřazený
 *   záznam nemá). Je to jediný odkaz do vlastní oblasti — v `references`
 *   oblast sama sebe dál jmenovat nesmí,
 * - `proposeByColumn` (#225 D18) — návrh podle sloupce jen u oblasti
 *   s tabulkou a mapou; sloupec pravidla i sloupce `filled` musí tabulka mít.
 * - `warnMerge` (#225 D13) — upozornění na položky mapy mířící na jeden
 *   cíl jen u oblasti s tabulkou a mapou.
 * - `entryNoun`, `chooseHint` (#225 D21) — jméno rozhodovaného a věta
 *   záložky K výběru jen u oblasti s tabulkou a mapou.
 * - `warnLostChildren` (#225 D20) — upozornění na závislé záznamy, které
 *   se schválením „zmapovat“ nepřevedou: jen oblast s tabulkou, mapou
 *   a závislými tabulkami (`children`).
 * - `entryColumns` (#225 D10) — názvy sloupců položek mapy jen u oblasti
 *   s tabulkou a mapou,
 * - `renameKey: false` (#225 D12) — záznam oblasti nejde při řešení
 *   konfliktu klíče založit pod jiným klíčem: jen oblast s tabulkou
 *   a mapou (jiná pod klíčem nezakládá),
 * - role v rozsahu převodu (`scope`, #225 D2): `choice`, `always`
 *   a `extraOf` se vylučují; `extraOf` míří na jinou oblast plánu s `choice`
 *   a doplněk sám je `optional` — nevybraný doplněk nechává odkaz na sebe
 *   prázdný; `with` jmenuje existující oblasti, ne oblast samu a žádnou
 *   dvakrát; `description` smí mít jen volba a doplněk, `preselected` jen
 *   doplněk.
 *
 * Pravidla bez tabulek hlídá čtení plánu ({@see ConversionPlan::fromConfig()}),
 * všechna test nad cfgItemem a obnova map.
 */
final class ConversionPlanRules
{
    /**
     * Pravidla, která nepotřebují definice tabulek.
     *
     * @param RecordFormats|null $formats formáty záznamů registrované ve
     *        zdroji dat (`importRecordFormats`, D126); `null` = registr není
     *        k dispozici (zdroj dat před `ds-upgrade`, plán ze souboru)
     *        a id formátu oblasti záznamů se neověřuje
     * @return list<string> porušení, prázdné = v pořádku
     */
    public static function structure(ConversionPlan $plan, ?RecordFormats $formats = null): array
    {
        return self::namingModules(self::structureViolations($plan, $formats), $plan);
    }

    /**
     * Hláška o kroku, který do plánu přidal modul (`importPlanSteps`, D125),
     * nebo o jeho oblasti jmenuje modul — jedno místo pro všechna pravidla,
     * jednotlivé hlášky modul neznají.
     *
     * @param list<string> $violations
     * @return list<string>
     */
    private static function namingModules(array $violations, ConversionPlan $plan): array
    {
        $ofStep = [];
        $ofArea = [];
        foreach ($plan->steps() as $step) {
            if ($step->module === null) {
                continue;
            }
            $ofStep[$step->id][$step->module] = true;
            foreach ($step->areas as $area) {
                $ofArea[$area->id][$step->id][$step->module] = true;
            }
        }
        if ($ofStep === []) {
            return $violations;
        }
        return array_map(static function (string $violation) use ($ofStep, $ofArea): string {
            $notes = [];
            preg_match_all("/\\b(step|area) '([^']+)'/", $violation, $matches, PREG_SET_ORDER);
            foreach ($matches as [, $what, $id]) {
                foreach ($what === 'step' ? [$id => $ofStep[$id] ?? []] : ($ofArea[$id] ?? []) as $stepId => $modules) {
                    foreach (array_keys($modules) as $module) {
                        $notes["step '{$stepId}' of module '{$module}'"] = true;
                    }
                }
            }
            return $notes === [] ? $violation : $violation . ' (' . implode(', ', array_keys($notes)) . ')';
        }, $violations);
    }

    /** @return list<string> */
    private static function structureViolations(ConversionPlan $plan, ?RecordFormats $formats): array
    {
        $violations = [];
        $steps = [];
        $areas = [];
        $derived = null;
        $parameters = [];
        $modeParameters = [];
        $tables = [];
        foreach ($plan->areas() as $area) {
            if ($area->table !== null) {
                $tables[$area->table][] = $area;
            }
        }
        foreach ($plan->steps() as $step) {
            if (isset($steps[$step->id])) {
                $violations[] = "Conversion plan: step '{$step->id}' is defined twice";
            }
            $steps[$step->id] = $step;
            foreach ($step->areas as $area) {
                if (isset($areas[$area->id])) {
                    $violations[] = "Conversion plan: area '{$area->id}' is defined twice (steps '{$areas[$area->id]}' and '{$step->id}')";
                }
                $areas[$area->id] = $step->id;

                if ($area->isSettings()) {
                    array_push($violations, ...self::settingsViolations($area, $parameters));
                } elseif ($area->parameters !== []) {
                    $violations[] = "Conversion plan: area '{$area->id}' has parameters, but it is not a settings area";
                }
                if ($area->isRecords()) {
                    array_push($violations, ...self::recordsViolations($area, $tables[(string) $area->table] ?? [], $formats));
                } elseif ($area->format !== null || $area->skipWhenNotConverted !== []) {
                    $violations[] = "Conversion plan: area '{$area->id}' has format or skipWhenNotConverted, but it is not a records area";
                } elseif ($area->requiredReferences !== []) {
                    $violations[] = "Conversion plan: area '{$area->id}' has requiredReferences, but it is not a records area";
                }
                array_push($violations, ...self::emptyReferenceViolations($area, $plan));
                if ($area->proposeByPrefix !== null && ($area->kind !== PlanArea::KIND_TABLE || !$area->fromSource)) {
                    $violations[] = "Conversion plan: area '{$area->id}' has proposeByPrefix, but only a table area with a map proposes targets";
                }
                if ($area->proposeByColumn !== null && ($area->kind !== PlanArea::KIND_TABLE || !$area->fromSource)) {
                    $violations[] = "Conversion plan: area '{$area->id}' has proposeByColumn, but only a table area with a map proposes targets";
                }
                if ($area->targetChoice !== null && ($area->kind !== PlanArea::KIND_TABLE || !$area->fromSource)) {
                    $violations[] = "Conversion plan: area '{$area->id}' has targetChoice, but only a table area with a map has targets to choose";
                }
                if ($area->entryColumns !== null && ($area->kind !== PlanArea::KIND_TABLE || !$area->fromSource)) {
                    $violations[] = "Conversion plan: area '{$area->id}' has entryColumns, but only a table area with a map has map entries";
                }
                if ($area->warnMerge !== null && ($area->kind !== PlanArea::KIND_TABLE || !$area->fromSource)) {
                    $violations[] = "Conversion plan: area '{$area->id}' has warnMerge, but only a table area with a map has map entries";
                }
                if ($area->entryNoun !== null && ($area->kind !== PlanArea::KIND_TABLE || !$area->fromSource)) {
                    $violations[] = "Conversion plan: area '{$area->id}' has entryNoun, but only a table area with a map has map entries";
                }
                if ($area->chooseHint !== null && ($area->kind !== PlanArea::KIND_TABLE || !$area->fromSource)) {
                    $violations[] = "Conversion plan: area '{$area->id}' has chooseHint, but only a table area with a map has map entries";
                }
                if ($area->warnLostChildren !== null
                    && ($area->kind !== PlanArea::KIND_TABLE || !$area->fromSource || ($area->children === [] && $area->hiddenChildren === []))) {
                    $violations[] = "Conversion plan: area '{$area->id}' has warnLostChildren, but only a table area with a map and children has dependent records to lose";
                }
                if (!$area->renameKey && ($area->kind !== PlanArea::KIND_TABLE || !$area->fromSource)) {
                    $violations[] = "Conversion plan: area '{$area->id}' has renameKey: false, but only a table area with a map creates records under a key";
                }
                if ($area->treeColumn !== null && ($area->kind !== PlanArea::KIND_TABLE || !$area->allowsSourceMode())) {
                    $violations[] = "Conversion plan: area '{$area->id}' has treeColumn, but only a table area filled from the source may be a tree";
                }
                array_push($violations, ...self::standardViolations($area));
                array_push($violations, ...self::previewViolations($area));
                array_push($violations, ...self::scopeViolations($area, $plan));
                foreach ($area->modeParameters as $mode => $values) {
                    array_push($violations, ...self::modeParameterViolations($area, (string) $mode, $values, $modeParameters));
                }

                $children = [];
                foreach ($area->children as $child) {
                    if (isset($children[$child->table])) {
                        $violations[] = "Conversion plan: area '{$area->id}' names the child table '{$child->table}' twice";
                    }
                    $children[$child->table] = true;
                    if ($child->table === $area->table) {
                        $violations[] = "Conversion plan: area '{$area->id}' names its own table '{$child->table}' as a child";
                    }
                    foreach ($child->requiresModules as $module) {
                        if (preg_match(ModuleDefinition::ID_PATTERN, $module) !== 1) {
                            $violations[] = "Conversion plan: child table '{$child->table}' of the area '{$area->id}' requires '{$module}', which is not a module id";
                        }
                    }
                }
                if ($area->decisions !== null) {
                    if (!in_array($area->decisions, PlanArea::DECISIONS, true)) {
                        $violations[] = "Conversion plan: area '{$area->id}' has unknown decisions '{$area->decisions}'";
                    }
                    if ($derived !== null) {
                        $violations[] = "Conversion plan: decisions are derived in two areas ('{$derived}' and '{$area->id}') — at most one may have them";
                    }
                    $derived ??= $area->id;
                }
            }
        }

        foreach ($modeParameters as $key => $areaId) {
            if (isset($parameters[$key])) {
                $violations[] = "Conversion plan: parameter '{$key}' is set by the mode of the area '{$areaId}' and belongs to the settings area '{$parameters[$key]}' — one place decides a parameter";
            }
        }

        foreach ($plan->steps() as $step) {
            foreach ($step->requires as $required) {
                if (!isset($steps[$required])) {
                    $violations[] = "Conversion plan: step '{$step->id}' requires unknown step '{$required}'";
                }
            }
        }

        foreach (array_keys($steps) as $id) {
            if (self::reaches($id, $id, $steps)) {
                $violations[] = "Conversion plan: step '{$id}' requires itself through a cycle";
            }
        }

        foreach ($plan->steps() as $step) {
            foreach ($step->areas as $position => $area) {
                array_push($violations, ...self::referenceViolations($area, $position, $step, $plan, $steps));
            }
        }
        return $violations;
    }

    /**
     * Role oblasti v rozsahu převodu (#225 D2).
     *
     * @return list<string>
     */
    private static function scopeViolations(PlanArea $area, ConversionPlan $plan): array
    {
        $scope = $area->scope;
        $violations = [];
        if (((int) $scope->choice) + ((int) $scope->always) + ((int) $scope->isExtra()) > 1) {
            $violations[] = "Conversion plan: scope of the area '{$area->id}' may be only one of choice, always and extraOf";
        }
        if ($scope->extraOf !== null) {
            $target = $plan->area($scope->extraOf);
            if ($scope->extraOf === $area->id) {
                $violations[] = "Conversion plan: area '{$area->id}' is an extra of itself";
            } elseif ($target === null) {
                $violations[] = "Conversion plan: area '{$area->id}' is an extra of the unknown area '{$scope->extraOf}'";
            } elseif (!$target->scope->choice) {
                $violations[] = "Conversion plan: area '{$area->id}' is an extra of the area '{$scope->extraOf}', which is not a choice";
            }
            if (!$area->optional) {
                $violations[] = "Conversion plan: area '{$area->id}' is an extra of a choice, so it must be optional";
            }
        }
        if ($scope->description !== null && !$scope->isSelectable()) {
            $violations[] = "Conversion plan: area '{$area->id}' has scope.description, but it is neither a choice nor an extra";
        }
        if ($scope->preselected && !$scope->isExtra()) {
            $violations[] = "Conversion plan: area '{$area->id}' has scope.preselected, but it is not an extra of a choice";
        }
        $seen = [];
        foreach ($scope->with as $id) {
            if (isset($seen[$id])) {
                $violations[] = "Conversion plan: area '{$area->id}' names '{$id}' in scope.with twice";
                continue;
            }
            $seen[$id] = true;
            if ($id === $area->id) {
                $violations[] = "Conversion plan: area '{$area->id}' names itself in scope.with";
            } elseif ($plan->area($id) === null) {
                $violations[] = "Conversion plan: area '{$area->id}' names the unknown area '{$id}' in scope.with";
            }
        }
        return $violations;
    }

    /**
     * Odkazované oblasti (D104).
     *
     * @param int $position pořadí oblasti v kroku
     * @param array<string, PlanStep> $steps
     * @return list<string>
     */
    private static function referenceViolations(PlanArea $area, int $position, PlanStep $step, ConversionPlan $plan, array $steps): array
    {
        if ($area->references === []) {
            return [];
        }
        if ($area->isSettings()) {
            return ["Conversion plan: settings area '{$area->id}' must not have references"];
        }
        $violations = [];
        $seen = [];
        foreach ($area->references as $id) {
            if (isset($seen[$id])) {
                $violations[] = "Conversion plan: area '{$area->id}' names the referenced area '{$id}' twice";
                continue;
            }
            $seen[$id] = true;
            if ($id === $area->id) {
                $violations[] = "Conversion plan: area '{$area->id}' references itself";
                continue;
            }
            $target = $plan->area($id);
            if ($target === null) {
                $violations[] = "Conversion plan: area '{$area->id}' references unknown area '{$id}'";
            } elseif ($target->isSettings()) {
                $violations[] = "Conversion plan: area '{$area->id}' references the settings area '{$id}', which has no rows";
            } elseif ($target->isRecords()) {
                $violations[] = "Conversion plan: area '{$area->id}' references the records area '{$id}', which has no map";
            } elseif ($target->step === $step->id) {
                $targetPosition = array_search($target, $step->areas, true);
                if ($targetPosition === false || $targetPosition >= $position) {
                    $violations[] = "Conversion plan: area '{$area->id}' references the area '{$id}', which comes later in the same step";
                }
            } elseif (!self::reaches($step->id, $target->step, $steps)) {
                $violations[] = "Conversion plan: area '{$area->id}' references the area '{$id}' of the step '{$target->step}', which the step '{$step->id}' does not require";
            }
        }
        return $violations;
    }

    /**
     * Všechna pravidla včetně cílových tabulek.
     *
     * @param array<string, TableDefinition> $tables tabulky zdroje dat
     * @param list<string>|null $documentTables tabulky s registrovanou
     *        Document třídou; `null` = registrace nejsou po ruce a pravidlo
     *        se nehlídá (obnova map zná jen definice tabulek)
     * @param RecordFormats|null $formats formáty záznamů zdroje dat ({@see structure()})
     * @return list<string> porušení, prázdné = v pořádku
     */
    public static function violations(ConversionPlan $plan, array $tables, ?array $documentTables = null, ?RecordFormats $formats = null): array
    {
        $violations = self::structureViolations($plan, $formats);
        foreach ($plan->areas() as $area) {
            if ($area->table === null) {
                // Oblast `settings` tabulku nemá — hlídá ji structure().
                continue;
            }
            $table = $tables[$area->table] ?? null;
            if ($table === null) {
                $violations[] = "Conversion plan: area '{$area->id}' targets unknown table '{$area->table}'";
            } elseif (!$area->fromSource) {
                // Oblast bez mapy: Převést v ní nic nepáruje, klíč ani původ nepotřebuje.
            } elseif ($area->isRecords()) {
                // Záznamy se párují jen podle původu — přirozený klíč tabulka mít nemusí.
                if (!RecordLineage::has($area->table, $table)) {
                    $violations[] = "Conversion plan: table '{$area->table}' of the records area '{$area->id}' has no record lineage (source_kind + source_ref)";
                }
            } elseif ($table->exchangeKey === null || $table->exchangeKey === '') {
                $violations[] = "Conversion plan: target table '{$area->table}' of area '{$area->id}' has no exchangeKey";
            } elseif (!RecordLineage::has($area->table, $table)) {
                $violations[] = "Conversion plan: target table '{$area->table}' of area '{$area->id}' has no record lineage (source_kind + source_ref)";
            }
            foreach ($area->children as $child) {
                array_push($violations, ...self::childViolations($area, $child, $tables, $documentTables));
            }
            if ($table !== null) {
                array_push($violations, ...self::emptyReferenceColumnViolations($area, $table, $plan));
                array_push($violations, ...self::prefixViolations($area, $table));
                array_push($violations, ...self::columnRuleViolations($area, $table));
                array_push($violations, ...self::treeViolations($area, $table));
                array_push($violations, ...self::previewTableViolations($area, $table, $tables));
            }
        }
        return self::namingModules($violations, $plan);
    }

    /**
     * Odkaz, který smí zůstat prázdný (#225 D7): jen oblast s tabulkou
     * a mapou, `to` je podmnožina `references`, `unless` je jiná oblast
     * plánu a není mezi `to`.
     *
     * @return list<string>
     */
    private static function emptyReferenceViolations(PlanArea $area, ConversionPlan $plan): array
    {
        $rule = $area->emptyReferences;
        if ($rule === null) {
            return [];
        }
        $where = "Conversion plan: emptyReferences of the area '{$area->id}'";
        $violations = [];
        if ($area->kind !== PlanArea::KIND_TABLE || !$area->fromSource) {
            $violations[] = "{$where}: only a table area with a map has references that may stay empty";
        }
        foreach ($rule->to as $id) {
            if (!in_array($id, $area->references, true)) {
                $violations[] = "{$where}: '{$id}' is not among its references";
            }
        }
        if ($rule->unless !== null) {
            if ($rule->unless === $area->id || in_array($rule->unless, $rule->to, true)) {
                $violations[] = "{$where}: 'unless' must be another area than the area itself and the areas in 'to'";
            } elseif ($plan->area($rule->unless) === null) {
                $violations[] = "{$where}: 'unless' names the unknown area '{$rule->unless}'";
            }
        }
        return $violations;
    }

    /**
     * Sloupec, jehož odkaz smí zůstat prázdný (#225 D7), musí být nullable —
     * záznam vzniká bez něj. Hlídají se sloupce tabulky oblasti s referencí
     * na tabulku oblasti z `to`; závislý řádek bez odkazu se přeskakuje.
     *
     * @return list<string>
     */
    private static function emptyReferenceColumnViolations(PlanArea $area, TableDefinition $table, ConversionPlan $plan): array
    {
        $violations = [];
        foreach ($area->emptyReferences?->to ?? [] as $id) {
            $target = $plan->area($id)?->table;
            if ($target === null) {
                continue;
            }
            foreach ($table->columns as $column) {
                if ($column->reference === $target && !$column->nullable) {
                    $violations[] = "Conversion plan: emptyReferences of the area '{$area->id}': column '{$column->id}' of '{$area->table}' references '{$target}' and is not nullable";
                }
            }
        }
        return $violations;
    }

    /**
     * Návrh podle předpony klíče (#225 D5) proti definici tabulky oblasti:
     * sloupce podmínky `where` musí tabulka mít.
     *
     * @return list<string>
     */
    private static function prefixViolations(PlanArea $area, TableDefinition $table): array
    {
        $violations = [];
        foreach (array_keys($area->proposeByPrefix?->where ?? []) as $column) {
            if (self::column($table, (string) $column) === null) {
                $violations[] = "Conversion plan: proposeByPrefix of the area '{$area->id}': '{$column}' is not a column of '{$area->table}'";
            }
        }
        return $violations;
    }

    /**
     * Návrh podle sloupce (#225 D18) proti definici tabulky oblasti: sloupec
     * pravidla i sloupce `filled` musí tabulka mít.
     *
     * @return list<string>
     */
    private static function columnRuleViolations(PlanArea $area, TableDefinition $table): array
    {
        $rule = $area->proposeByColumn;
        $violations = [];
        foreach ($rule === null ? [] : [$rule->column, ...$rule->filled] as $column) {
            if (self::column($table, $column) === null) {
                $violations[] = "Conversion plan: proposeByColumn of the area '{$area->id}': '{$column}' is not a column of '{$area->table}'";
            }
        }
        return $violations;
    }

    /**
     * Sloupec stromu oblasti (D123) proti definici její tabulky.
     *
     * @return list<string>
     */
    private static function treeViolations(PlanArea $area, TableDefinition $table): array
    {
        if ($area->treeColumn === null) {
            return [];
        }
        $where = "Conversion plan: treeColumn '{$area->treeColumn}' of the area '{$area->id}'";
        $column = self::column($table, $area->treeColumn);
        if ($column === null) {
            return ["{$where} is not a column of '{$area->table}'"];
        }
        $violations = [];
        if ($column->reference !== $area->table) {
            $violations[] = $column->reference === null || $column->reference === ''
                ? "{$where} references no table — the parent of a row is a row of the same table"
                : "{$where} references '{$column->reference}', not the table '{$area->table}' of the area";
        }
        if ($table->exchangeKey === $area->treeColumn) {
            $violations[] = "{$where} is the natural key of '{$area->table}'";
        }
        if (!$column->nullable) {
            $violations[] = "{$where} is not nullable — the root of a tree has no parent";
        }
        return $violations;
    }

    /**
     * @param array<string, string> $parameters klíč → oblast, která ho už má (doplňuje se)
     * @return list<string>
     */
    private static function settingsViolations(PlanArea $area, array &$parameters): array
    {
        $violations = [];
        if ($area->parameters === []) {
            $violations[] = "Conversion plan: settings area '{$area->id}' has no parameters";
        }
        foreach ($area->parameters as $key) {
            $spec = LayerCParameters::SPECS[$key] ?? null;
            if ($spec === null) {
                $violations[] = "Conversion plan: parameter '{$key}' of the area '{$area->id}' is not a layer C parameter";
            } elseif (!in_array($spec['module'], $area->requiresModules, true)) {
                $violations[] = "Conversion plan: parameter '{$key}' of the area '{$area->id}' belongs to the module '{$spec['module']}', which the area does not require";
            }
            if (isset($parameters[$key])) {
                $violations[] = $parameters[$key] === $area->id
                    ? "Conversion plan: area '{$area->id}' names the parameter '{$key}' twice"
                    : "Conversion plan: parameter '{$key}' is in two areas ('{$parameters[$key]}' and '{$area->id}')";
            }
            $parameters[$key] = $area->id;
        }
        if ($area->table !== null) {
            $violations[] = "Conversion plan: settings area '{$area->id}' must not have a table";
        }
        if ($area->children !== []) {
            $violations[] = "Conversion plan: settings area '{$area->id}' must not have children";
        }
        if ($area->decisions !== null) {
            $violations[] = "Conversion plan: settings area '{$area->id}' must not have decisions";
        }
        if ($area->optional) {
            $violations[] = "Conversion plan: settings area '{$area->id}' must not be optional";
        }
        return $violations;
    }

    /**
     * Oblast záznamů (D113).
     *
     * @param list<PlanArea> $sameTable oblasti plánu nad tabulkou oblasti (včetně jí samé)
     * @return list<string>
     */
    private static function recordsViolations(PlanArea $area, array $sameTable, ?RecordFormats $formats): array
    {
        $violations = [];
        if ($area->table === null) {
            $violations[] = "Conversion plan: records area '{$area->id}' has no table";
        }
        if ($area->format === null) {
            $violations[] = "Conversion plan: records area '{$area->id}' has no format";
        } elseif ($formats !== null && !$formats->has($area->format)) {
            // Formát registruje modul (`importRecordFormats`) — ve zdroji dat chybí.
            $violations[] = "Conversion plan: records area '{$area->id}' has unknown format '{$area->format}'";
        }
        foreach ([
            'children' => $area->children !== [],
            'decisions' => $area->decisions !== null,
            'standard fills' => $area->standard !== null || $area->ensure !== [],
            'modeParameters' => $area->modeParameters !== [],
            'fromSource: false' => !$area->fromSource,
            'sourceMode: false' => !$area->sourceMode,
        ] as $what => $present) {
            if ($present) {
                $violations[] = "Conversion plan: records area '{$area->id}' must not have {$what}";
            }
        }
        if ($area->optional) {
            $violations[] = "Conversion plan: records area '{$area->id}' must not be optional";
        }
        $seen = [];
        foreach ($area->skipWhenNotConverted as $id) {
            if (isset($seen[$id])) {
                $violations[] = "Conversion plan: records area '{$area->id}' names '{$id}' in skipWhenNotConverted twice";
                continue;
            }
            $seen[$id] = true;
            if (!in_array($id, $area->references, true)) {
                $violations[] = "Conversion plan: records area '{$area->id}' names '{$id}' in skipWhenNotConverted, but not in references";
            }
        }
        $required = [];
        foreach ($area->requiredReferences as $id) {
            if (isset($required[$id])) {
                $violations[] = "Conversion plan: records area '{$area->id}' names '{$id}' in requiredReferences twice";
                continue;
            }
            $required[$id] = true;
            if (!in_array($id, $area->references, true)) {
                $violations[] = "Conversion plan: records area '{$area->id}' names '{$id}' in requiredReferences, but not in references";
            }
            if (isset($seen[$id])) {
                $violations[] = "Conversion plan: records area '{$area->id}' names '{$id}' in both skipWhenNotConverted and requiredReferences";
            }
        }
        foreach ($sameTable as $other) {
            if ($other->id !== $area->id) {
                $violations[] = "Conversion plan: table '{$area->table}' of the records area '{$area->id}' is also the table of the area '{$other->id}'";
            }
        }
        return $violations;
    }

    /**
     * Plniče výchozích dat a oblast bez zdroje (D84, D85).
     *
     * @return list<string>
     */
    private static function standardViolations(PlanArea $area): array
    {
        $violations = [];
        $fills = array_merge($area->standard !== null ? [$area->standard] : [], $area->ensure);
        if ($area->isSettings()) {
            if ($fills !== []) {
                $violations[] = "Conversion plan: settings area '{$area->id}' must not have standard fills";
            }
            if (!$area->fromSource) {
                $violations[] = "Conversion plan: settings area '{$area->id}' must not have fromSource: false";
            }
            if (!$area->sourceMode) {
                $violations[] = "Conversion plan: settings area '{$area->id}' must not have sourceMode: false";
            }
            if ($area->modeParameters !== []) {
                $violations[] = "Conversion plan: settings area '{$area->id}' must not have modeParameters";
            }
            return $violations;
        }
        if ($area->isRecords()) {
            // Hlásí recordsViolations().
            return [];
        }

        $seen = [];
        foreach ($fills as $id) {
            if (isset($seen[$id])) {
                $violations[] = "Conversion plan: area '{$area->id}' names the standard fill '{$id}' twice";
                continue;
            }
            $seen[$id] = true;
            $module = StandardFills::MODULES[$id] ?? null;
            if (!in_array($id, StandardFills::IDS, true) || $module === null) {
                $violations[] = "Conversion plan: area '{$area->id}' names unknown standard fill '{$id}'";
            } elseif (!in_array($module, $area->requiresModules, true)) {
                $violations[] = "Conversion plan: standard fill '{$id}' of the area '{$area->id}' needs the module '{$module}', which the area does not require";
            }
        }
        if (!$area->sourceMode) {
            // Mapa bez způsobu „ze zdroje“ (D137): hodnoty navíc k výchozím datům.
            if (!$area->fromSource) {
                $violations[] = "Conversion plan: area '{$area->id}' has sourceMode: false, but it is not filled from the source at all (fromSource: false)";
            }
            if ($area->standard === null) {
                $violations[] = "Conversion plan: area '{$area->id}' has sourceMode: false, so it needs a standard fill";
            }
        }
        if (!$area->fromSource) {
            if ($area->children !== []) {
                $violations[] = "Conversion plan: area '{$area->id}' is not filled from the source, so it must not have children";
            }
            if ($area->decisions !== null) {
                $violations[] = "Conversion plan: area '{$area->id}' is not filled from the source, so it must not have decisions";
            }
        }
        return $violations;
    }

    /**
     * Náhled oblasti (D99) — pravidla, která nepotřebují definice tabulek.
     *
     * @return list<string>
     */
    private static function previewViolations(PlanArea $area): array
    {
        $preview = $area->preview;
        if ($preview === null) {
            return [];
        }
        if (!in_array($preview->kind, PreviewKinds::IDS, true)) {
            return ["Conversion plan: area '{$area->id}' has an unknown preview kind '{$preview->kind}'"];
        }
        $violations = [];
        if ($area->isSettings() !== ($preview->kind === PreviewKinds::PARAMETERS)) {
            $violations[] = $area->isSettings()
                ? "Conversion plan: settings area '{$area->id}' may only have the preview kind '" . PreviewKinds::PARAMETERS . "'"
                : "Conversion plan: preview kind '{$preview->kind}' of the area '{$area->id}' is for settings areas only";
        }
        if ($area->isRecords() !== ($preview->kind === PreviewKinds::RECORDS)) {
            $violations[] = $area->isRecords()
                ? "Conversion plan: records area '{$area->id}' may only have the preview kind '" . PreviewKinds::RECORDS . "'"
                : "Conversion plan: preview kind '{$preview->kind}' of the area '{$area->id}' is for records areas only";
        }
        $forTable = PreviewKinds::TABLES[$preview->kind] ?? null;
        if ($forTable !== null && $forTable !== $area->table) {
            $violations[] = "Conversion plan: preview kind '{$preview->kind}' of the area '{$area->id}' is written for the table '{$forTable}'";
        }
        if ($preview->viewer !== null && $area->isSettings()) {
            $violations[] = "Conversion plan: preview of the settings area '{$area->id}' must not name a viewer";
        }
        if ($preview->kind !== PreviewKinds::TABLE) {
            if ($preview->columns !== []) {
                $violations[] = "Conversion plan: preview kind '{$preview->kind}' of the area '{$area->id}' must not have columns";
            }
            return $violations;
        }
        if ($preview->columns === []) {
            $violations[] = "Conversion plan: table preview of the area '{$area->id}' has no columns";
        }
        $ids = [];
        foreach ($preview->columns as $column) {
            if (isset($ids[$column->id()])) {
                $violations[] = "Conversion plan: table preview of the area '{$area->id}' has the column '{$column->id()}' twice";
            }
            $ids[$column->id()] = true;
            if ($column->label === null && in_array($column->kind, [PreviewColumn::KIND_COUNT, PreviewColumn::KIND_LIST], true)) {
                $violations[] = "Conversion plan: preview column '{$column->id()}' of the area '{$area->id}' needs a label";
            }
        }
        return $violations;
    }

    /**
     * Sloupce náhledu druhu `table` proti definicím tabulek (D99).
     *
     * @param array<string, TableDefinition> $tables
     * @return list<string>
     */
    private static function previewTableViolations(PlanArea $area, TableDefinition $table, array $tables): array
    {
        $violations = [];
        foreach ($area->preview?->columns ?? [] as $column) {
            if ($column->kind === PreviewColumn::KIND_ORIGIN) {
                if (!RecordLineage::has((string) $area->table, $table)) {
                    $violations[] = "Conversion plan: preview of the area '{$area->id}' has an origin column, but the table '{$area->table}' has no record lineage";
                }
                continue;
            }
            if ($column->kind === PreviewColumn::KIND_COLUMN) {
                foreach (array_filter([$column->column, $column->fallback]) as $name) {
                    // Sloupec `optional` přidává rozšíření modulu — v definici tabulky být nemusí.
                    if (self::column($table, $name) === null && !($column->optional && $name === $column->column)) {
                        $violations[] = "Conversion plan: preview of the area '{$area->id}' names the column '{$name}', which the table '{$area->table}' does not have";
                    }
                }
                continue;
            }
            $child = $tables[(string) $column->table] ?? null;
            if ($child === null) {
                $violations[] = "Conversion plan: preview of the area '{$area->id}' names unknown table '{$column->table}'";
                continue;
            }
            $foreignKey = self::column($child, (string) $column->foreignKey);
            if ($foreignKey === null) {
                $violations[] = "Conversion plan: table '{$column->table}' in the preview of the area '{$area->id}' has no column '{$column->foreignKey}'";
            } elseif ($foreignKey->reference !== $area->table) {
                $violations[] = "Conversion plan: column '{$column->foreignKey}' of the table '{$column->table}' does not reference '{$area->table}', the table of area '{$area->id}'";
            }
            if ($column->kind === PreviewColumn::KIND_LIST && self::column($child, (string) $column->column) === null) {
                $violations[] = "Conversion plan: table '{$column->table}' in the preview of the area '{$area->id}' has no column '{$column->column}'";
            }
        }
        return $violations;
    }

    private static function column(TableDefinition $table, string $id): ?ColumnDefinition
    {
        foreach ($table->columns as $column) {
            if ($column->id === $id) {
                return $column;
            }
        }
        return null;
    }

    /**
     * @param array<string, string|int|bool> $values klíč → hodnota
     * @param array<string, string> $owners klíč → oblast, která ho způsobem nastavuje (doplňuje se)
     * @return list<string>
     */
    private static function modeParameterViolations(PlanArea $area, string $mode, array $values, array &$owners): array
    {
        if ($area->isSettings() || $area->isRecords()) {
            // Hlásí standardViolations() a recordsViolations().
            return [];
        }
        $violations = [];
        $allowed = match (AreaMode::tryFrom($mode)) {
            AreaMode::Source => $area->allowsSourceMode(),
            AreaMode::Manual => true,
            AreaMode::Skip => $area->optional,
            AreaMode::Standard => $area->standard !== null,
            // „Nerozhodnuto“ není způsob, ve kterém by Převést něco nastavoval.
            AreaMode::Undecided, null => null,
        };
        if ($allowed === null) {
            $violations[] = "Conversion plan: area '{$area->id}' has modeParameters for the unknown mode '{$mode}'";
        } elseif (!$allowed) {
            $violations[] = "Conversion plan: area '{$area->id}' has modeParameters for the mode '{$mode}', which it cannot have";
        }
        foreach ($values as $key => $value) {
            $spec = LayerCParameters::SPECS[$key] ?? null;
            if ($spec === null) {
                $violations[] = "Conversion plan: mode parameter '{$key}' of the area '{$area->id}' is not a layer C parameter";
                continue;
            }
            if (!in_array($spec['module'], $area->requiresModules, true)) {
                $violations[] = "Conversion plan: mode parameter '{$key}' of the area '{$area->id}' belongs to the module '{$spec['module']}', which the area does not require";
            }
            try {
                LayerCParameterWriter::normalize($key, $value);
            } catch (\InvalidArgumentException $e) {
                $violations[] = "Conversion plan: mode parameter '{$key}' of the area '{$area->id}' (mode '{$mode}') has an invalid value — {$e->getMessage()}";
            }
            if (isset($owners[$key]) && $owners[$key] !== $area->id) {
                $violations[] = "Conversion plan: mode parameter '{$key}' is set by two areas ('{$owners[$key]}' and '{$area->id}')";
            }
            $owners[$key] ??= $area->id;
        }
        return $violations;
    }

    /**
     * @param array<string, TableDefinition> $tables
     * @param list<string>|null $documentTables
     * @return list<string>
     */
    private static function childViolations(PlanArea $area, PlanChild $child, array $tables, ?array $documentTables): array
    {
        $table = $tables[$child->table] ?? null;
        if ($table === null) {
            return ["Conversion plan: area '{$area->id}' names unknown child table '{$child->table}'"];
        }
        $violations = [];
        if (!RecordLineage::has($child->table, $table)) {
            $violations[] = "Conversion plan: child table '{$child->table}' of area '{$area->id}' has no record lineage (source_kind + source_ref)";
        }
        if ($documentTables !== null && !in_array($child->table, $documentTables, true)) {
            $violations[] = "Conversion plan: child table '{$child->table}' of area '{$area->id}' has no Document class";
        }
        $reference = null;
        $found = false;
        foreach ($table->columns as $column) {
            if ($column->id === $child->foreignKey) {
                $found = true;
                $reference = $column->reference;
            }
        }
        if (!$found) {
            $violations[] = "Conversion plan: child table '{$child->table}' of area '{$area->id}' has no column '{$child->foreignKey}'";
        } elseif ($reference !== $area->table) {
            $violations[] = "Conversion plan: column '{$child->foreignKey}' of child table '{$child->table}' does not reference '{$area->table}', the table of area '{$area->id}'";
        }
        return $violations;
    }

    /**
     * Stojí krok `$start` — přímo nebo přes další kroky — na kroku `$wanted`?
     *
     * @param array<string, PlanStep> $steps
     */
    private static function reaches(string $start, string $wanted, array $steps): bool
    {
        $seen = [];
        $queue = ($steps[$start] ?? null)?->requires ?? [];
        while ($queue !== []) {
            $id = array_shift($queue);
            if ($id === $wanted) {
                return true;
            }
            if (isset($seen[$id]) || !isset($steps[$id])) {
                continue;
            }
            $seen[$id] = true;
            foreach ($steps[$id]->requires as $required) {
                $queue[] = $required;
            }
        }
        return false;
    }
}
