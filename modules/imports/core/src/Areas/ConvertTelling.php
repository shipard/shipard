<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas;

use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Database\TableDefinition;
use Shipard\Core\Document\ValidationError;
use Shipard\Module\Imports\Core\Areas\Records\RecordsRead;
use Shipard\Module\Imports\Core\Areas\Standard\StandardMissing;
use Shipard\Module\Imports\Core\Texts;

/**
 * Výsledek a plán akce Převést slovy (#185 task U5) — jedny texty pro akci
 * záznamu i příkaz `import-convert`. Texty jsou v katalogu
 * `imports.core.texts`.
 */
final class ConvertTelling
{
    /** Kolik nálezů se vypíše do zprávy akce; zbytek zastoupí výpustka. */
    public const FINDINGS_SHOWN = 5;
    /** Kolik klíčů chybějících výchozích řádků se vypíše; zbytek zastoupí počet. */
    public const KEYS_SHOWN = 20;

    /**
     * Plán převodu: co se v cíli změní.
     *
     * @param bool $settings plán oblasti `settings` — parametry místo záznamů
     *        (u výsledku převodu to říká jeho oblast)
     */
    public static function plan(?ConfigRuntime $config, AreaDiff|AreaConvertResult $plan, bool $settings = false): string
    {
        if ($settings || ($plan instanceof AreaConvertResult && $plan->area->isSettings())) {
            return Texts::t($config, 'convert.settingsPlan', 'parameters to set: {set}', ['set' => $plan->count(AreaDiffGroup::Create)]);
        }
        if ($plan instanceof AreaConvertResult && $plan->standardRows + $plan->parametersSet > 0) {
            return self::withStandard(
                $config,
                $plan->operations() === $plan->standardRows + $plan->parametersSet ? null : self::mapPlan($config, $plan),
                $plan->standardRows,
                $plan->parametersSet,
            );
        }
        return self::mapPlan($config, $plan);
    }

    /**
     * Plán převodu oblasti ze stavu plánu: zápisy podle mapy, výchozí řádky
     * k doplnění a parametry způsobu k nastavení (D84).
     */
    public static function planOfArea(?ConfigRuntime $config, AreaStatus $area, string $language = 'en'): string
    {
        if ($area->records !== null) {
            return self::recordsPlan($config, $area->records, $language);
        }
        if ($area->area->isSettings() && $area->diff !== null) {
            return self::plan($config, $area->diff, true);
        }
        return self::withStandard(
            $config,
            $area->diff === null || ($area->diff->operations() === 0 && $area->standard !== null && $area->standard->operations() > 0)
                ? null
                : self::mapPlan($config, $area->diff),
            $area->standard?->missingRows() ?? 0,
            count($area->standard?->parametersToSet() ?? []),
        );
    }

    /**
     * Co čeká oblast záznamů: skupiny záznamů zdroje s počty, kolik jich
     * čeká na převod a kolik má nález z posledního běhu.
     */
    public static function recordsPlan(?ConfigRuntime $config, RecordsRead $records, string $language = 'en'): string
    {
        $groups = [];
        foreach ($records->groups as $group) {
            if ($group->convertible) {
                $groups[] = $group->nameIn($language) . ' ' . $group->count;
            }
        }
        return Texts::t($config, 'records.plan', '{groups} — to convert {toConvert}, with findings {findings}', [
            'groups' => $groups === [] ? '0' : implode(', ', $groups),
            'toConvert' => $records->toConvert(),
            'findings' => $records->findings(),
        ]);
    }

    /** Plán podle mapy s připojenými výchozími řádky a parametry způsobu. */
    private static function withStandard(?ConfigRuntime $config, ?string $mapPlan, int $rows, int $parameters): string
    {
        $parts = $mapPlan === null ? [] : [$mapPlan];
        if ($rows > 0) {
            $parts[] = Texts::t($config, 'convert.standardPlan', 'default rows to add: {rows}', ['rows' => $rows]);
        }
        if ($parameters > 0) {
            $parts[] = Texts::t($config, 'convert.settingsPlan', 'parameters to set: {set}', ['set' => $parameters]);
        }
        return implode('; ', $parts);
    }

