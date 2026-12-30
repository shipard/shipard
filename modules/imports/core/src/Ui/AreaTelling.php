<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Ui;

use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\I18n\CatalogText;
use Shipard\Core\I18n\DisplayDate;
use Shipard\Module\Imports\Core\Areas\AreaDiffGroup;
use Shipard\Module\Imports\Core\Areas\AreaDiffItem;
use Shipard\Module\Imports\Core\Areas\AreaMode;
use Shipard\Module\Imports\Core\Areas\AreaState;
use Shipard\Module\Imports\Core\Areas\AreaStatus;
use Shipard\Module\Imports\Core\Areas\Records\RecordsRead;
use Shipard\Module\Imports\Core\Areas\Records\RecordState;
use Shipard\Module\Imports\Core\Areas\ConvertTelling;
use Shipard\Module\Imports\Core\Areas\SettingsDiff;
use Shipard\Module\Imports\Core\Areas\SettingsDiffRow;
use Shipard\Module\Imports\Core\Maps\EntryTabs;

/**
 * Texty a obsah oblastí převodu, které o oblasti říkají totéž na víc
 * místech (#185 D96, D98): seznam a detail oblastí, detail zdroje a stránka
 * Převod dat. Třída nezávisí na vieweru — viewery sekce Import dat na ni
 * delegují ({@see ImportsViewerBase}), stránka ji používá přímo.
 *
 * Texty jsou z katalogu `imports.core.viewerLabels`, popisky a barvy stavů
 * z číselníků doplňku; konfigurace je v jazyce požadavku.
 */
final class AreaTelling
{
    public const string LABELS_CFG_ITEM = 'imports.core.viewerLabels';
    public const string AREAS_VIEWER = 'imports.core.areas';
    public const string ENTRIES_VIEWER = 'imports.core.mapEntries';
    /** Záložka Plán převodu v detailu oblasti. */
    public const string PLAN_TAB = 'plan';
    /** Viewer výsledků převodu po záznamech (Doklady převodu). */
    public const string RECORDS_VIEWER = 'imports.core.records';
    public const string AREA_MODES_CFG_ITEM = 'imports.core.areaModes';
    public const string AREA_STATES_CFG_ITEM = 'imports.core.areaStates';
    public const string STEP_STATES_CFG_ITEM = 'imports.core.stepStates';

    /** Sdílené texty jádra (Ano / Ne). */
    private const string SHARED_TEXTS_CFG_ITEM = 'core.system.viewerDetailLabels';

    public function __construct(
        private readonly ?ConfigRuntime $config,
        private readonly string $language = 'en',
    ) {
    }

    /** Jazyk rozhraní — pro texty, které skládá plán (ICU s počtem). */
    public function language(): string
    {
        return $this->language;
    }

    // ── Texty a číselníky ──────────────────────────────────────────────────

    /** @param array<string, scalar> $params */
    public function text(string $key, string $englishFallback, array $params = []): string
    {
        return CatalogText::resolve($this->config?->cfgItem(self::LABELS_CFG_ITEM), $key, $englishFallback, $params);
    }

    /** @return array<string, array<string, mixed>> */
    public function enum(string $cfgItem): array
    {
        $cfg = $this->config?->cfgItem($cfgItem);
        return is_array($cfg) ? $cfg : [];
    }

    public function enumLabel(string $cfgItem, ?string $value): string
    {
        if ($value === null || $value === '') {
            return '';
        }
        return (string) ($this->enum($cfgItem)[$value]['name'] ?? $value);
    }

    public function enumStyle(string $cfgItem, ?string $value): string
    {
        return (string) ($this->enum($cfgItem)[(string) $value]['stateStyle'] ?? 'concept');
    }

    public function count(int $value): string
    {
        return number_format($value, 0, ',', ' ');
    }

    public function yesNo(bool $value): string
    {
        $catalog = $this->config?->cfgItem(self::SHARED_TEXTS_CFG_ITEM);
        return CatalogText::resolve(
            is_array($catalog) ? ($catalog['texts'] ?? null) : null,
            $value ? 'yes' : 'no',
            $value ? 'Yes' : 'No',
        );
    }

