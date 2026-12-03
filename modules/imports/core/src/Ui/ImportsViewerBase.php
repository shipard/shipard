<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Ui;

use Shipard\Core\Viewer\TableViewer;
use Shipard\Module\Imports\Core\Areas\AreaDiff;
use Shipard\Module\Imports\Core\Areas\AreaDiffGroup;
use Shipard\Module\Imports\Core\Areas\AreaDiffItem;
use Shipard\Module\Imports\Core\Areas\AreaDiffReader;
use Shipard\Module\Imports\Core\Areas\AreaState;
use Shipard\Module\Imports\Core\Areas\AreaStatus;
use Shipard\Module\Imports\Core\Areas\ConversionPlan;
use Shipard\Module\Imports\Core\Areas\ConvertTelling;
use Shipard\Module\Imports\Core\Areas\PlanStatus;
use Shipard\Module\Imports\Core\Areas\SettingsDiff;
use Shipard\Module\Imports\Core\Areas\SettingsDiffReader;
use Shipard\Module\Imports\Core\Areas\Standard\StandardFills;
use Shipard\Module\Imports\Core\Areas\Standard\StandardPlan;
use Shipard\Module\Imports\Core\Areas\Standard\StandardReader;
use Shipard\Module\Imports\Core\Areas\SettingsDiffRow;
use Shipard\Module\Imports\Core\Connector\ImportConnectors;
use Shipard\Module\Imports\Core\Maps\EntryDecisions;
use Shipard\Module\Imports\Core\Maps\MapPolicy;
use Shipard\Module\Imports\Core\Maps\MapStore;
use Shipard\Module\Imports\Core\Overview\ConversionStatus;
use Shipard\Module\Imports\Core\Raw\RawRegistry;
use Shipard\Module\Imports\Core\Raw\SourceState;
use Shipard\Module\Imports\Core\Maps\TargetTables;

/**
 * Společný základ viewerů sekce „Import dat“ (#185 D32, D38, task U9):
 * texty z katalogu `imports.core.viewerLabels`, popisky a barvy stavů
 * z číselníků doplňku a konektory zdroje dat. Tabulky nemají sadu stavů
 * dokladů a jejich řádky zakládá jen aplikace — toolbar proto nenabízí
 * Přidat.
 */
abstract class ImportsViewerBase extends TableViewer
{
    public const string LABELS_CFG_ITEM = 'imports.core.viewerLabels';
    public const string POLICIES_CFG_ITEM = 'imports.core.mapPolicies';
    /** Viewer oblastí převodu — cíl odkazů na oblast. */
    public const string AREAS_VIEWER = 'imports.core.areas';
    public const string ENTRIES_VIEWER = 'imports.core.mapEntries';
    public const string AREA_MODES_CFG_ITEM = 'imports.core.areaModes';
    public const string AREA_STATES_CFG_ITEM = 'imports.core.areaStates';
    public const string STEP_STATES_CFG_ITEM = 'imports.core.stepStates';

    protected ?string $docStatesCfgItem = null;

    private ?ImportConnectors $connectorRegistry = null;
    private ?TargetTables $targetTables = null;
    private ?ConversionPlan $conversionPlan = null;
    /** @var array<int, PlanStatus> id zdroje převodu → stav plánu (jedno čtení na odpověď) */
    private array $planStatuses = [];
    /** @var array<int, string>|null id mapy → proč její položky jdou jen číst */
    private ?array $readOnlyMaps = null;

    /** Jen Otevřít — řádky zakládá načtení snímku a obnova map. */
    public function getToolbarActions(?array $selectedRow): array
    {
        if ($selectedRow === null) {
            return [];
        }
        $defs = ($this->config?->cfgItem('core.system.viewerDefaults') ?? [])['toolbarActions'] ?? [];
        $edit = $defs['edit'] ?? ['name' => 'Open', 'variant' => 'secondary'];
        return [[
            'id'      => 'edit',
            'label'   => $edit['name'] ?? 'Open',
            'variant' => $edit['variant'] ?? 'secondary',
        ]];
    }

    /** Konektory zdroje dat (přepsatelné v testech). */
    protected function connectors(): ImportConnectors
    {
        return $this->connectorRegistry ??= ImportConnectors::fromConfig($this->config);
    }

