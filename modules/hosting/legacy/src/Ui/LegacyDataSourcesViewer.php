<?php

declare(strict_types=1);

namespace Shipard\Module\Hosting\Legacy\Ui;

use Shipard\Core\Document\DocStateConfig;
use Shipard\Core\Viewer\TableViewer;
use Shipard\Module\Hosting\Legacy\Conversion\OpenConversion;
use Shipard\Module\Hosting\Legacy\LegacyKeys;
use Shipard\Module\Hosting\Legacy\LegacySystems;

/**
 * Staré zdroje dat (`hosting_legacy_data_sources`, #191 D22) — viewer
 * v Nastavení → Hosting, tabulka je `adminOnly`. Řádek nese systém,
 * `source_id`, `web_id` a stav poštovního klíče (žádný / nenasazený /
 * nasazený) odvozený z přítomnosti klíče a času potvrzení — **hodnotu
 * klíče nikdy** (ani seznam, ani detail). Texty z katalogu
 * `hosting.legacy.viewerDetailLabels`.
 *
 * Otevřený převod (#191 D38, {@see OpenConversion}): řádek má štítek
 * „Převádí se“ (jeden dotaz na stránku) a detail skupinu Převod s novým
 * zdrojem dat, stavem jeho založení a akcí, která ho otevře.
 */
class LegacyDataSourcesViewer extends TableViewer
{
    protected ?string $docStatesCfgItem = 'core.system.docStatesArchive';

    private const string LABELS_CFG_ITEM = 'hosting.legacy.viewerDetailLabels';

    /** Stavy založení nového zdroje dat — číselník jádra hostingu. */
    private const string LIFECYCLE_CFG_ITEM = 'hosting.core.dsLifecycle';

    /** @var array<int, array<string, mixed>> nové zdroje dat otevřených převodů stránky podle id */
    private array $openTargets = [];

    public function selectRows(?string $search, array $filters, int $pageNumber): array
    {
        $sql = 'SELECT `id`, `system`, `source_id`, `name`, `web_id`, `aliases`, `url_app`,'
            . ' (`mail_token` IS NOT NULL) AS `has_key`, `mail_key_deployed_at`, `conversion_ds`,'
            . ' `docState`, `docStateMain`'
            . ' FROM `' . $this->table . '`';

        $conditions = [];
        $params = [];

        $viewGroup = 'active';
        $system = '';
        foreach ($filters as $filter) {
            if ($filter['id'] === 'viewGroup') {
                $viewGroup = (string) $filter['value'];
            } elseif ($filter['id'] === 'system') {
                $system = (string) $filter['value'];
            }
        }

        if ($viewGroup !== 'all') {
            [$vgSql, $vgParams] = $this->buildViewGroupFilter($this->docStatesCfgItem, $viewGroup);
            if ($vgSql !== '') {
                $conditions[] = $vgSql;
                $params = array_merge($params, $vgParams);
            }
        }
        if ($system !== '') {
            $conditions[] = '`system` = %s';
            $params[] = $system;
        }

        if ($search !== null && $search !== '') {
            [$searchSql, $searchParams] = $this->buildSearchCondition(['name', 'source_id', 'web_id', 'aliases'], $search);
            if ($searchSql !== '') {
                $conditions[] = $searchSql;
                $params = array_merge($params, $searchParams);
            }
        }

        if ($conditions !== []) {
            $sql .= ' WHERE ' . implode(' AND ', $conditions);
        }
        $sql .= ' ORDER BY `docStateMain` ASC, `name` ASC, `id` ASC';

        [$offset, $limit] = $this->buildPaginationLimit($pageNumber);
        $sql .= ' LIMIT ' . $offset . ', ' . $limit;

        $rows = $this->db->fetchAll($sql, ...$params);
        $this->openTargets = OpenConversion::targets($this->db, array_column($rows, 'conversion_ds'));
        return $rows;
    }