    public function dateTime(mixed $value): ?string
    {
        return DisplayDate::dateTime($value, $this->language);
    }

    // ── Oblast ─────────────────────────────────────────────────────────────

    /**
     * Název řádku oblasti (#225 D16, D21): oblast `settings` s jediným
     * parametrem se jmenuje po něm a říká rovnou jeho hodnotu („Druh
     * osnovy: pro podnikatele“) — rozhodnutou, před převodem navrženou;
     * jinak název oblasti z plánu.
     */
    public function areaTitle(AreaStatus $status): string
    {
        $parameters = $status->area->isSettings() ? $status->area->parameters : [];
        if (count($parameters) !== 1) {
            return $status->area->name;
        }
        // Jediný parametr: řádek se jmenuje po něm i před převodem (#225 D21)
        // a navrženou hodnotu má za dvojtečkou stejně jako rozhodnutou.
        $name = $this->parameterName($parameters[0]);
        $row = $status->settings?->diff?->row($parameters[0]);
        return match (true) {
            $row === null => $name,
            $row->isDecided() => $name . ': ' . $this->parameterValue($row->key, $row->current),
            $row->proposed => $name . ': ' . $this->parameterValue($row->key, $row->proposal),
            default => $name,
        };
    }

    /**
     * Počty oblasti jednou větou — k rozhodnutí, k zápisu, nálezy (plánu
     * převodu, výchozích dat i posledního Převést). `null`,
     * když oblast nemá plán převodu, výchozí data ani položky čekající na
     * rozhodnutí: počítat není co.
     */
    public function areaCounts(AreaStatus $status): ?string
    {
        if ($status->records !== null) {
            // Oblast záznamů: počty z výsledků po záznamech; bez podkladu počítat není co.
            return $status->records->problem !== null ? null : $this->text(
                'area.recordCounts',
                'In the period: {total} • converted: {converted} • to convert: {toConvert} • findings: {findings}',
                [
                    'total'     => $this->count($status->records->convertible()),
                    'converted' => $this->count($status->records->counts->convertedClean()),
                    'toConvert' => $this->count($status->records->toConvert()),
                    'findings'  => $this->count($status->records->findings()),
                ],
            );
        }
        if ($status->diff === null && $status->standard === null && $status->mapPending === 0) {
            return null;
        }
        return $this->text('area.rowCounts', 'To decide: {toDecide} • to write: {operations} • findings: {findings}', [
            'toDecide'   => $this->count($status->toDecide() + $status->mapPending),
            'operations' => $this->count($status->operations()),
            // I nálezy posledního Převést, které plán nezná (selhané založení) — D80.
            'findings'   => $this->count($status->findings() + count($status->convertFindings())),
        ]);
    }

    /**
     * Položky mapy bez rozhodnutí, na které převod **nečeká** (#225 D4) —
     * část řádku oblasti: nabízené (odkazuje na ně jen to, co smí vzniknout
     * i bez nich) a ty, které vybraný rozsah převodu nepotřebuje — a závislé
     * záznamy, které bez rozhodnutí v jiné mapě nevznikají (D7). `null`,
     * když nic takového není nebo se oblast nepřevádí.
     */
    public function notWaitedFor(AreaStatus $status): ?string
    {
        if ($status->mode === AreaMode::Skip) {
            return null;
        }
        $parts = [];
        if ($status->optionalToDecide() > 0) {
            $parts[] = $this->text(
                'area.optionalEntries',
                'left to choose: {count} — the conversion does not wait for them',
                ['count' => $this->count($status->optionalToDecide())],
            );
        }
        if ($status->unneeded() > 0) {
            $parts[] = $this->text('area.unneededEntries', 'not needed by the scope: {count}', ['count' => $this->count($status->unneeded())]);
        }
        // Závislé záznamy, jejichž odkaz smí zůstat prázdný a rozhodnutý není (#225 D7).
        $skipped = $status->diff?->skippedChildren() ?? 0;
        if ($skipped > 0) {
            $parts[] = $this->text('area.skippedChildren', 'dependent records waiting for a decision in another map: {count}', ['count' => $this->count($skipped)]);
        }
        return $parts === [] ? null : implode(' • ', $parts);
    }

