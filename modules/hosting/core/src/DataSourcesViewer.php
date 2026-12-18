<?php

declare(strict_types=1);

namespace Shipard\Module\Hosting\Core;

use Shipard\Core\Document\DocStateConfig;
use Shipard\Core\Server\ConversionRequest;
use Shipard\Core\Server\ConversionRequestException;
use Shipard\Core\Viewer\TableViewer;
use Shipard\Module\Hosting\Core\MailRouter\RouterIntakeReader;
use Shipard\Module\Hosting\Core\MailRouter\RouterReportStore;

/**
 * Hosting — zdroje dat (hosting_core_data_sources). Settings viewer,
 * tabulka je adminOnly (D9). Lifecycle mimo `active` se zobrazuje jako
 * badge (labely z cfgItem hosting.core.dsLifecycle). Názvy serverů se
 * dotahují druhým dotazem — buildViewGroupFilter/buildSearchCondition
 * neumí aliasy, JOIN by způsobil ambiguitu `docState`.
 *
 * Tab Pošta (#208 U22): příjem zdroje dat za 7 dní ze všech mail-routerů
 * (součet), čte `RouterIntakeReader`.
 *
 * Řádek se sekcí `conversion` (#191 D36) má v Přehledu skupinu Převod —
 * kód zdroje, přenos, nastavení a moduly, jak je požadavek nese.
 */
class DataSourcesViewer extends TableViewer
{
    protected ?string $docStatesCfgItem = 'core.system.docStatesArchive';

    private const LABELS_CFG_ITEM = 'hosting.core.viewerDetailLabels';

    private const LIFECYCLE_BADGE_CLASS = [
        'request'   => 'warning',
        'creating'  => 'info',
        'suspended' => 'danger',
        'failed'    => 'danger',
    ];

    /** @var array<int, string> */
    private array $serverNames = [];