    private static function mapPlan(?ConfigRuntime $config, AreaDiff|AreaConvertResult $plan): string
    {
        $text = Texts::t($config, 'convert.plan', 'create {create}, update {update}, archive {archive}, restore {restore}', [
            'create' => $plan->count(AreaDiffGroup::Create),
            'update' => $plan->count(AreaDiffGroup::Update),
            'archive' => $plan->count(AreaDiffGroup::Archive),
            'restore' => $plan->count(AreaDiffGroup::Restore),
        ]);
        $childCreate = $plan->count(AreaDiffGroup::ChildCreate);
        $childUpdate = $plan->count(AreaDiffGroup::ChildUpdate);
        return $childCreate + $childUpdate === 0
            ? $text
            : $text . '; ' . Texts::t($config, 'convert.planChildren', 'dependent records: create {create}, update {update}', [
                'create' => $childCreate,
                'update' => $childUpdate,
            ]);
    }

    /**
     * Položka plánu jménem, pod kterým ji člověk najde v mapě: popisek
     * a klíč zdroje. Klíč v cíli se přidává, jen když se od klíče zdroje
     * liší — cíl ho přiděluje jinak než zdroj.
     *
     * @param bool $targetKey `false` = klíč v cíli nikdy (nadřazená položka závislého řádku)
     */
    public static function itemName(?ConfigRuntime $config, AreaDiffItem $item, bool $targetKey = true): string
    {
        // Popisek jde poslední: text od konektoru nesmí být čten jako parametr.
        $params = ['sourceKey' => $item->sourceKey, 'label' => $item->label !== '' ? $item->label : $item->sourceKey];
        return $targetKey && $item->key !== null && $item->key !== '' && $item->key !== $item->sourceKey
            ? Texts::t($config, 'convert.itemNameKey', '“{label}” (source {sourceKey}, target key {key})', ['key' => $item->key] + $params)
            : Texts::t($config, 'convert.itemName', '“{label}” (source {sourceKey})', $params);
    }

    /**
     * Zápis položky plánu, který cíl odmítl — celá oblast se vrátila.
     * Závislý řádek jmenuje svůj klíč a nadřazenou položku.
     *
     * @param string $problems proč to nejde ({@see problems()}, nebo důvod převodníku)
     */
    public static function writeFailed(?ConfigRuntime $config, AreaDiffItem $item, string $problems): string
    {
        if ($item->group->isChild()) {
            $params = ['key' => (string) $item->childKey, 'item' => self::itemName($config, $item, targetKey: false), 'problems' => $problems];
            return $item->group === AreaDiffGroup::ChildUpdate
                ? Texts::t($config, 'convert.invalidChildUpdate', 'The dependent record {key} of the entry {item} cannot be updated: {problems}', $params)
                : Texts::t($config, 'convert.invalidChildCreate', 'The dependent record {key} of the entry {item} cannot be created: {problems}', $params);
        }
        $params = ['item' => self::itemName($config, $item), 'problems' => $problems];
        return match ($item->group) {
            AreaDiffGroup::Update => Texts::t($config, 'convert.invalidUpdate', 'The entry {item} cannot be updated: {problems}', $params),
            AreaDiffGroup::Archive => Texts::t($config, 'convert.invalidArchive', 'The entry {item} cannot be archived: {problems}', $params),
            AreaDiffGroup::Restore => Texts::t($config, 'convert.invalidRestore', 'The entry {item} cannot be restored: {problems}', $params),
            default => Texts::t($config, 'create.invalid', 'The entry {item} cannot be created: {problems}', $params),
        };
    }

    /**
     * Položka plánu, která se po zápisu od zdroje stále liší — dokument
     * cíle hodnotu při uložení přepsal.
     *
     * @param array<string, TableDefinition> $tables tabulky zdroje dat
     * @param string $table tabulka oblasti (sloupce položky); závislý řádek
     *        nese tabulku sám
     */
    public static function unsettled(?ConfigRuntime $config, AreaDiffItem $item, array $tables, string $table): string
    {
        $columnsOf = (string) ($item->childTable ?? $table);
        $columns = implode(', ', array_map(
            static fn (string $column): string => self::columnName($tables, $columnsOf, $column),
            array_map('strval', array_keys($item->values)),
        )) ?: $item->group->value;
        return $item->group->isChild()
            ? Texts::t(
                $config,
                'convert.childUnsettled',
                'The dependent record {key} of the entry {item} still differs from the source after the conversion ({columns}) — the connector has to give the values in the form the data source stores.',
                ['key' => (string) $item->childKey, 'item' => self::itemName($config, $item, targetKey: false), 'columns' => $columns],
            )
            : Texts::t(
                $config,
                'convert.unsettled',
                'The entry {item} still differs from the source after the conversion ({columns}) — the connector has to give the values in the form the data source stores.',
                ['item' => self::itemName($config, $item), 'columns' => $columns],
            );
    }

