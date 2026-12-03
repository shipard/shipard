<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Ui;

use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\I18n\CatalogText;
use Shipard\Core\I18n\DisplayDate;
use Shipard\Module\Imports\Core\Areas\AreaDiffGroup;
use Shipard\Module\Imports\Core\Areas\AreaDiffItem;
use Shipard\Module\Imports\Core\Areas\AreaState;
use Shipard\Module\Imports\Core\Areas\AreaStatus;
use Shipard\Module\Imports\Core\Areas\ConvertTelling;
use Shipard\Module\Imports\Core\Areas\SettingsDiff;
use Shipard\Module\Imports\Core\Areas\SettingsDiffRow;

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
     * Počty oblasti jednou větou — k rozhodnutí, k zápisu, nálezy (plánu
     * převodu, výchozích dat i posledního Převést). `null`,
     * když oblast nemá plán převodu, výchozí data ani položky čekající na
     * rozhodnutí: počítat není co.
     */
    public function areaCounts(AreaStatus $status): ?string
    {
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
            'target'  => ['viewerId' => self::ENTRIES_VIEWER, 'filters' => ['map' => (string) (int) $status->map['id'], 'pending' => '1']],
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
                'proposal'  => $row->proposed ? $this->settingValue($row->proposal) : '—',
                'current'   => $row->isDecided() ? $this->settingValue($row->current) : $this->text('settings.undecided', 'not decided'),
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
            'economy.accountChart' => $this->text('param.economy.accountChart', 'Account chart'),
            'economy.accountChartSeed' => $this->text('param.economy.accountChartSeed', 'Seed the default chart'),
            default => $key,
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