    public function selectRows(?string $search, array $filters, int $pageNumber): array
    {
        $sql = 'SELECT `id`, `ds_id`, `name`, `web_id`, `server`, `url_app`,'
            . ' `lifecycle`, `docState`, `docStateMain`'
            . ' FROM `' . $this->table . '`';

        $conditions = [];
        $params = [];

        $viewGroup = 'active';
        foreach ($filters as $filter) {
            if ($filter['id'] === 'viewGroup') {
                $viewGroup = (string) $filter['value'];
            }
        }

        if ($viewGroup !== 'all') {
            [$vgSql, $vgParams] = $this->buildViewGroupFilter($this->docStatesCfgItem, $viewGroup);
            if ($vgSql !== '') {
                $conditions[] = $vgSql;
                $params = array_merge($params, $vgParams);
            }
        }

        if ($search !== null && $search !== '') {
            [$searchSql, $searchParams] = $this->buildSearchCondition(
                ['name', 'ds_id', 'web_id'],
                $search,
            );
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
        $this->serverNames = $this->fetchServerNames($rows);

        return $rows;
    }

    public function renderRow(array $rowData): array
    {
        $docState = (int) ($rowData['docState'] ?? 10);
        $stateStyle = $this->resolveStateStyle($docState);

        $t2 = [
            ['text' => (string) ($rowData['ds_id'] ?? ''), 'class' => 'muted'],
        ];
        $serverName = $this->serverNames[(int) ($rowData['server'] ?? 0)] ?? null;
        if ($serverName !== null) {
            $t2[] = ['text' => $serverName, 'class' => 'muted'];
        }
        $stateTag = $this->rowStateTag($docState);
        if ($stateTag !== null) {
            $t2[] = $stateTag;
        }

        $badges = [];
        $lifecycle = (string) ($rowData['lifecycle'] ?? 'active');
        if ($lifecycle !== 'active') {
            $badges[] = [
                'text'  => $this->resolveLifecycleLabel($lifecycle),
                'class' => self::LIFECYCLE_BADGE_CLASS[$lifecycle] ?? 'muted',
            ];
        }

        return [
            'id'         => (int) $rowData['id'],
            't1'         => (string) ($rowData['name'] ?? ''),
            't2'         => $t2,
            'i1'         => $badges !== [] ? $badges : null,
            'stateStyle' => $stateStyle,
        ];
    }

    protected function loadDetailRecord(int $recordId): ?array
    {
        return $this->db->fetchRow(
            'SELECT ds.*, srv.`name` AS `server_name`'
            . ' FROM `' . $this->table . '` AS ds'
            . ' LEFT JOIN `hosting_core_servers` AS srv ON srv.`id` = ds.`server`'
            . ' WHERE ds.`id` = %i',
            $recordId,
        );
    }

    protected function detailTabs(array $record): array
    {
        // Název je titulek hlavičky — Přehled ho neopakuje (#140 D26).
        $identity = [
            ['label' => $this->columnLabel('ds_id', 'Data source ID'), 'value' => (string) $record['ds_id']],
        ];
        if (!empty($record['web_id'])) {
            $identity[] = ['label' => $this->columnLabel('web_id', 'Web ID'), 'value' => (string) $record['web_id']];
        }
        $identity[] = [
            'label' => $this->columnLabel('language', 'Language'),
            'value' => $this->resolveCfgLabel('world.base.languages', (string) ($record['language'] ?? '')),
        ];
        $identity[] = [
            'label' => $this->columnLabel('country', 'Country'),
            'value' => $this->resolveCfgLabel('world.base.countries', (string) ($record['country'] ?? '')),
        ];

        $placement = [
            ['label' => $this->columnLabel('url_app', 'Application URL'), 'value' => (string) $record['url_app']],
            [
                'label' => $this->columnLabel('lifecycle', 'Lifecycle'),
                'value' => $this->resolveLifecycleLabel((string) ($record['lifecycle'] ?? 'active')),
            ],
        ];
        if (!empty($record['server_name'])) {
            $placement[] = ['label' => $this->columnLabel('server', 'Server'), 'value' => (string) $record['server_name']];
        }
        if (!empty($record['install_module'])) {
            $placement[] = ['label' => $this->columnLabel('install_module', 'Install module'), 'value' => (string) $record['install_module']];
        }
        if (!empty($record['owner'])) {
            $ownerRow = $this->db->fetchRow(
                'SELECT `full_name`, `login` FROM `core_system_users` WHERE `id` = %i',
                (int) $record['owner'],
            );
            if ($ownerRow !== null) {
                $ownerName = trim((string) ($ownerRow['full_name'] ?? ''));
                $placement[] = [
                    'label' => $this->columnLabel('owner', 'Owner'),
                    'value' => $ownerName !== '' ? $ownerName . ' (' . $ownerRow['login'] . ')' : (string) $ownerRow['login'],
                ];
            }
        }
        if (!empty($record['provision_error'])) {
            $placement[] = [
                'label' => $this->columnLabel('provision_error', 'Provisioning error'),
                'value' => (string) $record['provision_error'],
            ];
        }

        $groups = [
            ['title' => $this->sharedText('groupIdentity', 'Identity'), 'items' => $identity],
            [
                'title' => $this->detailText(self::LABELS_CFG_ITEM, 'groupPlacement', 'Placement'),
                'items' => $placement,
            ],
        ];
        $conversion = $this->conversionItems($record['conversion'] ?? null);
        if ($conversion !== []) {
            $groups[] = [
                'title' => $this->detailText(self::LABELS_CFG_ITEM, 'groupConversion', 'Conversion'),
                'items' => $conversion,
            ];
        }

        $tabs = [[
            'id'      => 'overview',
            'label'   => $this->defaultOverviewLabel(),
            'content' => ['type' => 'properties', 'groups' => $groups],
        ]];
        if (isset($this->tables[RouterReportStore::DAYS])) {
            $tabs[] = [
                'id'      => 'mail',
                'label'   => $this->detailTabLabel(self::LABELS_CFG_ITEM, 'dataSourceMail', 'Mail'),
                'content' => $this->mailContent((int) $record['id']),
            ];
        }
        return $tabs;
    }

    /**
     * Položky skupiny Převod ze sekce `conversion` řádku (#191 D36); řádek
     * bez sekce nemá žádné. Hodnotu mimo tvar ukáže, jak je uložená.
     *
     * @return list<array{label: string, value: string}>
     */
    private function conversionItems(mixed $stored): array
    {
        if ($stored === null || $stored === '') {
            return [];
        }
        try {
            $request = ConversionRequest::fromStored($stored);
        } catch (ConversionRequestException) {
            return [[
                'label' => $this->detailText(self::LABELS_CFG_ITEM, 'conversionInvalid', 'Invalid section'),
                'value' => is_string($stored) ? $stored : (string) json_encode($stored),
            ]];
        }

        $items = [
            ['label' => $this->detailText(self::LABELS_CFG_ITEM, 'conversionSource', 'Import source'), 'value' => $request->source],
            ['label' => $this->detailText(self::LABELS_CFG_ITEM, 'conversionTransport', 'Transport'), 'value' => $request->transport],
        ];
        if ($request->settings !== []) {
            $settings = [];
            foreach ($request->settings as $name => $value) {
                $settings[] = $name . ' = ' . $value;
            }
            $items[] = [
                'label' => $this->detailText(self::LABELS_CFG_ITEM, 'conversionSettings', 'Transport settings'),
                'value' => implode(', ', $settings),
            ];
        }
        $items[] = [
            'label' => $this->detailText(self::LABELS_CFG_ITEM, 'conversionModules', 'Modules to enable'),
            'value' => implode(', ', $request->modules),
        ];
        return $items;
    }

    /** Čas „teď“ pro okno 7 dní (přepisuje test). */
    protected function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable();
    }