    public function renderRow(array $rowData): array
    {
        $docState = (int) ($rowData['docState'] ?? 10);

        $t2 = [
            ['text' => $this->systems()->name((string) ($rowData['system'] ?? '')), 'class' => 'muted'],
            ['text' => (string) ($rowData['source_id'] ?? ''), 'class' => 'muted'],
        ];
        if (!empty($rowData['web_id'])) {
            $t2[] = ['text' => (string) $rowData['web_id'], 'class' => 'muted'];
        }
        $t2[] = $this->keyBadge($rowData);
        if (isset($this->openTargets[(int) ($rowData['conversion_ds'] ?? 0)])) {
            $t2[] = ['text' => $this->text('converting', 'converting'), 'class' => 'info'];
        }
        $stateTag = $this->rowStateTag($docState);
        if ($stateTag !== null) {
            $t2[] = $stateTag;
        }

        return [
            'id'         => (int) $rowData['id'],
            't1'         => (string) ($rowData['name'] ?? ''),
            't2'         => $t2,
            'stateStyle' => $this->resolveStateStyle($docState),
        ];
    }

    protected function loadDetailRecord(int $recordId): ?array
    {
        // Bez `mail_token` — klíč do detailu nepatří.
        return $this->db->fetchRow(
            'SELECT `id`, `system`, `source_id`, `name`, `web_id`, `aliases`, `url_app`, `source_server`,'
            . ' `admin_email`, `admin_name`, (`mail_token` IS NOT NULL) AS `has_key`, `mail_key_deployed_at`,'
            . ' `conversion_ds`, `conversion_started_at`, `created`, `modified`, `docState`, `docStateMain`'
            . ' FROM `' . $this->table . '` WHERE `id` = %i',
            $recordId,
        );
    }

    protected function detailTabs(array $record): array
    {
        // Název je titulek hlavičky — Přehled ho neopakuje (#140 D26).
        $identity = [
            ['label' => $this->columnLabel('system', 'System'), 'value' => $this->systems()->name((string) ($record['system'] ?? ''))],
            ['label' => $this->columnLabel('source_id', 'ID in the source system'), 'value' => (string) ($record['source_id'] ?? '')],
        ];
        if (!empty($record['web_id'])) {
            $identity[] = ['label' => $this->columnLabel('web_id', 'Web ID'), 'value' => (string) $record['web_id']];
        }
        if (!empty($record['aliases'])) {
            $identity[] = ['label' => $this->columnLabel('aliases', 'Aliases'), 'value' => implode(', ', LegacyKeys::parseAliases($record['aliases']))];
        }

        $placement = [
            ['label' => $this->columnLabel('url_app', 'Application URL'), 'value' => (string) ($record['url_app'] ?? '')],
        ];
        if (!empty($record['source_server'])) {
            $placement[] = ['label' => $this->columnLabel('source_server', 'Source server'), 'value' => (string) $record['source_server']];
        }

        $admin = [];
        if (!empty($record['admin_name'])) {
            $admin[] = ['label' => $this->columnLabel('admin_name', 'Administrator'), 'value' => (string) $record['admin_name']];
        }
        if (!empty($record['admin_email'])) {
            $admin[] = ['label' => $this->columnLabel('admin_email', 'Administrator e-mail'), 'value' => (string) $record['admin_email']];
        }

        $mailKey = [
            ['label' => $this->text('mailKeyState', 'State'), 'value' => $this->keyStateText($record)],
        ];
        if (!empty($record['mail_key_deployed_at'])) {
            $mailKey[] = [
                'label' => $this->columnLabel('mail_key_deployed_at', 'Deployed'),
                'value' => $this->formatDateTime($record['mail_key_deployed_at']) ?? '',
            ];
        }

        $groups = [
            ['title' => $this->sharedText('groupIdentity', 'Identity'), 'items' => $identity],
            ['title' => $this->text('groupPlacement', 'Placement'), 'items' => $placement],
        ];
        if ($admin !== []) {
            $groups[] = ['title' => $this->text('groupAdmin', 'Administrator in the legacy system'), 'items' => $admin];
        }
        $groups[] = ['title' => $this->text('groupMailKey', 'Mail key'), 'items' => $mailKey];
        $conversion = $this->conversionItems($record);
        if ($conversion !== []) {
            $groups[] = ['title' => $this->text('groupConversion', 'Conversion'), 'items' => $conversion];
        }

        return [[
            'id'      => 'overview',
            'label'   => $this->defaultOverviewLabel(),
            'content' => ['type' => 'properties', 'groups' => $groups],
        ]];
    }