    /**
     * Chyby validace dokumentu cíle jedním textem: `<název sloupce>:
     * <hláška>`. Chyba bez sloupce (celého formuláře) jde jen hláškou;
     * sloupec, který definice tabulky nezná (řádek sub-tabulky, virtuální
     * pole), zůstává svým id.
     *
     * @param iterable<ValidationError> $errors
     * @param array<string, TableDefinition> $tables tabulky zdroje dat
     */
    public static function problems(iterable $errors, array $tables, string $table): string
    {
        $problems = [];
        foreach ($errors as $error) {
            $problems[] = $error->column === '' || $error->column === ValidationError::FIELD_FORM
                ? $error->message
                : self::columnName($tables, $table, $error->column) . ': ' . $error->message;
        }
        return implode('; ', $problems);
    }

    /**
     * Nález jedním řádkem výpisu (zpráva akce i příkaz). Nález, jehož
     * zpráva položku jmenuje sama, jde bez předřazeného klíče zdroje —
     * výpis se nesmí zdvojit.
     */
    public static function findingLine(AreaConvertFinding $finding): string
    {
        return $finding->namesItem() ? $finding->message : $finding->sourceKey . ': ' . $finding->message;
    }

    /** Proč schválené „založit“ nejde provést — text konektoru. */
    public static function blocked(?ConfigRuntime $config, AreaDiffItem $item): string
    {
        return Texts::t($config, 'convert.blocked', 'The record cannot be created: {reason}', ['reason' => (string) $item->reason]);
    }

    /**
     * Závislý řádek, který zdroj už nedodává: převod ho nemaže a oblast
     * s ním není převedená. Řeší se mimo mapu — smazáním řádku ve zdroji
     * dat; text to říká (#225 D19). Řádek v koši už nález není
     * ({@see AreaDiff::compute()}).
     *
     * @param string $table název závislé tabulky pro člověka
     */
    public static function childGone(?ConfigRuntime $config, AreaDiffItem $item, string $table): string
    {
        return Texts::t(
            $config,
            'convert.childGone',
            'The dependent record {key} ({table}) is no longer in the source. The conversion does not delete it — delete it in the data source yourself, the area is settled then.',
            ['key' => (string) $item->childKey, 'table' => $table],
        );
    }

    /**
     * Schválené „zmapovat“, jehož cíl v cílové tabulce není, nebo není
     * jednoznačný (#195 D151): Převést ho nevyřeší, položka se rozhoduje
     * znovu. Položku nejmenuje — v tabulce plánu stojí vedle ní, ve výpisu
     * ji předřazuje {@see findingLine()}. Položka bez platného cíle (prázdný
     * nebo neplatný `target_ref`) má vlastní větu.
     */
    public static function targetMissing(?ConfigRuntime $config, AreaDiffItem $item): string
    {
        return $item->key === null || $item->key === ''
            ? Texts::t($config, 'convert.targetInvalid', 'The entry has no valid target — decide it again.')
            : Texts::t(
                $config,
                'convert.targetMissing',
                'The target {target} is not in the target table (or two records hold its key) — decide the entry again.',
                ['target' => '@' . $item->key],
            );
    }