    /**
     * Tab Pošta — příjem zdroje dat po dnech, součet ze všech routerů.
     *
     * @return array<string, mixed>
     */
    private function mailContent(int $dataSourceId): array
    {
        $days = (new RouterIntakeReader($this->db))->dataSourceDays($dataSourceId, RouterIntakeReader::window($this->now()));
        if ($days === []) {
            return [
                'type' => 'empty',
                'text' => $this->detailText(self::LABELS_CFG_ITEM, 'mailEmpty', 'No mail went through the mail routers to this data source in the last 7 days.'),
            ];
        }

        $table = RouterReportStore::DAYS;
        return ['type' => 'composite', 'blocks' => [
            [
                'type'    => 'table',
                'columns' => [
                    ['id' => 'day', 'label' => $this->columnLabel('day', 'Day', $table)],
                    ['id' => 'accepted', 'label' => $this->columnLabel('accepted', 'Accepted', $table), 'align' => 'right'],
                    ['id' => 'delivered', 'label' => $this->columnLabel('delivered', 'Delivered', $table), 'align' => 'right'],
                    ['id' => 'deadLetter', 'label' => $this->columnLabel('dead_letter', 'Dead letter', $table), 'align' => 'right'],
                ],
                'rows'    => array_map(fn (array $r): array => [
                    'day'        => $this->formatDate($r['day']) ?? $r['day'],
                    'accepted'   => (string) $r['accepted'],
                    'delivered'  => (string) $r['delivered'],
                    'deadLetter' => (string) $r['deadLetter'],
                ] + ($r['deadLetter'] > 0 ? ['_class' => 'error'] : []), $days),
            ],
            [
                'type' => 'hint',
                'text' => $this->detailText(
                    self::LABELS_CFG_ITEM,
                    'intakeHint',
                    'Days are UTC days. Delivered and dead letter count the messages received that day by their current state.',
                ),
            ],
        ]];
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, string>
     */
    private function fetchServerNames(array $rows): array
    {
        $ids = [];
        foreach ($rows as $row) {
            if (!empty($row['server'])) {
                $ids[(int) $row['server']] = true;
            }
        }
        if ($ids === []) {
            return [];
        }

        $names = [];
        $serverRows = $this->db->fetchAll(
            'SELECT `id`, `name` FROM `hosting_core_servers` WHERE `id` IN %in',
            array_keys($ids),
        );
        foreach ($serverRows as $row) {
            $names[(int) $row['id']] = (string) $row['name'];
        }
        return $names;
    }

    private function resolveStateStyle(int $docState): string
    {
        if ($this->config === null || $this->docStatesCfgItem === null) {
            return 'concept';
        }
        $cfg = DocStateConfig::fromCfgItem($this->config->cfgItem($this->docStatesCfgItem));
        return $cfg->getState($docState)['stateStyle'] ?? 'concept';
    }

    private function resolveLifecycleLabel(string $key): string
    {
        return $this->resolveCfgLabel('hosting.core.dsLifecycle', $key);
    }

    /** Lokalizovaný název položky cfgItemu; fallback na samotný kód. */
    private function resolveCfgLabel(string $cfgItemId, string $key): string
    {
        $cfg = $this->config?->cfgItem($cfgItemId);
        if (is_array($cfg) && isset($cfg[$key]['name'])) {
            return (string) $cfg[$key]['name'];
        }
        return $key;
    }
}