    /**
     * Otevřený převod: akce, která otevře nový zdroj dat v evidenci hostingu.
     */
    protected function detailActions(array $record): array
    {
        $target = OpenConversion::of($this->db, $record);
        if ($target === null) {
            return [];
        }
        return [[
            'id'      => 'hosting.legacy.openConversionTarget',
            'label'   => $this->text('openConversionTarget', 'Open the new data source'),
            'kind'    => 'open_detail',
            'variant' => 'secondary',
            'target'  => ['viewerId' => OpenConversion::TARGET_VIEWER, 'recordId' => (int) $target['id']],
        ]];
    }

    /**
     * Položky skupiny Převod — jen u řádku s otevřeným převodem.
     *
     * @param array<string, mixed> $record
     * @return list<array{label: string, value: string}>
     */
    private function conversionItems(array $record): array
    {
        $target = OpenConversion::of($this->db, $record);
        if ($target === null) {
            return [];
        }
        $items = [
            ['label' => $this->columnLabel('conversion_ds', 'New data source'), 'value' => (string) ($target['name'] ?? '')],
            ['label' => $this->text('conversionDsId', 'Data source ID'), 'value' => (string) ($target['ds_id'] ?? '')],
        ];
        if (!empty($target['web_id'])) {
            $items[] = ['label' => $this->text('conversionWebId', 'Web ID of the new data source'), 'value' => (string) $target['web_id']];
        }
        $items[] = [
            'label' => $this->text('conversionLifecycle', 'Provisioning'),
            'value' => $this->lifecycleLabel((string) ($target['lifecycle'] ?? '')),
        ];
        if (!empty($target['provision_error'])) {
            $items[] = ['label' => $this->text('conversionError', 'Provisioning error'), 'value' => (string) $target['provision_error']];
        }
        if (!empty($record['conversion_started_at'])) {
            $items[] = [
                'label' => $this->columnLabel('conversion_started_at', 'Conversion started'),
                'value' => $this->formatDateTime($record['conversion_started_at']) ?? '',
            ];
        }
        return $items;
    }

    private function lifecycleLabel(string $lifecycle): string
    {
        $cfg = $this->config?->cfgItem(self::LIFECYCLE_CFG_ITEM);
        $name = is_array($cfg) ? ($cfg[$lifecycle]['name'] ?? null) : null;
        return is_string($name) && $name !== '' ? $name : $lifecycle;
    }

    public function getFilters(): array
    {
        return [[
            'id'      => 'system',
            'label'   => $this->text('filterSystem', 'System'),
            'type'    => 'select',
            'options' => $this->systems()->options(),
        ]];
    }

    /** @param array<string, mixed> $row */
    private function keyBadge(array $row): array
    {
        if (!(bool) ($row['has_key'] ?? false)) {
            return ['text' => $this->text('keyNone', 'no mail key'), 'class' => 'muted'];
        }
        if (empty($row['mail_key_deployed_at'])) {
            return ['text' => $this->text('keyPending', 'mail key not deployed'), 'class' => 'warning'];
        }
        return ['text' => $this->text('keyDeployed', 'mail key deployed'), 'class' => 'success'];
    }

    /** @param array<string, mixed> $row */
    private function keyStateText(array $row): string
    {
        if (!(bool) ($row['has_key'] ?? false)) {
            return $this->text('keyNone', 'no mail key');
        }
        if (empty($row['mail_key_deployed_at'])) {
            return $this->text('keyPending', 'mail key not deployed');
        }
        return $this->text('keyDeployed', 'mail key deployed');
    }

    private function resolveStateStyle(int $docState): string
    {
        if ($this->config === null || $this->docStatesCfgItem === null) {
            return 'concept';
        }
        $cfg = DocStateConfig::fromCfgItem($this->config->cfgItem($this->docStatesCfgItem));
        return $cfg->getState($docState)['stateStyle'] ?? 'concept';
    }

    private function systems(): LegacySystems
    {
        return LegacySystems::fromConfig($this->config);
    }

    /** @param array<string, scalar> $params */
    private function text(string $key, string $englishFallback, array $params = []): string
    {
        return $this->detailText(self::LABELS_CFG_ITEM, $key, $englishFallback, $params);
    }
}