    /** Plán převodu (názvy v jazyce uživatele). */
    protected function plan(): ConversionPlan
    {
        return $this->conversionPlan ??= $this->dsConfig === null
            ? ConversionPlan::fromConfig($this->config)
            : ConversionPlan::forDataSource($this->config, $this->dsConfig);
    }

    /**
     * Otevřený zdroj převodu, kterého se plán kroků týká (#185 D75) —
     * `null`, když žádný není nebo jich je z dřívějška víc.
     *
     * @return array<string, mixed>|null
     */
    protected function openSource(): ?array
    {
        return (new RawRegistry($this->db))->singleOpenSource();
    }

    /**
     * Stav plánu kroků zdroje převodu — jen pro otevřený zdroj; zamčený
     * zdroj převod ukončil a plán se ho netýká.
     *
     * @param array<string, mixed> $source řádek zdroje převodu
     * @param ConversionStatus|null $status stav zdroje, je-li už načtený
     */
    protected function planStatus(array $source, ?ConversionStatus $status = null): ?PlanStatus
    {
        if ((string) ($source['state'] ?? '') !== SourceState::Open->value) {
            return null;
        }
        return $this->planStatuses[(int) $source['id']] ??= PlanStatus::load(
            $this->db,
            $this->plan(),
            $this->connectors(),
            new AreaDiffReader($this->db, $this->tables, $this->config),
            $source,
            $status ?? ConversionStatus::load($this->db, $this->connectors(), $source),
            $this->settingsReader(),
            new StandardReader($this->db, $this->dsConfig, $this->standardFills()),
        );
    }

    /**
     * Akce **Rozhodnout položky** (#185 D91): položky mapy oblasti, které
     * čekají na rozhodnutí — agenda Položky map s filtrem „K rozhodnutí“.
     * `null`, když oblast mapu nemá nebo na rozhodnutí nic nečeká. Hlavní
     * akcí je jen tam, kde oblast na rozhodnutí stojí.
     *
     * @return array<string, mixed>|null
     */
    protected function decideEntriesAction(?AreaStatus $status): ?array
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

    /** Plniče výchozích dat Shipardu; `null` = výchozí registr (test dává plniče nad vlastním seedem). */
    protected function standardFills(): ?StandardFills
    {
        return null;
    }

    /** Čtečka plánu převodu oblastí `settings` (D73); bez konfigurace zdroje dat není. */
    protected function settingsReader(): ?SettingsDiffReader
    {
        return $this->dsConfig === null
            ? null
            : new SettingsDiffReader($this->db, $this->dsConfig, $this->connectors(), $this->config);
    }

    /**
     * Upozornění, že položky mapy jdou jen číst — oblast je označená Hotovo,
     * nebo o položkách rozhoduje první převáděný rok (etapa 3b). `null`,
     * když je člověk měnit smí.
     *
     * @return array<string, mixed>|null blok `notice`
     */
    protected function readOnlyNotice(int $mapId, string $areaId): ?array
    {
        $this->readOnlyMaps ??= (new MapStore($this->db))->readOnlyMaps($this->plan());
        return match ($this->readOnlyMaps[$mapId] ?? null) {
            MapStore::READ_ONLY_LOCKED => ['type' => 'notice', 'tone' => 'info', 'text' => $this->text(
                'notice.areaLocked',
                'The area {area} is marked as done — the entries of its map are read-only. Unlock the area to change them.',
                ['area' => $this->areaName($areaId)],
            )],
            MapStore::READ_ONLY_DERIVED => ['type' => 'notice', 'tone' => 'info', 'text' => EntryDecisions::derivedText($this->config)],
            default => null,
        };
    }

    /**
     * Závislé záznamy plánu převodu jednou větou po tabulkách —
     * „Fiskální měsíce: založit 34, aktualizovat 1“. Prázdný text, když
     * plán žádné závislé řádky nemá.
     */
    protected function childSummary(AreaDiff $diff): string
    {
        $tables = [];
        foreach ($diff->childCounts() as $table => $counts) {
            $parts = [];
            foreach (AreaDiffGroup::children() as $group) {
                $count = $counts[$group->value] ?? 0;
                if ($count === 0) {
                    continue;
                }
                $params = ['count' => $this->count($count)];
                $parts[] = match ($group) {
                    AreaDiffGroup::ChildCreate => $this->text('children.create', 'create {count}', $params),
                    AreaDiffGroup::ChildUpdate => $this->text('children.update', 'update {count}', $params),
                    default => $this->text('children.gone', 'missing in the source {count}', $params),
                };
            }
            if ($parts !== []) {
                $tables[] = $this->text('children.table', '{table}: {parts}', ['table' => $this->tableName($table), 'parts' => implode(', ', $parts)]);
            }
        }
        return implode('; ', $tables);
    }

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
    protected function settingsTable(SettingsDiff $diff, bool $modeParameters = false): array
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

