<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Ui;

use Shipard\Core\Database\RecordLineage;
use Shipard\Core\Module\ModuleExtensionContext;
use Shipard\Core\Viewer\DetailExtension;
use Shipard\Module\Imports\Core\Connector\ImportConnectors;
use Shipard\Module\Imports\Core\Maps\MapStore;
use Shipard\Module\Imports\Core\Raw\RawRegistry;
use Shipard\Module\Imports\Core\Texts;

/**
 * Původ záznamu v detailu (#185 D70, U6): řádek, který do zdroje dat
 * převzal převodník, má v hlavičce štítek **Převzato převodem** a záložku
 * se zdrojem převodu, klíčem ve zdroji a odkazem na položku mapy.
 *
 * Týká se jen řádku, jehož `source_kind` je `import.<druh zdroje>` některého
 * zdroje převodu tohoto zdroje dat — původ z jiných cest (`aiExtraction`,
 * `import.ares`, `api`…) ani řádek bez původu štítek nemá. Jádro sloupce jen
 * nese; kreslí je tenhle doplněk.
 *
 * Registrace je per tabulka (`detailExtensions`), jedna třída pro všechny
 * tabulky s původem. Nic nezapisuje.
 */
class LineageDetailExtension implements DetailExtension
{
    public const TAB_ID = 'lineage';

    /** Viewer položek map — cíl odkazu (`open_viewer` se záznamem). */
    public const ENTRIES_VIEWER = 'imports.core.mapEntries';

    /** @var array<string, array<string, mixed>|null> původ záznamu — štítek i záložka ho čtou jednou */
    private array $resolved = [];

    public function tabs(string $table, array $record, ModuleExtensionContext $context): array
    {
        $lineage = $this->lineage($table, $record, $context);
        if ($lineage === null) {
            return [];
        }

        $source = $lineage['source'];
        $sourceName = trim((string) ($source['name'] ?? ''));
        $blocks = [[
            'type'   => 'properties',
            'groups' => [[
                'title' => $this->text($context, 'lineage.group', 'Record lineage'),
                'items' => [
                    [
                        'label' => $this->text($context, 'lineage.source', 'Import source'),
                        'value' => $sourceName !== '' ? $sourceName . ' (' . $source['code'] . ')' : (string) $source['code'],
                    ],
                    [
                        'label' => $this->text($context, 'lineage.key', 'Key in the source'),
                        'value' => $lineage['ref'],
                    ],
                ],
            ]],
        ]];

        $entry = $lineage['entry'];
        if ($entry !== null) {
            $map = ImportConnectors::fromConfig($context->config)
                ->map((string) $source['source_kind'], (string) $entry['map_id'])
                ?->nameIn($context->language) ?? (string) $entry['map_id'];
            $label = trim((string) ($entry['source_label'] ?? ''));
            $blocks[] = [
                'type'    => 'table',
                'columns' => [
                    ['id' => 'map', 'label' => $this->text($context, 'lineage.column.map', 'Map')],
                    ['id' => 'entry', 'label' => $this->text($context, 'lineage.column.entry', 'Map entry'), 'link' => true],
                ],
                'rows'    => [[
                    'map'     => $map,
                    'entry'   => $label !== '' ? $label : $lineage['ref'],
                    '_action' => [
                        'id'     => 'openMapEntry',
                        'kind'   => 'open_viewer',
                        'target' => ['viewerId' => self::ENTRIES_VIEWER, 'recordId' => (int) $entry['id']],
                    ],
                ]],
            ];
        }

        return [[
            'id'      => self::TAB_ID,
            'label'   => $this->text($context, 'lineage.tab', 'Import'),
            'content' => ['type' => 'composite', 'blocks' => $blocks],
        ]];
    }

    public function badges(string $table, array $record, ModuleExtensionContext $context): array
    {
        if ($this->lineage($table, $record, $context) === null) {
            return [];
        }
        return [['label' => $this->text($context, 'lineage.badge', 'Imported by conversion'), 'style' => 'neutral']];
    }

    /**
     * Původ záznamu, pokud ho dal převodník: zdroj převodu a položka mapy
     * (pokud ji jde dohledat podle mapy s cílovou tabulkou a klíče).
     *
     * @param array<string, mixed> $record
     * @return array{ref: string, source: array<string, mixed>, entry: array<string, mixed>|null}|null
     */
    private function lineage(string $table, array $record, ModuleExtensionContext $context): ?array
    {
        $id = (int) ($record['id'] ?? 0);
        if ($id <= 0) {
            return null;
        }
        $cacheKey = $table . ':' . $id;
        if (array_key_exists($cacheKey, $this->resolved)) {
            return $this->resolved[$cacheKey];
        }
        return $this->resolved[$cacheKey] = $this->resolve($table, $id, $record, $context);
    }

    /**
     * @param array<string, mixed> $record
     * @return array{ref: string, source: array<string, mixed>, entry: array<string, mixed>|null}|null
     */
    private function resolve(string $table, int $id, array $record, ModuleExtensionContext $context): ?array
    {
        if ($context->tableDef !== null && !RecordLineage::has($table, $context->tableDef)) {
            return null;
        }
        // Viewer smí záznam načíst vlastním dotazem bez sloupců původu.
        if (!array_key_exists(RecordLineage::KIND_COLUMN, $record) || !array_key_exists(RecordLineage::REF_COLUMN, $record)) {
            $record = $context->db->fetchRow(
                'SELECT %n, %n FROM %n WHERE [id] = %i',
                RecordLineage::KIND_COLUMN,
                RecordLineage::REF_COLUMN,
                $table,
                $id,
            ) ?? [];
        }
        $kind = (string) ($record[RecordLineage::KIND_COLUMN] ?? '');
        $ref = (string) ($record[RecordLineage::REF_COLUMN] ?? '');
        if ($ref === '' || !str_starts_with($kind, RecordLineage::IMPORT_PREFIX)) {
            return null;
        }
        $connectorKind = substr($kind, strlen(RecordLineage::IMPORT_PREFIX));

        // Zdroje převodu tohoto druhu — nejnovější první (D75: otevřený je
        // nejvýš jeden, starší jsou uzavřené převody téhož systému).
        $sources = $context->db->fetchAll(
            'SELECT [id], [code], [name], [source_kind] FROM %n WHERE [source_kind] = %s ORDER BY [id] DESC',
            RawRegistry::SOURCES,
            $connectorKind,
        );
        if ($sources === []) {
            return null;
        }
        $byId = [];
        foreach ($sources as $source) {
            $byId[(int) $source['id']] = $source;
        }

        $entry = $context->db->fetchRow(
            'SELECT e.[id], e.[source_label], m.[map_id], m.[source]'
            . ' FROM [' . MapStore::ENTRIES . '] e JOIN [' . MapStore::MAPS . '] m ON m.[id] = e.[map]'
            . ' WHERE m.[target_table] = %s AND e.[source_key] = %s AND m.[source] IN %in'
            . ' ORDER BY m.[source] DESC, e.[id] LIMIT 1',
            $table,
            $ref,
            array_keys($byId),
        );

        return [
            'ref'    => $ref,
            'source' => $entry !== null ? $byId[(int) $entry['source']] : $sources[0],
            'entry'  => $entry,
        ];
    }

    /** @param array<string, scalar> $params */
    private function text(ModuleExtensionContext $context, string $key, string $fallback, array $params = []): string
    {
        return Texts::t($context->config, $key, $fallback, $params);
    }
}