    /**
     * Položka nebo závislý řádek s odkazem, který nejde vyřešit na záznam
     * cíle (D103): sloupec a důvod za každý takový odkaz.
     *
     * @param array<string, TableDefinition> $tables tabulky zdroje dat
     * @param string $table tabulka oblasti (sloupce položky); závislý řádek
     *        nese tabulku sám
     * @param list<string>|null $doneAreas id oblastí označených Hotovo —
     *        s nimi text řekne i cestu ven ({@see unresolvedWay()}); `null` =
     *        jen důvod (nález běhu Převést)
     */
    public static function unresolved(
        ?ConfigRuntime $config,
        AreaDiffItem $item,
        ConversionPlan $plan,
        array $tables,
        string $table,
        ?array $doneAreas = null,
    ): string {
        $columnsOf = (string) ($item->childTable ?? $table);
        $problems = self::unresolvedProblems($config, $item, $plan, $tables, $table);
        $told = $item->childTable === null
            ? Texts::t($config, 'convert.unresolved', 'The record cannot be written — {problems}.', ['problems' => $problems])
            : Texts::t($config, 'convert.childUnresolved', 'The dependent record {key} ({table}) cannot be written — {problems}.', [
                'key' => (string) $item->childKey,
                'table' => (string) (($tables[$columnsOf] ?? null)?->name ?? $columnsOf),
                'problems' => $problems,
            ]);
        $way = $doneAreas === null ? null : self::unresolvedWay($config, $item, $plan, $doneAreas);
        return $way === null ? $told : $told . ' ' . $way;
    }

    /**
     * Co s odkazem na hodnotu, která se nepřevádí nebo čeká na rozhodnutí
     * (#225 D19): rozhodnout jinak tuhle položku, nebo odkazovanou hodnotu
     * v její oblasti — je-li ta oblast hotová, nejdřív ji odemknout. Radí
     * k prvnímu takovému odkazu položky; jiný důvod radu nemá.
     *
     * @param list<string> $doneAreas id oblastí označených Hotovo
     */
    /**
     * Jen důvody nevyřešených odkazů položky — „Jednotka: Stránka (Jednotky)
     * se nepřevádí“ — bez věty kolem; čte je i řádek oblasti na stránce
     * Převod dat (#225 D19).
     *
     * @param array<string, TableDefinition> $tables
     */
    public static function unresolvedProblems(?ConfigRuntime $config, AreaDiffItem $item, ConversionPlan $plan, array $tables, string $table): string
    {
        $columnsOf = (string) ($item->childTable ?? $table);
        $problems = [];
        foreach ($item->unresolved as $reference) {
            $problems[] = Texts::t($config, 'unresolved.column', '{column}: {reason}', [
                'column' => self::columnName($tables, $columnsOf, $reference->column),
                'reason' => self::unresolvedReason($config, $reference, $plan, $tables),
            ]);
        }
        return implode('; ', $problems);
    }

    public static function unresolvedWay(?ConfigRuntime $config, AreaDiffItem $item, ConversionPlan $plan, array $doneAreas = []): ?string
    {
        foreach ($item->unresolved as $reference) {
            if (!$reference->reference->isMap()
                || !in_array($reference->reason, [UnresolvedReference::NOT_CONVERTED, UnresolvedReference::UNDECIDED], true)) {
                continue;
            }
            $area = $reference->area === null ? null : $plan->area($reference->area);
            $params = ['name' => self::referencedName($reference), 'area' => $area?->name ?? (string) $reference->reference->map];
            return $area !== null && in_array($area->id, $doneAreas, true)
                ? Texts::t(
                    $config,
                    'unresolved.wayDone',
                    'Decide this entry another way, or decide {name} another way in the area {area} — that area is marked as done, unlock it first.',
                    $params,
                )
                : Texts::t($config, 'unresolved.way', 'Decide this entry another way, or decide {name} another way in the area {area}.', $params);
        }
        return null;
    }

    /** Odkazovaná položka pro člověka: její popisek, bez něj klíč (#225 D19). */
    private static function referencedName(UnresolvedReference $reference): string
    {
        return (string) ($reference->label ?? '') ?: (string) $reference->reference->key;
    }