    /** Štítek nových hodnot v hotové oblasti; `null`, když žádné nepřišly. */
    public function newValues(AreaStatus $status): ?string
    {
        return $status->hasNewValues()
            ? $this->text('area.newValues', 'new values: {count}', ['count' => $this->count($status->toDecide())])
            : null;
    }

    /**
     * Akce **Rozhodnout položky** (#185 D91): položky mapy oblasti, které
     * čekají na rozhodnutí — agenda Položky map s filtrem „K rozhodnutí“.
     * `null`, když oblast mapu nemá nebo na rozhodnutí nic nečeká. Hlavní
     * akcí je jen tam, kde oblast na rozhodnutí stojí.
     *
     * @return array<string, mixed>|null
     */
    public function decideEntriesAction(?AreaStatus $status): ?array
    {
        $pending = $status === null ? 0 : $status->toDecide() + $status->mapPending;
        if ($status?->map === null || $pending === 0) {
            return null;
        }
        return [
            'id'      => 'decideEntries',
            'label'   => $this->text('action.decideEntries', 'Decide entries ({count})', ['count' => $this->count($pending)]),
            'kind'    => 'open_viewer',
            'variant' => $status->state === AreaState::ToDecide ? 'primary' : 'secondary',
            // Seznam se otevře na první neprázdné záložce — S návrhem, pak K výběru (#225 D10).
            'target'  => ['viewerId' => self::ENTRIES_VIEWER, 'filters' => ['map' => (string) (int) $status->map['id']]],
        ];
    }

    /**
     * Odkaz **Rozhodnout účty** (#225 D9): položky mapy oblasti, které se
     * nabízejí a návrh nemají — agenda Položky map na záložce „K výběru“
     * (#225 D10), kde jde cíl vybrat v řádku. Počet i záložka berou nabízené
     * položky (`need > 0`), ne jen ty, na které převod čeká. Popisek dává
     * plán (`targetChoice.label`), oblast bez něj má obecné „Rozhodnout“
     * (#225 D11); `null`, když položky jdou jen číst, nebo se žádná položka
     * bez návrhu nenabízí.
     *
     * @return array<string, mixed>|null
     */
    public function chooseTargetsAction(?AreaStatus $status): ?array
    {
        // Nabízené, ne čekající (#225 D9): bez Dokladů převod na účty nečeká, a přesto se vybírají.
        $count = $status?->counts?->offeredUnmapped ?? 0;
        if ($status === null || $status->map === null || $status->locked || $status->area->hasDerivedDecisions() || $count === 0) {
            return null;
        }
        $label = $status->area->targetChoice?->label ?? $this->text('action.choose', 'Decide');
        return [
            'id'      => 'chooseTargets',
            'label'   => $this->text('action.chooseTargets', '{label} ({count})', ['label' => $label, 'count' => $this->count($count)]),
            'kind'    => 'open_viewer',
            'variant' => 'secondary',
            'target'  => ['viewerId' => self::ENTRIES_VIEWER, 'filters' => ['map' => (string) (int) $status->map['id']], 'tab' => EntryTabs::TO_CHOOSE],
        ];
    }

