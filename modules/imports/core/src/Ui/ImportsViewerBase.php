<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Ui;

use Shipard\Core\Viewer\TableViewer;
use Shipard\Module\Imports\Core\Areas\ConversionPlan;
use Shipard\Module\Imports\Core\Connector\ImportConnectors;
use Shipard\Module\Imports\Core\Maps\MapPolicy;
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

    protected ?string $docStatesCfgItem = null;

    private ?ImportConnectors $connectorRegistry = null;
    private ?TargetTables $targetTables = null;
    private ?ConversionPlan $conversionPlan = null;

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
        return $this->conversionPlan ??= ConversionPlan::fromConfig($this->config);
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