    /**
     * Proč odkaz nejde vyřešit — jedny texty pro nález Převést, plán
     * oblasti i detail položky mapy. Odkazovanou položku jmenuje její
     * popisek (bez něj klíč, #225 D19), odkazovanou mapu její oblast plánu
     * (mapa bez oblasti svým id).
     *
     * @param array<string, TableDefinition> $tables tabulky zdroje dat
     */
    public static function unresolvedReason(?ConfigRuntime $config, UnresolvedReference $reference, ConversionPlan $plan, array $tables): string
    {
        $value = $reference->reference;
        if (!$value->isMap()) {
            $params = [
                'value' => (string) $value->ref,
                'table' => (string) (($tables[$reference->table] ?? null)?->name ?? $reference->table),
            ];
            return match (true) {
                $reference->reason === UnresolvedReference::AMBIGUOUS => Texts::t($config, 'unresolved.ambiguous', '{value} matches more than one record of the table {table}', $params),
                $reference->detail !== null => Texts::t($config, 'unresolved.invalid', '{value} cannot be looked up: {detail}', ['value' => $params['value'], 'detail' => $reference->detail]),
                default => Texts::t($config, 'unresolved.notFound', '{value} is not in the table {table}', $params),
            };
        }
        $area = $reference->area === null ? null : $plan->area($reference->area);
        $params = ['name' => self::referencedName($reference), 'map' => $area?->name ?? (string) $value->map];
        // Důvody stromu (D123) jmenují nadřazenou položku jejím popiskem.
        $parent = ['parent' => $params['name']];
        return match ($reference->reason) {
            UnresolvedReference::PARENT_NOT_CREATED => Texts::t($config, 'unresolved.parentNotCreated', 'the parent record {parent} will not be created in this conversion', $parent),
            UnresolvedReference::CYCLE => Texts::t($config, 'unresolved.cycle', 'the parent record {parent} leads back to this record — the tree has a cycle', $parent),
            UnresolvedReference::NOT_IN_SNAPSHOT => Texts::t($config, 'unresolved.notInSnapshot', '{name} of the map {map} is no longer in the snapshot', $params),
            UnresolvedReference::UNDECIDED => Texts::t($config, 'unresolved.undecided', '{name} waits for a decision in the map {map}', $params),
            UnresolvedReference::NOT_CONVERTED => Texts::t($config, 'unresolved.notConverted', '{name} is not converted according to the map {map}', $params),
            UnresolvedReference::NOT_CREATED => Texts::t($config, 'unresolved.notCreated', '{name} of the map {map} has not been created yet — convert the area {area}', $params + ['area' => $params['map']]),
            UnresolvedReference::TARGET_MISSING => Texts::t($config, 'unresolved.targetMissing', 'the target {target} of the entry {name} in the map {map} is not in the data', $params + ['target' => (string) ($reference->target ?? '—')]),
            default => Texts::t($config, 'unresolved.missing', '{name} is not in the map {map}', $params),
        };
    }

    /**
     * Název sloupce pro člověka — popisek formuláře, jinak název z definice.
     *
     * @param array<string, TableDefinition> $tables
     */
    public static function columnName(array $tables, string $table, string $column): string
    {
        foreach (($tables[$table] ?? null)?->columns ?? [] as $definition) {
            if ($definition->id === $column) {
                return $definition->formLabel ?? $definition->name;
            }
        }
        return $column;
    }

    /**
     * Výsledek jedné oblasti jednou větou — včetně odmítnutí a vrácení.
     *
     * @param bool $withFindings připojit první nálezy (akce záznamu); příkaz je vypisuje sám a všechny
     */
    public static function result(?ConfigRuntime $config, AreaConvertResult $result, bool $withFindings = true): string
    {
        // Závislé záznamy bez odkazu, který smí zůstat prázdný, nevznikají (#225 D7).
        $sentence = self::sentence($config, $result)
            . ($result->refused === null && ($result->written || $result->dryRun) ? self::skippedChildren($config, $result->skippedChildren) : '');
        if (!$withFindings) {
            return $sentence;
        }
        $hint = self::lockedHint($config, $result);
        return $sentence . self::findings($config, $result) . ($hint === null ? '' : ' ' . $hint);
    }

    /**
     * Rada ke konfliktu zamčené oblasti: Převést aplikuje jen zamrzlá
     * rozhodnutí, konflikt tedy vyřeší až odemčení a jiné rozhodnutí.
     */
    public static function lockedHint(?ConfigRuntime $config, AreaConvertResult $result): ?string
    {
        return $result->hasLockedConflict()
            ? Texts::t(
                $config,
                'convert.lockedConflict',
                'The area {area} is marked as done, so Convert cannot settle its conflicts — unlock the area and change the decisions.',
                ['area' => $result->area->name],
            )
            : null;
    }