    /**
     * Akce **Položky bez cíle** (#195 D152): položky mapy oblasti schválené
     * „zmapovat“ na cíl, který v cílové tabulce není — agenda Položky map
     * s filtrem „Cíl neexistuje“. `null`, když oblast mapu nemá, nebo
     * takové položky ještě nečekají na rozhodnutí (nejdřív Převést,
     * {@see AreaStatus::targetMissingToDecide()}). Hlavní akcí je tam, kde
     * na nich oblast stojí.
     *
     * @return array<string, mixed>|null
     */
    public function targetMissingEntriesAction(?AreaStatus $status): ?array
    {
        $count = $status?->targetMissingToDecide() ?? 0;
        if ($status?->map === null || $count === 0) {
            return null;
        }
        return [
            'id'      => 'targetMissingEntries',
            'label'   => $this->text('action.targetMissingEntries', 'Entries without a target ({count})', ['count' => $this->count($count)]),
            'kind'    => 'open_viewer',
            'variant' => $status->state === AreaState::ToDecide ? 'primary' : 'secondary',
            'target'  => ['viewerId' => self::ENTRIES_VIEWER, 'filters' => ['map' => (string) (int) $status->map['id'], 'targetMissing' => '1']],
        ];
    }

    /**
     * Akce **Konflikty** (#225 D12): položky mapy oblasti, kterým plán
     * převodu hlásí konflikt kódu — agenda Položky map na záložce „Konflikty“ (#225 D10);
     * počet je tentýž jako na záložce ({@see AreaStatus::conflicts()}, D19).
     * `null`, když oblast mapu nemá nebo konflikty nemá. Hlavní akcí je
     * tam, kde na nich oblast stojí ({@see AreaState::Conflict}).
     *
     * @return array<string, mixed>|null
     */
    public function conflictEntriesAction(?AreaStatus $status): ?array
    {
        $count = $status?->conflicts() ?? 0;
        if ($status?->map === null || $status->area->isSettings() || $count === 0) {
            return null;
        }
        return [
            'id'      => 'conflictEntries',
            'label'   => $this->text('action.conflictEntries', 'Conflicts ({count})', ['count' => $this->count($count)]),
            'kind'    => 'open_viewer',
            'variant' => $status->state === AreaState::Conflict ? 'primary' : 'secondary',
            'target'  => ['viewerId' => self::ENTRIES_VIEWER, 'filters' => ['map' => (string) (int) $status->map['id']], 'tab' => EntryTabs::CONFLICTS],
        ];
    }

    /**
     * Akce **Otevřít položky** — celá mapa oblasti v agendě Položky map.
     * `null`, když oblast mapu nemá.
     *
     * @return array<string, mixed>|null
     */
    public function openEntriesAction(?AreaStatus $status): ?array
    {
        if ($status?->map === null) {
            return null;
        }
        return [
            'id'      => 'openEntries',
            'label'   => $this->text('action.openEntries', 'Open entries'),
            'kind'    => 'open_viewer',
            'variant' => 'secondary',
            'target'  => ['viewerId' => self::ENTRIES_VIEWER, 'filters' => ['map' => (string) (int) $status->map['id']]],
        ];
    }

    // ── Oblast záznamů ─────────────────────────────────────────────────────

    /**
     * Akce **Nálezy** (#185 D119): záznamy oblasti, které mají nález —
     * agenda Doklady převodu s filtrem. `null`, když oblast nález nemá.
     * Hlavní akcí je tam, kde už Převést nemá co převést.
     *
     * @return array<string, mixed>|null
     */
    public function recordFindingsAction(?AreaStatus $status): ?array
    {
        $findings = $status?->records?->findings() ?? 0;
        if ($status?->records === null || $findings === 0) {
            return null;
        }
        return [
            'id'      => 'recordFindings',
            'label'   => $this->text('action.recordFindings', 'Findings ({count})', ['count' => $this->count($findings)]),
            'kind'    => 'open_viewer',
            'variant' => $status->records->toConvert() === 0 ? 'primary' : 'secondary',
            'target'  => ['viewerId' => self::RECORDS_VIEWER, 'filters' => ['area' => $status->area->id, 'finding' => '1']],
        ];
    }

