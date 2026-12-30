<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas;

use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\I18n\ConfigLocalizer;
use Shipard\Core\Server\DataSourceModules;
use Shipard\Core\Utils\JsoncParser;
use Shipard\Module\Imports\Core\Areas\Preview\PlanPreview;
use Shipard\Module\Imports\Core\Areas\Records\RecordFormats;
use Shipard\Module\Imports\Core\Areas\Scope\AreaScope;
use Shipard\Module\Imports\Core\Connector\MapDefinition;

/**
 * Plán kroků převodu (#185 D66, task U1) — jediné čtení cfgItemu
 * `imports.core.conversionPlan`. Kroky jdou v pořadí `order`, každý má
 * oblasti; krok se odemkne, až jsou hotové kroky z `requires`.
 *
 * Tvar hlídá {@see fromArray()} (chybějící id, druh, tabulka), pravidla mezi
 * kroky a oblastmi {@see ConversionPlanRules}. Plán s porušeným pravidlem
 * se z konfigurace nenačte ({@see fromConfig()}).
 */
final readonly class ConversionPlan
{
    public const CFG_ITEM = 'imports.core.conversionPlan';
    /**
     * Kroky, které do plánu přidávají moduly (`importPlanSteps`, #185 D125).
     * Shodné s `ConfigCompiler::IMPORT_PLAN_STEPS_ITEM` — jádro je skládá
     * z aktivních modulů zdroje dat.
     */
    public const PLAN_STEPS_ITEM = 'core.imports.planSteps';
    /** Krok úvodního nastavení — hotový až se zvoleným prvním převáděným rokem. */
    public const STEP_SETUP = 'setup';
    /** Soubor plánu v doplňku — záloha bez zkompilované konfigurace. */
    private const FILE = __DIR__ . '/../../config/conversionPlan.jsonc';

    /** @var list<PlanStep> kroky v pořadí plánu */
    private array $steps;

    /** @param list<PlanStep> $steps */
    public function __construct(array $steps)
    {
        // Stabilní řazení: kroky se stejným `order` zůstávají v pořadí zápisu.
        $indexed = array_values($steps);
        $positions = array_keys($indexed);
        usort($positions, static fn (int $a, int $b): int => [$indexed[$a]->order, $a] <=> [$indexed[$b]->order, $b]);
        $this->steps = array_map(static fn (int $position): PlanStep => $indexed[$position], $positions);
    }

    public static function empty(): self
    {
        return new self([]);
    }

    /**
     * @param mixed $data obsah cfgItemu (`{steps: [...]}`)
     * @throws \InvalidArgumentException krok nebo oblast nemá platné id, druh, název nebo tabulku
     */
    public static function fromArray(mixed $data): self
    {
        $steps = [];
        foreach (is_array($data) && is_array($data['steps'] ?? null) ? $data['steps'] : [] as $raw) {
            if (!is_array($raw)) {
                throw new \InvalidArgumentException('Conversion plan: a step must be an object');
            }
            $module = is_string($raw['module'] ?? null) && $raw['module'] !== '' ? $raw['module'] : null;
            try {
                $steps[] = self::stepFromArray($raw, $module);
            } catch (\InvalidArgumentException $e) {
                // Chyba tvaru kroku z modulu jmenuje modul (D125).
                throw $module === null ? $e : new \InvalidArgumentException(
                    $e->getMessage() . " (a step of the module '{$module}')",
                    0,
                    $e,
                );
            }
        }
        return new self($steps);
    }

    /**
     * @param array<mixed> $raw krok, jak ho nese konfigurace
     * @throws \InvalidArgumentException
     */
    private static function stepFromArray(array $raw, ?string $module): PlanStep
    {
        $stepId = self::identifier($raw['id'] ?? null, 'step');
        $areas = [];
        foreach (is_array($raw['areas'] ?? null) ? $raw['areas'] : [] as $area) {
            if (!is_array($area)) {
                throw new \InvalidArgumentException("Conversion plan: an area of the step '{$stepId}' must be an object");
            }
            $areaId = self::identifier($area['id'] ?? null, 'area');
            $kind = $area['kind'] ?? PlanArea::KIND_TABLE;
            if (!is_string($kind) || !in_array($kind, PlanArea::KINDS, true)) {
                throw new \InvalidArgumentException("Conversion plan: area '{$areaId}' has an unknown kind");
            }
            $table = $area['table'] ?? null;
            $table = is_string($table) && $table !== '' ? $table : null;
            if ($kind !== PlanArea::KIND_SETTINGS && $table === null) {
                throw new \InvalidArgumentException("Conversion plan: area '{$areaId}' has no table");
            }
            $areas[] = new PlanArea(
                id: $areaId,
                name: self::name($area['name'] ?? null, $areaId),
                table: $table,
                step: $stepId,
                optional: ($area['optional'] ?? false) === true,
                requiresModules: self::strings($area['requiresModules'] ?? []),
                children: self::children($area['children'] ?? [], $areaId),
                decisions: self::decisions($area['decisions'] ?? null, $areaId),
                kind: $kind,
                parameters: self::parameters($area['parameters'] ?? [], $areaId),
                standard: self::fill($area['standard'] ?? null, $areaId),
                ensure: self::fills($area['ensure'] ?? [], $areaId),
                fromSource: ($area['fromSource'] ?? true) !== false,
                modeParameters: self::modeParameters($area['modeParameters'] ?? [], $areaId),
                preview: PlanPreview::fromArray($area['preview'] ?? null, $areaId),
                references: self::references($area['references'] ?? [], $areaId),
                format: self::format($area['format'] ?? null, $areaId),
                skipWhenNotConverted: self::references($area['skipWhenNotConverted'] ?? [], $areaId, 'skipWhenNotConverted'),
                treeColumn: self::treeColumn($area['treeColumn'] ?? null, $areaId),
                sourceMode: ($area['sourceMode'] ?? true) !== false,
                requiredReferences: self::references($area['requiredReferences'] ?? [], $areaId, 'requiredReferences'),
                scope: AreaScope::fromArray($area['scope'] ?? null, $areaId),
                proposeByPrefix: isset($area['proposeByPrefix']) ? PrefixRule::fromArray($area['proposeByPrefix'], $areaId) : null,
                proposeByColumn: isset($area['proposeByColumn']) ? ColumnRule::fromArray($area['proposeByColumn'], $areaId) : null,
                targetChoice: TargetChoice::fromArray($area['targetChoice'] ?? null, $areaId),
                emptyReferences: isset($area['emptyReferences']) ? EmptyReferences::fromArray($area['emptyReferences'], $areaId) : null,
                renameKey: ($area['renameKey'] ?? true) !== false,
                entryColumns: EntryColumns::fromArray($area['entryColumns'] ?? null, $areaId),
                warnMerge: MergeWarning::fromArray($area['warnMerge'] ?? null, $areaId),
                modeHint: self::modeHint($area['modeHint'] ?? null, $areaId),
                warnLostChildren: LostChildrenWarning::fromArray($area['warnLostChildren'] ?? null, $areaId),
                entryNoun: EntryNoun::fromArray($area['entryNoun'] ?? null, $areaId),
                chooseHint: ChooseHint::fromArray($area['chooseHint'] ?? null, $areaId),
            );
        }
        return new PlanStep(
            id: $stepId,
            name: self::name($raw['name'] ?? null, $stepId),
            order: (int) ($raw['order'] ?? 0),
            requires: self::strings($raw['requires'] ?? []),
            areas: $areas,
            module: $module,
        );
    }

    /**
     * Plán ze zkompilované konfigurace: kroky převodníku a za nimi kroky,
     * které přidaly aktivní moduly zdroje dat (`importPlanSteps`, D125) —
     * pravidla platí nad složeným plánem. Bez konfigurace (zdroj dat před
     * `ds-upgrade`, test) se čte soubor doplňku s anglickými názvy; kroky
     * modulů taková záloha nemá, proto ji produkční cesty nepoužívají.
     *
     * @throws \InvalidArgumentException krok nebo oblast nemá platný tvar
     * @throws \LogicException plán porušuje pravidla mezi kroky a oblastmi
     */
    public static function fromConfig(?ConfigRuntime $config): self
    {
        $data = $config?->cfgItem(self::CFG_ITEM)
            ?? ConfigLocalizer::localize(JsoncParser::parseFile(self::FILE), 'en');
        $steps = [];
        foreach (is_array($data) && is_array($data['steps'] ?? null) ? $data['steps'] : [] as $step) {
            // Vlastní krok převodníku modul nenese, ani kdyby ho soubor psal.
            if (is_array($step)) {
                unset($step['module']);
            }
            $steps[] = $step;
        }
        $added = $config?->cfgItem(self::PLAN_STEPS_ITEM);
        foreach (is_array($added) ? $added : [] as $step) {
            $steps[] = $step;
        }
        $plan = self::fromArray(['steps' => $steps]);
        // Formát oblasti záznamů se ověřuje proti registru zdroje dat (D126).
        $violations = ConversionPlanRules::structure($plan, RecordFormats::fromConfig($config));
        if ($violations !== []) {
            throw new \LogicException(implode('; ', $violations));
        }
        return $plan;
    }

    /**
     * Plán, jak ho vidí zdroj dat: bez oblastí, jejichž moduly nejsou
     * aktivní ({@see visibleFor()}).
     */
    public static function forDataSource(?ConfigRuntime $config, DataSourceConfig $dsConfig): self
    {
        return self::fromConfig($config)->visibleFor(self::activeModules($dsConfig->getDataSourceDir()));
    }

    /** @return list<PlanStep> */
    public function steps(): array
    {
        return $this->steps;
    }

    public function step(string $id): ?PlanStep
    {
        foreach ($this->steps as $step) {
            if ($step->id === $id) {
                return $step;
            }
        }
        return null;
    }

    /** @return list<PlanArea> oblasti všech kroků v pořadí plánu */
    public function areas(): array
    {
        $areas = [];
        foreach ($this->steps as $step) {
            foreach ($step->areas as $area) {
                $areas[] = $area;
            }
        }
        return $areas;
    }

    public function area(string $id): ?PlanArea
    {
        foreach ($this->areas() as $area) {
            if ($area->id === $id) {
                return $area;
            }
        }
        return null;
    }

    /**
     * Rozhodují o položkách mapy oblasti pravidla místo člověka
     * (`decisions` v plánu)? Položky takové mapy jdou jen číst.
     */
    public function hasDerivedDecisions(?string $areaId): bool
    {
        return $areaId !== null && $areaId !== '' && ($this->area($areaId)?->hasDerivedDecisions() ?? false);
    }

    /** Oblast, o jejíchž položkách rozhoduje první převáděný rok — nejvýš jedna. */
    public function firstYearArea(): ?PlanArea
    {
        foreach ($this->areas() as $area) {
            if ($area->decisions === PlanArea::DECISIONS_FIRST_YEAR) {
                return $area;
            }
        }
        return null;
    }

    /**
     * Klíče vrstvy C, které plán převádí oblastmi `settings` (D73) — jen ty
     * smí konektor navrhovat.
     *
     * @return list<string>
     */
    public function settingKeys(): array
    {
        $keys = [];
        foreach ($this->areas() as $area) {
            if ($area->isSettings()) {
                array_push($keys, ...$area->parameters);
            }
        }
        return array_values(array_unique($keys));
    }

    /** Krok, do kterého oblast patří. */
    public function stepOf(string $areaId): ?PlanStep
    {
        $area = $this->area($areaId);
        return $area === null ? null : $this->step($area->step);
    }

    /**
     * Kroky, které na kroku přímo nebo nepřímo závisí — v pořadí plánu.
     * Podle nich se rozhoduje, jestli jde oblast odemknout (U7).
     *
     * @return list<PlanStep>
     */
    public function dependentSteps(string $stepId): array
    {
        $dependent = [$stepId => true];
        do {
            $grown = false;
            foreach ($this->steps as $step) {
                if (isset($dependent[$step->id])) {
                    continue;
                }
                foreach ($step->requires as $required) {
                    if (isset($dependent[$required])) {
                        $dependent[$step->id] = true;
                        $grown = true;
                        break;
                    }
                }
            }
        } while ($grown);
        unset($dependent[$stepId]);

        return array_values(array_filter($this->steps, static fn (PlanStep $step): bool => isset($dependent[$step->id])));
    }

    /**
     * Plán bez oblastí, kterým chybí modul, a bez kroků, kterým žádná
     * oblast nezbyla (D66). Krok, který zmizel, už nikoho neblokuje —
     * z `requires` ostatních kroků se vypustí; stejně tak oblast, která
     * zmizela, z `references` ostatních oblastí (D104) a z jejich
     * `scope.with` (#225 D2); doplněk, jehož volba zmizela, je podklad.
     * Pravidlo `emptyReferences`, jehož oblast `unless` zmizela, platí vždy
     * (#225 D7).
     * Závislá tabulka,
     * které chybí modul, z oblasti zmizí i se sloupci náhledu nad ní a oblast
     * zůstává (D157, {@see PlanArea::withoutChildren()}).
     *
     * @param list<string>|null $activeModules aktivní moduly zdroje dat;
     *        `null` = nelze určit, plán zůstává celý
     */
    public function visibleFor(?array $activeModules): self
    {
        if ($activeModules === null) {
            return $this;
        }
        $kept = [];
        $keptAreas = [];
        foreach ($this->steps as $step) {
            $areas = [];
            foreach ($step->areas as $area) {
                if (array_diff($area->requiresModules, $activeModules) !== []) {
                    continue;
                }
                $hidden = [];
                foreach ($area->children as $child) {
                    if (array_diff($child->requiresModules, $activeModules) !== []) {
                        $hidden[] = $child->table;
                    }
                }
                $areas[] = $area->withoutChildren($hidden);
            }
            if ($areas !== []) {
                $kept[$step->id] = new PlanStep($step->id, $step->name, $step->order, $step->requires, $areas, $step->module);
                foreach ($areas as $area) {
                    $keptAreas[$area->id] = true;
                }
            }
        }
        $steps = [];
        foreach ($kept as $step) {
            $requires = array_values(array_filter($step->requires, static fn (string $id): bool => isset($kept[$id])));
            $areas = array_map(static function (PlanArea $area) use ($keptAreas): PlanArea {
                $references = array_values(array_filter($area->references, static fn (string $id): bool => isset($keptAreas[$id])));
                $area = $references === $area->references ? $area : $area->withReferences($references);
                // Oblast `unless`, kterou zdroj dat nemá, se nepřevádí nikdy (#225 D7).
                $unless = $area->emptyReferences?->unless;
                $area = $unless === null || isset($keptAreas[$unless]) ? $area : $area->withoutEmptyReferencesCondition();
                $with = array_values(array_filter($area->scope->with, static fn (string $id): bool => isset($keptAreas[$id])));
                $extraOf = $area->scope->extraOf !== null && isset($keptAreas[$area->scope->extraOf]) ? $area->scope->extraOf : null;
                return $with === $area->scope->with && $extraOf === $area->scope->extraOf
                    ? $area
                    : $area->withScope($area->scope->withExtraOf($extraOf, $with));
            }, $step->areas);
            $steps[] = new PlanStep($step->id, $step->name, $step->order, $requires, $areas, $step->module);
        }
        return new self($steps);
    }

    /**
     * Aktivní moduly zdroje dat — strom modulů se čte jednou za proces.
     * Čtou je i plniče výchozích dat ({@see Standard\StandardContext}).
     *
     * @return list<string>|null `null` = nelze určit
     */
    public static function activeModules(string $dsDir): ?array
    {
        /** @var array<string, list<string>|null> $known */
        static $known = [];
        if (!array_key_exists($dsDir, $known)) {
            $known[$dsDir] = (new DataSourceModules())->activeIds($dsDir);
        }
        return $known[$dsDir];
    }

    private static function identifier(mixed $value, string $what): string
    {
        if (!is_string($value) || preg_match(MapDefinition::ID_PATTERN, $value) !== 1 || strlen($value) > MapDefinition::ID_MAX_LENGTH) {
            $shown = is_string($value) ? $value : '';
            throw new \InvalidArgumentException("Conversion plan: {$what} id '{$shown}' must be an identifier of at most " . MapDefinition::ID_MAX_LENGTH . ' characters');
        }
        return $value;
    }

    /**
     * @return list<PlanChild>
     * @throws \InvalidArgumentException závislá tabulka nemá název nebo sloupec
     *         odkazu, nebo její `requiresModules` není seznam textů
     */
    private static function children(mixed $value, string $areaId): array
    {
        if ($value !== [] && (!is_array($value) || !array_is_list($value))) {
            throw new \InvalidArgumentException("Conversion plan: children of the area '{$areaId}' must be a list");
        }
        $children = [];
        foreach ($value as $child) {
            $table = is_array($child) ? ($child['table'] ?? null) : null;
            $foreignKey = is_array($child) ? ($child['foreignKey'] ?? null) : null;
            if (!is_string($table) || $table === '' || !is_string($foreignKey) || $foreignKey === '') {
                throw new \InvalidArgumentException("Conversion plan: a child of the area '{$areaId}' needs a table and a foreignKey");
            }
            $modules = $child['requiresModules'] ?? [];
            if (!is_array($modules) || !array_is_list($modules) || array_filter($modules, static fn (mixed $module): bool => !is_string($module)) !== []) {
                throw new \InvalidArgumentException("Conversion plan: requiresModules of the child table '{$table}' of the area '{$areaId}' must be a list of module ids");
            }
            $children[] = new PlanChild($table, $foreignKey, $modules);
        }
        return $children;
    }

    /**
     * @return list<string>
     * @throws \InvalidArgumentException `parameters` není seznam neprázdných textů
     */
    private static function parameters(mixed $value, string $areaId): array
    {
        if (!is_array($value) || !array_is_list($value)) {
            throw new \InvalidArgumentException("Conversion plan: parameters of the area '{$areaId}' must be a list");
        }
        foreach ($value as $key) {
            if (!is_string($key) || $key === '') {
                throw new \InvalidArgumentException("Conversion plan: parameters of the area '{$areaId}' must be non-empty strings");
            }
        }
        return $value;
    }

    /**
     * @return list<string>
     * @throws \InvalidArgumentException `references` není seznam neprázdných textů
     */
    private static function references(mixed $value, string $areaId, string $key = 'references'): array
    {
        if (!is_array($value) || !array_is_list($value)) {
            throw new \InvalidArgumentException("Conversion plan: {$key} of the area '{$areaId}' must be a list");
        }
        foreach ($value as $id) {
            if (!is_string($id) || $id === '') {
                throw new \InvalidArgumentException("Conversion plan: {$key} of the area '{$areaId}' must be non-empty strings");
            }
        }
        return $value;
    }

    /** @throws \InvalidArgumentException `format` není text */
    private static function format(mixed $value, string $areaId): ?string
    {
        if ($value === null) {
            return null;
        }
        if (!is_string($value) || $value === '') {
            throw new \InvalidArgumentException("Conversion plan: format of the area '{$areaId}' must be a non-empty string");
        }
        return $value;
    }

    /** @throws \InvalidArgumentException `treeColumn` není text */
    private static function treeColumn(mixed $value, string $areaId): ?string
    {
        if ($value === null) {
            return null;
        }
        if (!is_string($value) || $value === '') {
            throw new \InvalidArgumentException("Conversion plan: treeColumn of the area '{$areaId}' must be a non-empty string");
        }
        return $value;
    }

    /** @throws \InvalidArgumentException `standard` není text */
    private static function fill(mixed $value, string $areaId): ?string
    {
        if ($value === null) {
            return null;
        }
        if (!is_string($value) || $value === '') {
            throw new \InvalidArgumentException("Conversion plan: standard of the area '{$areaId}' must be a non-empty string");
        }
        return $value;
    }

    /**
     * @return list<string>
     * @throws \InvalidArgumentException `ensure` není seznam neprázdných textů
     */
    private static function fills(mixed $value, string $areaId): array
    {
        if (!is_array($value) || !array_is_list($value)) {
            throw new \InvalidArgumentException("Conversion plan: ensure of the area '{$areaId}' must be a list");
        }
        foreach ($value as $id) {
            if (!is_string($id) || $id === '') {
                throw new \InvalidArgumentException("Conversion plan: ensure of the area '{$areaId}' must be non-empty strings");
            }
        }
        return $value;
    }

    /**
     * @return array<string, array<string, string|int|bool>> způsob → klíč → hodnota
     * @throws \InvalidArgumentException `modeParameters` není objekt objektů se skalárními hodnotami
     */
    private static function modeParameters(mixed $value, string $areaId): array
    {
        if (!is_array($value) || ($value !== [] && array_is_list($value))) {
            throw new \InvalidArgumentException("Conversion plan: modeParameters of the area '{$areaId}' must be an object");
        }
        $modes = [];
        foreach ($value as $mode => $parameters) {
            if (!is_array($parameters) || $parameters === [] || array_is_list($parameters)) {
                throw new \InvalidArgumentException("Conversion plan: modeParameters of the area '{$areaId}' must name parameters for the mode '{$mode}'");
            }
            foreach ($parameters as $key => $parameter) {
                if (!is_string($parameter) && !is_int($parameter) && !is_bool($parameter)) {
                    throw new \InvalidArgumentException("Conversion plan: parameter '{$key}' of the area '{$areaId}' (mode '{$mode}') must be a text, a number or a boolean");
                }
                $modes[(string) $mode][(string) $key] = $parameter;
            }
        }
        return $modes;
    }

    /** @throws \InvalidArgumentException `decisions` není text */
    private static function decisions(mixed $value, string $areaId): ?string
    {
        if ($value === null) {
            return null;
        }
        if (!is_string($value) || $value === '') {
            throw new \InvalidArgumentException("Conversion plan: decisions of the area '{$areaId}' must be a non-empty string");
        }
        return $value;
    }

    /** Věta k volbě způsobu oblasti (`modeHint`) — neprázdný text, nebo nic. */
    private static function modeHint(mixed $value, string $areaId): ?string
    {
        if ($value === null) {
            return null;
        }
        if (!is_string($value) || trim($value) === '') {
            throw new \InvalidArgumentException("Conversion plan: area '{$areaId}': 'modeHint' must be a non-empty string");
        }
        return trim($value);
    }

    private static function name(mixed $value, string $id): string
    {
        return is_string($value) && $value !== '' ? $value : $id;
    }

    /** @return list<string> */
    private static function strings(mixed $value): array
    {
        return array_values(array_map(strval(...), array_filter(is_array($value) ? $value : [], is_string(...))));
    }
}
