<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Ui;

use Shipard\Core\Form\EnumOptionsHelper;
use Shipard\Core\Form\TableForm;
use Shipard\Module\Imports\Core\Areas\Standard\StandardFills;
use Shipard\Module\Imports\Core\Connector\ImportConnectors;
use Shipard\Module\Imports\Core\Maps\TargetTables;

/**
 * Společný základ formulářů sekce „Import dat“ (#185 task U9): texty
 * z katalogu `imports.core.formTexts`, konektory zdroje dat a nabídka cílů
 * z cílové tabulky mapy.
 */
abstract class ImportsFormBase extends TableForm
{
    public const string TEXTS_CFG_ITEM = 'imports.core.formTexts';

    private ?TargetTables $targetTables = null;

    /** Konektory zdroje dat (přepsatelné v testech). */
    protected function connectors(): ImportConnectors
    {
        return ImportConnectors::fromConfig($this->config);
    }

    /** Plniče výchozích dat Shipardu; `null` = výchozí registr (test dává plniče nad vlastním seedem). */
    protected function standardFills(): ?StandardFills
    {
        return null;
    }

    /**
     * Nabídka cílů mapy pro pole s našeptávačem: hodnota `@klíč`, popisek
     * záznamu cílové tabulky.
     *
     * @return list<array{value: string, label: string}>
     */
    protected function targetOptions(string $table): array
    {
        return $table === '' ? [] : ($this->targets()?->options($table, $this->language) ?? []);
    }

    /** Název cílové tabulky pro člověka; neznámá tabulka zůstane jménem. */
    protected function tableName(string $table): string
    {
        return ($this->targets()?->tables()[$table] ?? null)?->name ?? $table;
    }

    /**
     * Cílové tabulky zdroje dat — formulář definice tabulek běžně nedostává,
     * načtou se z modulů s názvy v jazyce uživatele.
     */
    protected function targets(): ?TargetTables
    {
        if ($this->db === null || $this->dsConfig === null) {
            return null;
        }
        return $this->targetTables ??= TargetTables::forDataSource($this->db, $this->dsConfig, $this->tables, $this->language);
    }

    /** @return list<array{value: int|string, label: string}> */
    protected function enumOptions(string $cfgItem): array
    {
        $cfg = $this->config?->cfgItem($cfgItem);
        return is_array($cfg) ? EnumOptionsHelper::fromCfgData($cfg, 'enumString', $cfgItem) : [];
    }

    /** Název mapy podle konektoru; bez konektoru její id. */
    protected function mapName(string $kind, string $mapId): string
    {
        return $this->connectors()->map($kind, $mapId)?->nameIn($this->language) ?? $mapId;
    }

    /** @return array<string, mixed>|null */
    protected function row(string $table, int $id): ?array
    {
        return $id > 0 && $this->db !== null ? $this->db->fetchRow('SELECT * FROM %n WHERE [id] = %i', $table, $id) : null;
    }

    /**
     * Blok vlastností jen ke čtení — kontext záznamu nad poli formuláře.
     *
     * @param list<array{label: string, value: string}> $items
     * @return array<string, mixed>
     */
    protected static function properties(array $items): array
    {
        $items = array_values(array_filter($items, static fn (array $item): bool => $item['value'] !== ''));
        return ['type' => 'properties', 'groups' => [['items' => $items]]];
    }
}