    /**
     * Akce **Otevřít záznamy** — všechny výsledky oblasti záznamů. `null`,
     * dokud oblast žádný výsledek nemá.
     *
     * @return array<string, mixed>|null
     */
    public function openRecordsAction(?AreaStatus $status): ?array
    {
        if ($status?->records === null || $status->records->counts->total() === 0) {
            return null;
        }
        return [
            'id'      => 'openRecords',
            'label'   => $this->text('action.openRecords', 'Open records'),
            'kind'    => 'open_viewer',
            'variant' => 'secondary',
            'target'  => ['viewerId' => self::RECORDS_VIEWER, 'filters' => ['area' => $status->area->id]],
        ];
    }

    /**
     * Skupiny záznamů oblasti (#185 D118, task import-records U9): tabulka
     * převáděných skupin — v období, převedeno, nálezy (a „nepřevádí se“,
     * když takové záznamy jsou) — a pod ní skupiny, které se nepřevádějí,
     * s důvodem a počtem. Společné pro náhled na stránce Převod dat
     * a detail oblasti.
     *
     * @return list<array<string, mixed>> bloky sdílených typů obsahu
     */
    public function recordsBlocks(RecordsRead $records): array
    {
        $counts = $records->counts;
        $skipped = $counts->of(RecordState::Skipped) > 0;
        $columns = [
            ['id' => 'group', 'label' => $this->text('records.group', 'Group')],
            ['id' => 'total', 'label' => $this->text('records.inPeriod', 'In the period'), 'align' => 'right'],
            ['id' => 'converted', 'label' => $this->text('records.converted', 'Converted'), 'align' => 'right'],
        ];
        if ($skipped) {
            $columns[] = ['id' => 'skipped', 'label' => $this->text('records.skipped', 'Not converted'), 'align' => 'right'];
        }
        $columns[] = ['id' => 'findings', 'label' => $this->text('records.findings', 'Findings'), 'align' => 'right'];

        $rows = [];
        $left = [];
        foreach ($records->groups as $group) {
            if (!$group->convertible) {
                $left[] = [
                    'group'  => $group->nameIn($this->language),
                    'total'  => $this->count($group->count),
                    'reason' => (string) $group->reason,
                ];
                continue;
            }
            $row = [
                'group'     => $group->nameIn($this->language),
                'total'     => $this->count($group->count),
                'converted' => $this->count($counts->convertedClean($group->id)),
                'skipped'   => $this->count($counts->of(RecordState::Skipped, $group->id)),
                'findings'  => $this->count($counts->findings($group->id)),
            ];
            $rows[] = array_intersect_key($row, array_flip(array_column($columns, 'id')));
        }

        $blocks = [];
        if ($rows !== []) {
            $blocks[] = ['type' => 'table', 'columns' => $columns, 'rows' => $rows];
        }
        if ($left !== []) {
            $blocks[] = ['type' => 'heading', 'text' => $this->text('records.notConverted', 'Not converted')];
            $blocks[] = [
                'type'    => 'table',
                'columns' => [
                    ['id' => 'group', 'label' => $this->text('records.group', 'Group')],
                    ['id' => 'total', 'label' => $this->text('records.inPeriod', 'In the period'), 'align' => 'right'],
                    ['id' => 'reason', 'label' => $this->text('records.reason', 'Why')],
                ],
                'rows'    => $left,
            ];
        }
        if ($blocks === []) {
            $blocks[] = ['type' => 'hint', 'text' => $this->text('records.none', 'The source has no records of this area in the converted period.')];
        }
        return $blocks;
    }

    // ── Parametry oblasti `settings` ───────────────────────────────────────