    /**
     * Nález parametru oblasti `settings` slovy (převod i přehled oblasti);
     * `null` u parametru bez nálezu.
     */
    public static function setting(?ConfigRuntime $config, SettingsDiffRow $row): ?string
    {
        return match ($row->finding) {
            AreaDiffItem::REASON_SETTING_DIFFERS => Texts::t(
                $config,
                'convert.settingDiffers',
                'The parameter {key} is already decided in the data source ({current}), the source proposes {proposal}. The conversion never overwrites a decided parameter — change it in Settings, or fill the area manually.',
                ['key' => $row->key, 'current' => self::value($row->current), 'proposal' => self::value($row->value)],
            ),
            AreaDiffItem::REASON_SETTING_MISSING => Texts::t(
                $config,
                'convert.settingMissing',
                'The source proposes no value of the parameter {key} — decide it in Settings.',
                ['key' => $row->key],
            ),
            AreaDiffItem::REASON_SETTING_INVALID => Texts::t(
                $config,
                'convert.settingInvalid',
                'The value {proposal} the source proposes for the parameter {key} is not valid: {problem}',
                ['key' => $row->key, 'proposal' => self::value($row->proposal), 'problem' => (string) $row->note],
            ),
            default => null,
        };
    }

    /** Proč plnič výchozích dat nemůže doplnit (kód `StandardMissing::BLOCKED_*`). */
    public static function standardBlocked(?ConfigRuntime $config, string $reason): string
    {
        return match ($reason) {
            StandardMissing::BLOCKED_NO_CHART_KIND => Texts::t(
                $config,
                'standard.noChartKind',
                'The default chart of accounts cannot be added — the chart kind is not decided. Decide it in the area Chart parameters first.',
            ),
            default => Texts::t($config, 'standard.noSeed', 'Shipard has no default data to add here.'),
        };
    }

    /**
     * Parametr, který způsob oblasti nastavuje (`modeParameters`), je ve
     * zdroji dat rozhodnutý jinak — Převést ho nepřepíše.
     */
    public static function modeParameter(?ConfigRuntime $config, SettingsDiffRow $row): string
    {
        return Texts::t(
            $config,
            'convert.modeParameterDiffers',
            'The parameter {key} is already decided in the data source ({current}), the mode of the area needs {value}. The conversion never overwrites a decided parameter — change it in Settings, or choose another mode of the area.',
            ['key' => $row->key, 'current' => self::value($row->current), 'value' => self::value($row->value ?? $row->proposal)],
        );
    }

    /** Hodnota parametru pro člověka: ano / ne jako `true` / `false`, jinak jak je uložená. */
    public static function value(mixed $value): string
    {
        return match (true) {
            $value === null => '—',
            is_bool($value) => $value ? 'true' : 'false',
            is_scalar($value) => (string) $value,
            default => (string) json_encode($value, JSON_UNESCAPED_UNICODE),
        };
    }

    /**
     * Proč položka plánu převodu nejde zapsat — konflikt slovy (převod i přehled oblasti).
     *
     * @param array<string, TableDefinition> $tables tabulky zdroje dat — kvůli názvům sloupců vstupů založení
     * @param string $table cílová tabulka oblasti
     */
    public static function conflict(?ConfigRuntime $config, AreaDiffItem $item, array $tables = [], string $table = ''): string
    {
        $key = (string) ($item->key ?? '');
        return match ($item->reason) {
            AreaDiffItem::REASON_INPUT_MISSING => Texts::t(
                $config,
                'create.inputMissing',
                'Fill in {columns} in the entry — the record cannot be created without it.',
                ['columns' => implode(', ', array_map(
                    static fn (string $column): string => self::columnName($tables, $table, $column),
                    array_map('strval', array_keys($item->values)),
                ))],
            ),
            AreaDiffItem::REASON_KEY_CHANGED => Texts::t(
                $config,
                'convert.keyChanged',
                'The record created from this entry no longer has the key {key} — the key is never changed. Change it back in the data source, or map the entry to another record.',
                ['key' => $key],
            ),
            AreaDiffItem::REASON_NO_VALUES => Texts::t($config, 'create.noValues', 'The connector gave no values to create the record from.'),
            default => Texts::t(
                $config,
                'convert.keyTaken',
                'The key {key} is already held by another record of the data source, or another entry of the map creates it. The action Resolve the conflict at the entry offers what to do.',
                ['key' => $key],
            ),
        };
    }