    /**
     * Nálezy plánu převodu oblasti `settings` slovy — konflikt, chybějící
     * a neplatný návrh; týmiž větami je hlásí Převést.
     *
     * @return list<array<string, mixed>> bloky `notice`
     */
    protected function settingsFindings(SettingsDiff $diff): array
    {
        $notices = [];
        foreach ($diff->rows as $row) {
            $text = ConvertTelling::setting($this->config, $row);
            if ($text !== null) {
                $notices[] = ['type' => 'notice', 'tone' => 'warning', 'text' => $text];
            }
        }
        return $notices;
    }

    /**
     * Výchozí data Shipardu a parametry způsobu oblasti (#185 D84) — co
     * plniče doplní (počet, u malého počtu i klíče), proč doplnit nemůžou
     * a tabulka parametrů, které způsob nastavuje, s nálezy slovy.
     *
     * @return list<array<string, mixed>> bloky obsahu; prázdné = oblast nic takového nemá
     */
    protected function standardBlocks(StandardPlan $plan): array
    {
        $blocks = [];
        if ($plan->fills !== []) {
            $rows = [];
            foreach ($plan->fills as $id => $missing) {
                $keys = array_slice($missing->keys, 0, ConvertTelling::KEYS_SHOWN);
                $more = $missing->count - count($keys);
                $rows[] = [
                    'fill'    => $this->fillName((string) $id),
                    'missing' => $missing->blocked === null ? $this->count($missing->count) : '—',
                    'note'    => $missing->blocked !== null
                        ? ConvertTelling::standardBlocked($this->config, $missing->blocked)
                        : trim(implode(', ', $keys) . ($keys !== [] && $more > 0
                            ? ' ' . $this->text('plan.more', 'and {count} more', ['count' => $this->count($more)])
                            : '')),
                ];
            }
            $blocks[] = ['type' => 'heading', 'text' => $this->text('standard.heading', 'Shipard defaults')];
            $blocks[] = [
                'type'    => 'table',
                'columns' => [
                    ['id' => 'fill', 'label' => $this->text('standard.fill', 'Default data')],
                    ['id' => 'missing', 'label' => $this->text('standard.missing', 'Rows to add'), 'align' => 'right'],
                    ['id' => 'note', 'label' => $this->text('plan.note', 'Note')],
                ],
                'rows'    => $rows,
            ];
        }
        if ($plan->parameters !== null) {
            $blocks[] = ['type' => 'heading', 'text' => $this->text('standard.parameters', 'Parameters set by the mode of the area')];
            $blocks[] = $this->settingsTable($plan->parameters, true);
            foreach ($plan->parameterConflicts() as $row) {
                $blocks[] = ['type' => 'notice', 'tone' => 'warning', 'text' => ConvertTelling::modeParameter($this->config, $row)];
            }
        }
        return $blocks;
    }

    /** Název plniče výchozích dat pro člověka; plnič, který přehled nezná, se vypíše svým id. */
    protected function fillName(string $id): string
    {
        return match ($id) {
            StandardFills::ACCOUNT_CHART => $this->text('standard.fill.accountChart', 'Default chart of accounts'),
            StandardFills::SYSTEM_ACCOUNTS => $this->text('standard.fill.systemAccounts', 'System accounts'),
            StandardFills::BALANCES => $this->text('standard.fill.balances', 'Default balance definitions'),
            default => $id,
        };
    }

    /** Název parametru zdroje dat pro člověka; parametr, který doplněk nezná, se vypíše klíčem. */
    protected function parameterName(string $key): string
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
        return is_bool($value) ? $this->yesNoText($value) : ConvertTelling::value($value);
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

    /** Název oblasti plánu; oblast mimo plán (vypnutý modul) se vypíše svým id. */
    protected function areaName(string $areaId): string
    {
        return $this->plan()->area($areaId)?->name ?? $areaId;
    }