    /**
     * Plán převodu oblasti `settings` po parametrech (#185 D73, task U8):
     * parametr — hodnota ze zdroje — hodnota ve zdroji dat — důvod — co
     * Převést udělá. Plán bez návrhů zdroje (způsob „ručně“) sloupce
     * návrhu a důvodu nemá.
     *
     * @param bool $modeParameters parametry, které nastavuje způsob oblasti
     *        (`modeParameters`, D84): hodnotu dává plán převodu, ne zdroj —
     *        sloupec se jmenuje jinak a důvod se nevypisuje
     * @return array<string, mixed> blok `table`
     */
    public function settingsTable(SettingsDiff $diff, bool $modeParameters = false): array
    {
        $proposed = array_filter($diff->rows, static fn (SettingsDiffRow $row): bool => $row->proposed) !== [];
        $columns = [['id' => 'parameter', 'label' => $this->text('settings.parameter', 'Parameter')]];
        if ($proposed) {
            $columns[] = ['id' => 'proposal', 'label' => $modeParameters
                ? $this->text('settings.modeValue', 'Value the mode needs')
                : $this->text('settings.proposal', 'Value from the source')];
        }
        $columns[] = ['id' => 'current', 'label' => $this->text('settings.current', 'Value in the data source')];
        if ($proposed && !$modeParameters) {
            $columns[] = ['id' => 'reason', 'label' => $this->text('settings.reason', 'Reason')];
        }
        $columns[] = ['id' => 'group', 'label' => $this->text('plan.summary', 'What Convert does')];

        $rows = [];
        foreach ($diff->rows as $row) {
            $cells = [
                'parameter' => $this->parameterName($row->key),
                'proposal'  => $row->proposed ? $this->parameterValue($row->key, $row->proposal) : '—',
                'current'   => $row->isDecided() ? $this->parameterValue($row->key, $row->current) : $this->text('settings.undecided', 'not decided'),
                'reason'    => (string) $row->reason,
                'group'     => $this->settingGroupLabel($row),
            ];
            $rows[] = array_intersect_key($cells, array_flip(array_column($columns, 'id')));
        }
        return ['type' => 'table', 'columns' => $columns, 'rows' => $rows];
    }

    /** Název parametru zdroje dat pro člověka; parametr, který doplněk nezná, se vypíše klíčem. */
    public function parameterName(string $key): string
    {
        return match ($key) {
            'economy.fiscalYearStartMonth' => $this->text('param.economy.fiscalYearStartMonth', 'Fiscal year start month'),
            'economy.homeCurrency' => $this->text('param.economy.homeCurrency', 'Home currency'),
            'economy.vatAgenda' => $this->text('param.economy.vatAgenda', 'VAT agenda'),
            'economy.accountChart' => $this->text('param.economy.accountChart', 'Chart kind'),
            'economy.accountChartSeed' => $this->text('param.economy.accountChartSeed', 'Seed the default chart'),
            default => $key,
        };
    }

    /**
     * Hodnota parametru slovy pro člověka — kde ji doplněk umí pojmenovat
     * (druh osnovy), jinak jako v buňce plánu.
     */
    public function parameterValue(string $key, mixed $value): string
    {
        return match ($key . '=' . (is_string($value) ? $value : '')) {
            'economy.accountChart=default' => $this->text('paramValue.economy.accountChart.default', 'for businesses'),
            'economy.accountChart=npo' => $this->text('paramValue.economy.accountChart.npo', 'for non-profit organizations'),
            default => $this->settingValue($value),
        };
    }

    /** Hodnota parametru v buňce: ano / ne slovy, jinak jak je uložená. */
    private function settingValue(mixed $value): string
    {
        return is_bool($value) ? $this->yesNo($value) : ConvertTelling::value($value);
    }

    /** Co Převést s parametrem udělá — skupina plánu slovy parametrů. */
    private function settingGroupLabel(SettingsDiffRow $row): string
    {
        return match (true) {
            $row->group === AreaDiffGroup::Create => $this->text('settings.set', 'Set'),
            $row->group === AreaDiffGroup::ToDecide => $this->text('settings.toDecide', 'Decide in Settings'),
            $row->group === AreaDiffGroup::Conflict => $this->text('settings.conflict', 'Conflict — stays as it is'),
            $row->finding === AreaDiffItem::REASON_SETTING_INVALID => $this->text('settings.invalid', 'Invalid proposal'),
            $row->group === AreaDiffGroup::Blocked => $this->text('settings.missing', 'Missing — the source proposes nothing'),
            default => $this->text('plan.unchanged', 'Unchanged'),
        };
    }
}