    private static function sentence(?ConfigRuntime $config, AreaConvertResult $result): string
    {
        $area = $result->area->name;
        if ($result->refused !== null) {
            return AreaRuleTexts::of($config, $result->refused, $area);
        }
        if ($result->dryRun) {
            return Texts::t($config, 'convert.planOf', '{area}: {plan}.', ['area' => $area, 'plan' => self::plan($config, $result)]);
        }
        if (!$result->written) {
            return Texts::t($config, 'convert.rolledBack', '{area}: nothing was written, the conversion failed.', ['area' => $area]);
        }
        if ($result->area->isSettings()) {
            return Texts::t($config, 'convert.settingsDone', '{area}: set {set}, unchanged {unchanged}.', [
                'area' => $area,
                'set' => $result->count(AreaDiffGroup::Create),
                'unchanged' => $result->count(AreaDiffGroup::Unchanged),
            ]);
        }
        if ($result->operations() === 0) {
            return Texts::t($config, 'convert.nothing', '{area}: the data source already matches the decisions.', ['area' => $area]);
        }
        $standard = [];
        if ($result->standardRows > 0) {
            $standard[] = Texts::t($config, 'convert.standardDone', 'Default rows added: {rows}.', ['rows' => $result->standardRows]);
        }
        if ($result->parametersSet > 0) {
            $standard[] = Texts::t($config, 'convert.parametersDone', 'Parameters set: {set}.', ['set' => $result->parametersSet]);
        }
        if ($result->operations() === $result->standardRows + $result->parametersSet) {
            // Podle mapy se nic neměnilo (nebo oblast mapu nečte) — jen výchozí data a parametry.
            return $area . ': ' . implode(' ', $standard);
        }
        $text = Texts::t($config, 'convert.done', '{area}: created {create}, updated {update}, archived {archive}, restored {restore}, unchanged {unchanged}.', [
            'area' => $area,
            'create' => $result->count(AreaDiffGroup::Create),
            'update' => $result->count(AreaDiffGroup::Update),
            'archive' => $result->count(AreaDiffGroup::Archive),
            'restore' => $result->count(AreaDiffGroup::Restore),
            'unchanged' => $result->count(AreaDiffGroup::Unchanged),
        ]);
        $childCreate = $result->count(AreaDiffGroup::ChildCreate);
        $childUpdate = $result->count(AreaDiffGroup::ChildUpdate);
        if ($childCreate + $childUpdate > 0) {
            $text .= ' ' . Texts::t($config, 'convert.doneChildren', 'Dependent records: created {create}, updated {update}.', [
                'create' => $childCreate,
                'update' => $childUpdate,
            ]);
        }
        return implode(' ', [$text, ...$standard]);
    }

    /**
     * Závislé záznamy, které se nezakládají, protože jejich odkaz smí
     * zůstat prázdný (#225 D7) — věta za souhrn; `''` = žádné nejsou.
     */
    public static function skippedChildren(?ConfigRuntime $config, int $count): string
    {
        return $count === 0 ? '' : ' ' . Texts::t(
            $config,
            'convert.skippedChildren',
            'Dependent records waiting for a decision in another map: {count} — they are not created.',
            ['count' => $count],
        );
    }

    /** Nálezy výsledku za větou — prvních pár, zbytek výpustkou. */
    private static function findings(?ConfigRuntime $config, AreaConvertResult $result): string
    {
        if ($result->findings === []) {
            return '';
        }
        $shown = [];
        foreach (array_slice($result->findings, 0, self::FINDINGS_SHOWN) as $finding) {
            $shown[] = self::findingLine($finding);
        }
        if (count($result->findings) > self::FINDINGS_SHOWN) {
            $shown[] = '…';
        }
        return ' ' . Texts::t($config, 'convert.findings', 'Problems: {count}. {problems}', [
            'count' => count($result->findings),
            'problems' => implode(' | ', $shown),
        ]);
    }
}
