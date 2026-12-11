<?php

declare(strict_types=1);

namespace Shipard\Module\Hosting\Core;

use Shipard\Core\Document\DocStateConfig;
use Shipard\Core\Viewer\TableViewer;
use Shipard\Module\Hosting\Core\Alerts\RouterSilentCheck;
use Shipard\Module\Hosting\Core\MailRouter\RouterIntakeReader;
use Shipard\Module\Hosting\Core\MailRouter\RouterReportStore;
use Shipard\Module\Hosting\Core\MailRouter\RouterSnapshot;

/**
 * Hosting — mail-routery (hosting_core_mail_routers). Settings viewer,
 * tabulka je adminOnly (D9) — přístup hlídá TableAccessGuard.
 *
 * Report routeru (#208 U22): štítek stáří posledního reportu v řádku
 * (do 15 min zelený, jinak varování), tab Stav se snímkem posledního
 * reportu (čte jen `RouterSnapshot`) a tab Příjem s denními počty za 7 dní
 * (`RouterIntakeReader`).
 */
class MailRoutersViewer extends TableViewer
{
    private const LABELS_CFG_ITEM = 'hosting.core.viewerDetailLabels';

    protected ?string $docStatesCfgItem = 'core.system.docStatesArchive';

    public function selectRows(?string $search, array $filters, int $pageNumber): array
    {
        $sql = 'SELECT `id`, `name`, `domains`, `api_key_prefix`, `last_seen`, `last_report_at`, `docState`, `docStateMain`'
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
            [$searchSql, $searchParams] = $this->buildSearchCondition(['name', 'domains'], $search);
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

        return $this->db->fetchAll($sql, ...$params);
    }

    public function renderRow(array $rowData): array
    {
        $docState = (int) ($rowData['docState'] ?? 10);
        $stateStyle = $this->resolveStateStyle($docState);

        $t2 = [
            ['text' => (string) ($rowData['domains'] ?? ''), 'class' => 'muted'],
        ];
        $hasKey = ($rowData['api_key_prefix'] ?? null) !== null;
        $t2[] = $hasKey
            ? ['text' => $this->text('rowKeySet', 'key: set'), 'class' => 'success']
            : ['text' => $this->text('rowKeyMissing', 'key: missing'), 'class' => 'warning'];
        $t2[] = $this->reportAgeTag($rowData);
        $stateTag = $this->rowStateTag($docState);
        if ($stateTag !== null) {
            $t2[] = $stateTag;
        }

        return [
            'id'         => (int) $rowData['id'],
            't1'         => (string) ($rowData['name'] ?? ''),
            't2'         => $t2,
            'stateStyle' => $stateStyle,
        ];
    }

    protected function loadDetailRecord(int $recordId): ?array
    {
        return $this->db->fetchRow(
            'SELECT * FROM `' . $this->table . '` WHERE `id` = %i',
            $recordId,
        );
    }

    protected function detailTabs(array $record): array
    {
        $items = [
            ['label' => $this->columnLabel('name', 'Name'), 'value' => (string) $record['name']],
            ['label' => $this->columnLabel('domains', 'Domains'), 'value' => (string) $record['domains']],
            [
                'label' => $this->text('apiKey', 'API key'),
                'value' => ($record['api_key_prefix'] ?? null) !== null
                    ? $this->text('apiKeySet', 'set ({prefix}…)', ['prefix' => $record['api_key_prefix']])
                    : $this->text('apiKeyMissing', 'missing'),
            ],
        ];
        if (!empty($record['last_seen'])) {
            $items[] = ['label' => $this->columnLabel('last_seen', 'Last seen'), 'value' => $this->formatDateTime($record['last_seen']) ?? ''];
        }
        if (!empty($record['note'])) {
            $items[] = ['label' => $this->columnLabel('note', 'Note'), 'value' => (string) $record['note']];
        }

        $tabs = [[
            'id'      => 'overview',
            'label'   => $this->defaultOverviewLabel(),
            'content' => [
                'type'   => 'properties',
                'groups' => [['title' => $this->text('groupMailRouter', 'Mail router'), 'items' => $items]],
            ],
        ]];
        // Bez ds-upgrade (sloupce a tabulky reportu chybí) jen Přehled.
        if (!array_key_exists('last_report_at', $record) || !isset($this->tables[RouterReportStore::DAYS])) {
            return $tabs;
        }
        $tabs[] = [
            'id'      => 'state',
            'label'   => $this->detailTabLabel(self::LABELS_CFG_ITEM, 'routerState', 'Status'),
            'content' => $this->stateContent(RouterSnapshot::fromRow($record)),
        ];
        $tabs[] = [
            'id'      => 'intake',
            'label'   => $this->detailTabLabel(self::LABELS_CFG_ITEM, 'routerIntake', 'Intake'),
            'content' => $this->intakeContent((int) $record['id']),
        ];
        return $tabs;
    }