    /**
     * Jména uživatelů jedním dotazem.
     *
     * @param list<int|null> $ids
     * @return array<int, string> id uživatele → jméno (bez jména přihlašovací jméno)
     */
    protected function userNamesOf(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map(static fn (mixed $id): int => (int) $id, $ids))));
        if ($ids === []) {
            return [];
        }
        $names = [];
        foreach ($this->db->fetchAll('SELECT [id], [full_name], [login] FROM [core_system_users] WHERE [id] IN %in', $ids) as $user) {
            $name = trim((string) ($user['full_name'] ?? ''));
            $names[(int) $user['id']] = $name !== '' ? $name : (string) ($user['login'] ?? '');
        }
        return array_filter($names, static fn (string $name): bool => $name !== '');
    }

    protected function targets(): TargetTables
    {
        return $this->targetTables ??= new TargetTables($this->db, $this->tables);
    }

    /** Název mapy podle konektoru; bez konektoru její id. */
    protected function mapName(string $kind, string $mapId): string
    {
        return $this->connectors()->map($kind, $mapId)?->nameIn($this->language ?? 'en') ?? $mapId;
    }

    /**
     * Politika mapy pro člověka. Mapa volitelné oblasti plánu převodu
     * s politikou `skip` je **vypnutá** — oblast se nepřevádí (D66, D67).
     *
     * @param array<string, mixed> $map řádek mapy
     */
    protected function policyLabel(string $kind, array $map): string
    {
        $policy = (string) ($map['policy'] ?? '');
        $definition = $this->connectors()->map($kind, (string) $map['map_id']);
        if ($policy === MapPolicy::Skip->value && $definition !== null && ($this->plan()->area($definition->areaId())?->optional ?? false)) {
            return $this->text('policy.off', 'off');
        }
        return $this->enumLabel(self::POLICIES_CFG_ITEM, $policy);
    }

    /** Název cílové tabulky pro člověka; neznámá tabulka zůstane jménem. */
    protected function tableName(string $table): string
    {
        return ($this->tables[$table] ?? null)?->name ?? $table;
    }

    /** @param array<string, scalar> $params */
    protected function text(string $key, string $englishFallback, array $params = []): string
    {
        return $this->labelText(self::LABELS_CFG_ITEM, $key, $englishFallback, $params);
    }

    /** @return array<string, array<string, mixed>> */
    protected function enum(string $cfgItem): array
    {
        $cfg = $this->config?->cfgItem($cfgItem);
        return is_array($cfg) ? $cfg : [];
    }

    protected function enumLabel(string $cfgItem, ?string $value): string
    {
        if ($value === null || $value === '') {
            return '';
        }
        return (string) ($this->enum($cfgItem)[$value]['name'] ?? $value);
    }

    protected function enumStyle(string $cfgItem, ?string $value): string
    {
        return (string) ($this->enum($cfgItem)[(string) $value]['stateStyle'] ?? 'concept');
    }

    /** @return list<array{value: string, label: string}> */
    protected function enumOptions(string $cfgItem): array
    {
        $options = [];
        foreach ($this->enum($cfgItem) as $id => $definition) {
            $options[] = ['value' => (string) $id, 'label' => (string) ($definition['name'] ?? $id)];
        }
        return $options;
    }

    /** @return list<array{value: string, label: string}> */
    protected function yesNoOptions(): array
    {
        return [
            ['value' => '1', 'label' => $this->yesNoText(true)],
            ['value' => '0', 'label' => $this->yesNoText(false)],
        ];
    }

    /**
     * @param list<array{id?: mixed, value?: mixed}> $filters
     * @return array<string, string> id filtru → neprázdná hodnota
     */
    protected static function filterValues(array $filters): array
    {
        $values = [];
        foreach ($filters as $filter) {
            $value = $filter['value'] ?? null;
            if (is_string($filter['id'] ?? null) && $value !== null && $value !== '') {
                $values[$filter['id']] = (string) $value;
            }
        }
        return $values;
    }

    protected static function day(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        return $value instanceof \DateTimeInterface ? $value->format('Y-m-d') : substr((string) $value, 0, 10);
    }

    protected function count(int $value): string
    {
        return number_format($value, 0, ',', ' ');
    }

    /** @param array<int, array{label: string, value: string}> $items */
    protected function addItem(array &$items, string $label, mixed $value): void
    {
        if ($value !== null && $value !== '') {
            $items[] = ['label' => $label, 'value' => (string) $value];
        }
    }
}