    /** Čas „teď“ pro stáří reportu (přepisuje test). */
    protected function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable();
    }

    /**
     * Štítek stáří posledního reportu v řádku seznamu.
     *
     * @param array<string, mixed> $rowData
     * @return array{text: string, class: string}
     */
    private function reportAgeTag(array $rowData): array
    {
        $age = RouterSnapshot::reportAge($rowData, $this->now());
        if ($age === null) {
            return ['text' => $this->text('rowReportNever', 'no report'), 'class' => 'warning'];
        }
        return [
            'text'  => $this->text('rowReportAge', 'report {age}', ['age' => $this->agoText($age)]),
            'class' => $age <= RouterSilentCheck::SILENT_AFTER_SEC ? 'success' : 'warning',
        ];
    }

    /**
     * Tab Stav — snímek posledního reportu.
     *
     * @return array<string, mixed>
     */
    private function stateContent(RouterSnapshot $snapshot): array
    {
        if (!$snapshot->hasReport()) {
            return ['type' => 'notice', 'tone' => 'info', 'text' => $this->text('reportNone', 'The router has not sent a report yet.')];
        }

        $blocks = [];
        $age = (int) $snapshot->ageSeconds($this->now());
        if ($age > RouterSilentCheck::SILENT_AFTER_SEC) {
            $blocks[] = [
                'type' => 'notice',
                'tone' => 'warning',
                'text' => $this->text('reportStale', 'The last report is older than 15 minutes, the values may be out of date.'),
            ];
        }

        $never = $this->text('valueNever', 'never');
        $unknown = $this->text('valueUnknown', 'unknown');
        $blocks[] = [
            'type'   => 'properties',
            'groups' => [
                ['title' => $this->text('groupReport', 'Report'), 'items' => [
                    [
                        'label' => $this->text('reportReceived', 'Received'),
                        'value' => $this->localTime($snapshot->reportedAt()) . ' (' . $this->agoText($age) . ')',
                    ],
                    [
                        'label' => $this->text('reportGenerated', 'Generated by router'),
                        'value' => $snapshot->generatedAt !== null ? $this->isoTime($snapshot->generatedAt) : $unknown,
                    ],
                ]],
                ['title' => $this->text('groupRouter', 'Router'), 'items' => [
                    ['label' => $this->text('routerVersion', 'Version'), 'value' => $snapshot->version ?? $unknown],
                    ['label' => $this->text('routerRevision', 'Commit'), 'value' => $snapshot->revision ?? $unknown],
                    [
                        'label' => $this->text('routerSchema', 'Database schema'),
                        'value' => $snapshot->schemaVersion !== null ? (string) $snapshot->schemaVersion : $unknown,
                    ],
                ]],
                ['title' => $this->text('groupQueue', 'Queue'), 'items' => [
                    ['label' => $this->text('queuePending', 'Pending'), 'value' => (string) $snapshot->pending],
                    ['label' => $this->text('queueInFlight', 'In progress'), 'value' => (string) $snapshot->inFlight],
                    ['label' => $this->text('queueInFlightStale', 'Stuck in progress'), 'value' => (string) $snapshot->inFlightStale],
                    ['label' => $this->text('queueDeadLetter', 'Dead letter'), 'value' => (string) $snapshot->deadLetter],
                    [
                        'label' => $this->text('queueOldest', 'Oldest pending'),
                        'value' => $snapshot->oldestPendingAge !== null
                            ? $this->text('valueMinutes', '{n} min', ['n' => intdiv($snapshot->oldestPendingAge, 60)])
                            : '—',
                    ],
                ]],
                ['title' => $this->text('groupLookup', 'Lookup'), 'items' => [
                    ['label' => $this->text('lookupValid', 'Valid'), 'value' => $this->yesNoText($snapshot->lookupValid)],
                    ['label' => $this->text('lookupHosts', 'Domains'), 'value' => (string) $snapshot->lookupHosts],
                    ['label' => $this->text('lookupDataSources', 'Data sources'), 'value' => (string) $snapshot->lookupDataSources],
                    ['label' => $this->text('lookupSync', 'Sync configured'), 'value' => $this->yesNoText($snapshot->lookupSyncConfigured)],
                    [
                        'label' => $this->text('lookupLastSync', 'Last successful sync'),
                        'value' => $snapshot->lookupLastSyncOkAt !== null ? $this->localTime($snapshot->lookupLastSyncOkAt) : $never,
                    ],
                    [
                        'label' => $this->text('lookupChanged', 'Changed'),
                        'value' => $snapshot->lookupChangedAt !== null ? $this->localTime($snapshot->lookupChangedAt) : $unknown,
                    ],
                ]],
            ],
        ];

        $rows = [];
        foreach ($snapshot->services as $service => $state) {
            $row = ['service' => $service, 'state' => $state];
            if ($state !== 'active') {
                $row['_class'] = 'error';
            }
            $rows[] = $row;
        }
        if ($rows !== []) {
            $blocks[] = ['type' => 'heading', 'text' => $this->text('headingServices', 'Services')];
            $blocks[] = [
                'type'    => 'table',
                'columns' => [
                    ['id' => 'service', 'label' => $this->text('colService', 'Service')],
                    ['id' => 'state', 'label' => $this->text('colState', 'State')],
                ],
                'rows'    => $rows,
            ];
        }

        return ['type' => 'composite', 'blocks' => $blocks];
    }

    /**
     * Tab Příjem — den × zdroj dat a odmítnutí za posledních 7 dní.
     *
     * @return array<string, mixed>
     */
    private function intakeContent(int $routerId): array
    {
        $reader = new RouterIntakeReader($this->db);
        $window = RouterIntakeReader::window($this->now());
        $days = $reader->routerDays($routerId, $window);
        $refusals = $reader->routerRefusals($routerId, $window);

        $daysTable = RouterReportStore::DAYS;
        $refusalsTable = RouterReportStore::REFUSALS;
        $blocks = [['type' => 'heading', 'text' => $this->text('headingIntake', 'Intake by data source')]];
        if ($days === []) {
            $blocks[] = ['type' => 'empty', 'text' => $this->text('intakeEmpty', 'The router reported no mail for data sources in the last 7 days.')];
        } else {
            $blocks[] = [
                'type'    => 'table',
                'columns' => [
                    ['id' => 'day', 'label' => $this->columnLabel('day', 'Day', $daysTable)],
                    ['id' => 'dataSource', 'label' => $this->columnLabel('data_source', 'Data source', $daysTable)],
                    ['id' => 'accepted', 'label' => $this->columnLabel('accepted', 'Accepted', $daysTable), 'align' => 'right'],
                    ['id' => 'delivered', 'label' => $this->columnLabel('delivered', 'Delivered', $daysTable), 'align' => 'right'],
                    ['id' => 'deadLetter', 'label' => $this->columnLabel('dead_letter', 'Dead letter', $daysTable), 'align' => 'right'],
                ],
                'rows'    => array_map(fn (array $r): array => [
                    'day'        => $this->formatDate($r['day']) ?? $r['day'],
                    'dataSource' => $r['dsName'],
                    'accepted'   => (string) $r['accepted'],
                    'delivered'  => (string) $r['delivered'],
                    'deadLetter' => (string) $r['deadLetter'],
                ] + ($r['deadLetter'] > 0 ? ['_class' => 'error'] : []), $days),
            ];
        }

        $blocks[] = ['type' => 'heading', 'text' => $this->text('headingRefusals', 'Refusals')];
        if ($refusals === []) {
            $blocks[] = ['type' => 'empty', 'text' => $this->text('refusalsEmpty', 'No refusals in the last 7 days.')];
        } else {
            $blocks[] = [
                'type'    => 'table',
                'columns' => [
                    ['id' => 'day', 'label' => $this->columnLabel('day', 'Day', $refusalsTable)],
                    ['id' => 'verdict', 'label' => $this->columnLabel('verdict', 'Verdict', $refusalsTable)],
                    ['id' => 'reason', 'label' => $this->columnLabel('reason', 'Reason', $refusalsTable)],
                    ['id' => 'count', 'label' => $this->columnLabel('count', 'Count', $refusalsTable), 'align' => 'right'],
                ],
                'rows'    => array_map(fn (array $r): array => [
                    'day'     => $this->formatDate($r['day']) ?? $r['day'],
                    'verdict' => $this->verdictLabel($r['verdict']),
                    'reason'  => $r['reason'],
                    'count'   => (string) $r['count'],
                ], $refusals),
            ];
        }

        $blocks[] = [
            'type' => 'hint',
            'text' => $this->text('intakeHint', 'Days are UTC days. Delivered and dead letter count the messages received that day by their current state.'),
        ];
        return ['type' => 'composite', 'blocks' => $blocks];
    }

    /** Relativní čas ze sdílených textů („před 5 min“). */
    private function agoText(int $seconds): string
    {
        $seconds = max(0, $seconds);
        if ($seconds < 60) {
            return $this->sharedText('justNow', 'just now');
        }
        if ($seconds < 3600) {
            return $this->sharedText('agoMinutes', '{n} min ago', ['n' => intdiv($seconds, 60)]);
        }
        if ($seconds < 86400) {
            return $this->sharedText('agoHours', '{n} h ago', ['n' => intdiv($seconds, 3600)]);
        }
        return $this->sharedText('agoDays', '{n} d ago', ['n' => intdiv($seconds, 86400)]);
    }

    /** Čas v časové zóně hostingu na minuty. */
    private function localTime(?\DateTimeImmutable $time): string
    {
        if ($time === null) {
            return '';
        }
        $local = $time->setTimezone(new \DateTimeZone(date_default_timezone_get()));
        return $this->formatDateTime($local->format('Y-m-d H:i:s')) ?? '';
    }

    /** Čas ISO 8601 z reportu (s časovou zónou) jako čas hostingu. */
    private function isoTime(string $value): string
    {
        try {
            return $this->localTime(new \DateTimeImmutable($value));
        } catch (\Exception) {
            return $value;
        }
    }

    private function verdictLabel(string $verdict): string
    {
        $cfg = $this->config?->cfgItem('hosting.core.routerVerdicts');
        return is_array($cfg) && isset($cfg[$verdict]['name']) ? (string) $cfg[$verdict]['name'] : $verdict;
    }

    /** @param array<string, scalar> $params */
    private function text(string $key, string $englishFallback, array $params = []): string
    {
        return $this->detailText(self::LABELS_CFG_ITEM, $key, $englishFallback, $params);
    }

    private function resolveStateStyle(int $docState): string
    {
        if ($this->config === null || $this->docStatesCfgItem === null) {
            return 'concept';
        }
        $cfg = DocStateConfig::fromCfgItem($this->config->cfgItem($this->docStatesCfgItem));
        return $cfg->getState($docState)['stateStyle'] ?? 'concept';
    }
}
