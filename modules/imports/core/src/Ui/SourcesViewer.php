<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Ui;

use Shipard\Core\Database\SearchCondition;
use Shipard\Core\Logging\ErrorLogger;
use Shipard\Core\Viewer\Detail\DetailHeader;
use Shipard\Module\Imports\Core\Maps\EntryProposer;
use Shipard\Module\Imports\Core\Maps\MapStore;
use Shipard\Module\Imports\Core\Maps\SourceYears;
use Shipard\Module\Imports\Core\Overview\ConversionStatus;
use Shipard\Module\Imports\Core\Overview\MapCounts;
use Shipard\Module\Imports\Core\Overview\NextStep;
use Shipard\Module\Imports\Core\Raw\ByteSize;
use Shipard\Module\Imports\Core\Raw\RawRegistry;
use Shipard\Module\Imports\Core\Raw\SnapshotState;
use Shipard\Module\Imports\Core\Raw\SourceCode;
use Shipard\Module\Imports\Core\Raw\TableColumns;
use Shipard\Module\Imports\Core\Transport\ImportSourceSettings;
use Shipard\Module\Imports\Core\Transport\ImportTransports;
use Shipard\Module\Imports\Core\Transport\PairingResolver;
use Shipard\Module\Imports\Core\Transport\ResolvedPairing;

/**
 * Zdroje převodu (sekce Import dat, #185 D32, D33, D40): cizí systémy, ze
 * kterých se do zdroje dat převádí. Detail zdroje je **přehled převodu**:
 *
 * - *Přehled* — jedno upozornění „Další krok“ ({@see NextStep}) a souhrn
 *   stavu (snímek, přílohy, tajemství, konektor, přenos, období, mapy),
 * - *Roky* — roky zdroje z konektoru s počty dokladů a vyznačením
 *   převáděných,
 * - *Mapy* — každá mapa s politikou a počty položek podle stavu a návrhu,
 * - *Snímky* — historie načtení.
 *
 * Stav čte {@see ConversionStatus} z evidence; do surové vrstvy sahá jen
 * čtení roků zdroje a jeho chyba detail neshodí. Párování se vzdáleným
 * zdrojem (#185 D54) se jen čte z `main.json` — zapisuje ho `shpd-ds
 * raw-source`.
 */
class SourcesViewer extends ImportsViewerBase
{
    public const string MAPS_VIEWER = 'imports.core.maps';

    private const string STATES = 'imports.core.sourceStates';
    private const string SNAPSHOT_STATES = 'imports.core.snapshotStates';
    private const string ATT_STATES = 'imports.core.attStates';
    private const string PROPOSERS = 'imports.core.entryProposers';

    public function selectRows(?string $search, array $filters, int $pageNumber): array
    {
        $sql = 'SELECT s.*, sn.`snapshot_at` AS `active_snapshot_at`,'
            . ' (SELECT COUNT(*) FROM `' . MapStore::MAPS . '` m WHERE m.`source` = s.`id`) AS `maps_count`'
            . ' FROM `' . $this->table . '` s'
            . ' LEFT JOIN `' . RawRegistry::SNAPSHOTS . '` sn ON sn.`source` = s.`id` AND sn.`state` = %s';
        $params = [SnapshotState::Active->value];

        if ($search !== null && $search !== '') {
            [$searchSql, $searchParams] = SearchCondition::anyContains(['s.`code`', 's.`name`'], $search);
            if ($searchSql !== '') {
                $sql .= ' WHERE ' . $searchSql;
                $params = array_merge($params, $searchParams);
            }
        }
        $sql .= ' ORDER BY s.`code`';
        [$offset, $limit] = $this->buildPaginationLimit($pageNumber);
        $sql .= ' LIMIT ' . $offset . ', ' . $limit;

        return $this->db->fetchAll($sql, ...$params);
    }

    public function renderRow(array $rowData): array
    {
        $state = (string) ($rowData['state'] ?? '');
        $stateStyle = $this->enumStyle(self::STATES, $state);

        $t2 = [['text' => (string) $rowData['code'], 'class' => 'muted']];
        $t2[] = ['text' => $this->enumLabel(self::STATES, $state), 'class' => $this->rowStateClass($stateStyle)];
        if (!$this->connectors()->has((string) $rowData['source_kind'])) {
            $t2[] = ['text' => $this->text('source.noConnector', 'connector missing'), 'class' => 'danger'];
        }

        $snapshot = $this->formatDateTime($rowData['active_snapshot_at'] ?? null);
        $t3 = [$snapshot !== null
            ? $this->text('source.snapshotOf', 'Snapshot of {date}', ['date' => $snapshot])
            : $this->text('source.noSnapshot', 'No active snapshot')];
        $t3[] = $this->text('source.mapsCount', 'Maps: {count}', ['count' => (int) ($rowData['maps_count'] ?? 0)]);

        return [
            'id'         => (int) $rowData['id'],
            't1'         => $this->title($rowData),
            't2'         => $t2,
            't3'         => implode(' • ', $t3),
            'stateStyle' => $stateStyle,
        ];
    }

    protected function detailHeader(array $record): DetailHeader
    {
        $title = $this->title($record);
        $code = (string) $record['code'];
        return new DetailHeader($title, $title !== $code ? $code : null);
    }

    protected function detailBadges(array $record): array
    {
        $state = (string) ($record['state'] ?? '');
        return [['label' => $this->enumLabel(self::STATES, $state), 'style' => $this->enumStyle(self::STATES, $state)]];
    }

    protected function detailTabs(array $record): array
    {
        $status = ConversionStatus::load($this->db, $this->connectors(), $record);
        [$years, $yearsFailed] = $this->loadYears($record);

        return [
            $this->overviewTab($record, $status, $years),
            ['id' => 'years', 'label' => $this->text('tab.years', 'Years'), 'content' => $this->yearsContent($record, $years, $yearsFailed)],
            ['id' => 'maps', 'label' => $this->text('tab.maps', 'Maps'), 'content' => $this->mapsContent((string) $record['source_kind'], $status)],
            ['id' => 'snapshots', 'label' => $this->text('tab.snapshots', 'Snapshots'), 'content' => $this->snapshotsTable((int) $record['id'])],
        ];
    }

    // ── Přehled ────────────────────────────────────────────────────────────

    /**
     * @param array<string, mixed> $record
     * @param SourceYears|null $years roky zdroje, jsou-li k mání — první rok se vypíše názvem
     * @return array<string, mixed>
     */
    private function overviewTab(array $record, ConversionStatus $status, ?SourceYears $years): array
    {
        $snapshots = RawRegistry::SNAPSHOTS;
        $active = $status->snapshot;
        $kind = (string) $record['source_kind'];
        $convertFrom = self::day($record['convert_from'] ?? null);

        $snapshot = [];
        $attachments = [];
        $secrets = [];
        if ($active !== null) {
            $this->addItem($snapshot, $this->columnLabel('snapshot_at', 'Snapshot time', $snapshots), $this->formatDateTime($active['snapshot_at'] ?? null));
            $this->addItem($snapshot, $this->columnLabel('loaded_at', 'Loaded at', $snapshots), $this->formatDateTime($active['loaded_at'] ?? null));
            if ($active['tables_count'] !== null) {
                $this->addItem($snapshot, $this->columnLabel('tables_count', 'Tables', $snapshots), $this->count((int) $active['tables_count']));
            }
            if ($active['rows_total'] !== null) {
                $this->addItem($snapshot, $this->columnLabel('rows_total', 'Rows', $snapshots), $this->count((int) $active['rows_total']));
            }
            if ($active['db_bytes'] !== null) {
                $this->addItem($snapshot, $this->columnLabel('db_bytes', 'Database size', $snapshots), ByteSize::format((int) $active['db_bytes']));
            }

            $this->addItem($attachments, $this->columnLabel('att_state', 'Attachments state', $snapshots), $this->enumLabel(self::ATT_STATES, (string) $active['att_state']));
            $this->addItem($attachments, $this->columnLabel('att_checked_at', 'Attachments checked at', $snapshots), $this->formatDateTime($active['att_checked_at'] ?? null));

            $redacted = TableColumns::fromJson($active['redacted'] ?? null);
            $this->addItem($secrets, $this->text('secrets.redaction', 'Redaction'), match (true) {
                $redacted === null => $this->text('secrets.notRun', 'Not run'),
                $redacted === [] => $this->text('secrets.nothing', 'Nothing to redact'),
                default => $this->text('secrets.redacted', 'Columns: {columns}, tables: {tables}', [
                    'columns' => TableColumns::count($redacted),
                    'tables'  => count($redacted),
                ]),
            });
            $this->addItem(
                $secrets,
                $this->columnLabel('secret_like_columns', 'Columns that look like secrets', $snapshots),
                $this->count(TableColumns::count(TableColumns::fromJson($active['secret_like_columns'] ?? null) ?? [])),
            );
        }

        $connector = [];
        $this->addItem($connector, $this->columnLabel('source_kind', 'Source kind'), $status->hasConnector
            ? $kind
            : $this->text('connector.missing', '{kind} — connector missing', ['kind' => $kind]));

        $pairing = $this->pairingOf($record);
        $transfer = [];
        if ($pairing === null) {
            $this->addItem($transfer, $this->text('transfer.type', 'Transport type'), $this->text('transfer.manual', 'manual loading (shpd-ds raw-load)'));
        } else {
            $this->addItem($transfer, $this->text('transfer.type', 'Transport type'), $pairing->transportType ?? $this->text('transfer.invalid', 'invalid item in config/main.json'));
            foreach ($pairing->settings as $name => $value) {
                $this->addItem($transfer, $name === 'remote' ? $this->text('transfer.remote', 'Remote server') : (string) $name, $value);
            }
            if (!$pairing->usable()) {
                $this->addItem($transfer, $this->text('transfer.state', 'Pairing'), $this->text('transfer.unusable', 'cannot be used — shpd-ds raw-source list says why'));
            }
        }

        $source = [];
        $this->addItem($source, $this->columnLabel('source_ext_id', 'Source ID'), (string) ($record['source_ext_id'] ?? ''));
        $this->addItem($source, $this->columnLabel('locked_at', 'Locked at'), $this->formatDateTime($record['locked_at'] ?? null));
        $this->addItem($source, $this->columnLabel('locked_by', 'Locked by'), (string) ($record['locked_by'] ?? ''));

        $period = [];
        $firstYear = trim((string) ($record['first_fiscal_year'] ?? ''));
        $this->addItem($period, $this->columnLabel('first_fiscal_year', 'First converted year'), $years?->find($firstYear)?->name ?? $firstYear);
        if ($active !== null) {
            $this->addItem($period, $this->text('period.converted', 'Converted period'), $this->text('period.range', '{from} → {to}', [
                'from' => $convertFrom !== null ? (string) $this->formatDate($convertFrom) : $this->text('period.wholeHistory', 'the whole history'),
                'to'   => (string) $this->formatDate(self::day($active['snapshot_at'] ?? null)),
            ]));
        } else {
            $this->addItem($period, $this->columnLabel('convert_from', 'Converted from'), $this->formatDate($convertFrom));
        }

        $maps = [];
        $this->addItem($maps, $this->text('maps.count', 'Maps'), $this->count(count($status->maps)));
        $this->addItem($maps, $this->text('maps.lastRefresh', 'Last refresh'), $this->formatDateTime($status->lastRefresh()));

        $overview = $this->propertiesTab([
            ['title' => $this->text('group.snapshot', 'Snapshot'), 'items' => $snapshot],
            ['title' => $this->text('group.attachments', 'Attachments'), 'items' => $attachments],
            ['title' => $this->text('group.secrets', 'Secrets'), 'items' => $secrets],
            ['title' => $this->text('group.connector', 'Connector'), 'items' => $connector],
            ['title' => $this->text('group.transfer', 'Transfer'), 'items' => $transfer],
            ['title' => $this->text('group.convertedPeriod', 'Period'), 'items' => $period],
            ['title' => $this->text('group.maps', 'Maps'), 'items' => $maps],
            ['title' => $this->text('group.source', 'Source'), 'items' => $source],
        ]);
        $overview['content'] = ['type' => 'composite', 'blocks' => [$this->nextStepNotice((string) $record['code'], $kind, $status, $pairing !== null), $overview['content']]];
        return $overview;
    }

    /**
     * Upozornění „Další krok“ — jedno, podle první nesplněné podmínky.
     *
     * @param bool $paired zdroj je v `main.json` spárovaný se vzdáleným zdrojem
     * @return array<string, mixed>
     */
    private function nextStepNotice(string $code, string $kind, ConversionStatus $status, bool $paired): array
    {
        $step = $status->nextStep();
        $notice = ['type' => 'notice', 'tone' => $step->tone()];

        return $notice + match ($step) {
            // Spárovaný zdroj si snímek stáhne sám, ostatní se načítají ručně.
            NextStep::LoadSnapshot => [
                'title' => $this->text('nextStep.loadSnapshot.title', 'Next step: load a snapshot'),
                'text'  => $paired
                    ? $this->text('nextStep.fetchSnapshot.text', 'The source has no active snapshot. Fetch it with shpd-ds raw-fetch {code}; the procedure is in docs/raw-layer.md.', ['code' => $code])
                    : $this->text('nextStep.loadSnapshot.text', 'The source has no active snapshot. Load a package of the source with shpd-ds raw-load <package>; the procedure is in docs/raw-layer.md.'),
            ],
            NextStep::EnableConnector => [
                'title' => $this->text('nextStep.enableConnector.title', 'Next step: enable the connector'),
                'text'  => $this->text('nextStep.enableConnector.text', 'The source kind {kind} has no connector in this data source. Enable the module that declares the connector.', ['kind' => $kind]),
            ],
            NextStep::ReloadSnapshot => [
                'title' => $this->text('nextStep.reloadSnapshot.title', 'Next step: load a new package'),
                'text'  => $this->text('nextStep.reloadSnapshot.text', 'The snapshot was loaded before the load started to redact secret columns. Load a new package of the source.'),
            ],
            NextStep::Setup => [
                'title' => $this->text('nextStep.setup.title', 'Next step: initial setup'),
                'text'  => $this->text('nextStep.setup.text', 'The first converted year is not chosen. Run the action Initial setup.'),
            ],
            NextStep::RefreshMaps => [
                'title' => $this->text('nextStep.refreshMaps.title', 'Next step: refresh the maps'),
                'text'  => $this->text('nextStep.refreshMaps.text', 'The maps are not refreshed for the active snapshot and the converted period. Run the action Refresh maps.'),
            ],
            NextStep::Decide => [
                'title' => $this->text('nextStep.decide.title', 'Next step: decide the entries of the maps ({count})', ['count' => $this->count($status->state->pending())]),
                'items' => $this->decideItems($status),
            ],
            NextStep::Done => [
                'title' => $this->text('nextStep.done.title', 'The maps are decided'),
                'text'  => $this->text('nextStep.done.text', 'Every value of the converted maps has a decision. The next step of the conversion comes with the rebuild.'),
            ],
        };
    }

    /**
     * Co zbývá rozhodnout, po druzích — s akcí, která to vyřídí.
     *
     * @return list<string>
     */
    private function decideItems(ConversionStatus $status): array
    {
        $state = $status->state;
        $items = [];
        if ($state->unmapped > 0) {
            $items[] = $this->text('nextStep.decide.unmapped', 'Unmapped: {count} — choose the target or Do not convert in Map entries', ['count' => $this->count($state->unmapped)]);
        }
        $other = 0;
        foreach ($state->proposed as $proposer => $count) {
            if ($count <= 0) {
                continue;
            }
            $params = ['count' => $this->count($count)];
            $text = match ($proposer) {
                EntryProposer::SameCode->value => $this->text('nextStep.decide.sameCode', 'Same code proposals: {count} — action Approve same code proposals', $params),
                EntryProposer::Unused->value => $this->text('nextStep.decide.unused', 'Unused proposals: {count} — action Approve unused proposals', $params),
                EntryProposer::Create->value => $this->text('nextStep.decide.create', 'Create proposals: {count} — action Approve create proposals', $params),
                default => null,
            };
            if ($text === null) {
                $other += $count;
            } else {
                $items[] = $text;
            }
        }
        if ($other > 0) {
            $items[] = $this->text('nextStep.decide.other', 'Other proposals: {count} — approve them in Map entries', ['count' => $this->count($other)]);
        }
        return $items;
    }

    // ── Přenos ─────────────────────────────────────────────────────────────

    /** Druhy přenosu zdroje dat (přepsatelné v testech). */
    protected function transports(): ImportTransports
    {
        return ImportTransports::fromConfig($this->config);
    }

    /**
     * Párování zdroje se vzdáleným zdrojem podle `main.json`, ověřené
     * proti konektoru a registru přenosů; `null` = zdroj spárovaný není
     * (načítá se ručně). Chyba čtení detail neshodí.
     *
     * @param array<string, mixed> $record
     */
    private function pairingOf(array $record): ?ResolvedPairing
    {
        if ($this->dsConfig === null) {
            return null;
        }
        try {
            return (new PairingResolver($this->connectors(), $this->transports()))
                ->resolve(SourceCode::parse((string) $record['code']), ImportSourceSettings::fromConfig($this->dsConfig));
        } catch (\Throwable $e) {
            ErrorLogger::logException($e, 'Pairing of an import source in its detail');
            return null;
        }
    }

    // ── Roky ───────────────────────────────────────────────────────────────

    /**
     * Roky zdroje z konektoru — jediné čtení surové vrstvy v detailu.
     * Chyba konektoru se zaloguje a detail kvůli ní nespadne.
     *
     * @param array<string, mixed> $record
     * @return array{?SourceYears, bool} roky (bez konfigurace zdroje dat `null`) a příznak chyby konektoru
     */
    private function loadYears(array $record): array
    {
        if ($this->dsConfig === null) {
            return [null, false];
        }
        try {
            return [SourceYears::load(
                $this->db,
                $this->dsConfig,
                $this->connectors(),
                (string) $record['code'],
                (string) $record['source_kind'],
            ), false];
        } catch (\Throwable $e) {
            ErrorLogger::logException($e, 'Fiscal years of an import source in its detail');
            return [null, true];
        }
    }

    /**
     * @param array<string, mixed> $record
     * @return array<string, mixed>
     */
    private function yearsContent(array $record, ?SourceYears $years, bool $failed): array
    {
        if ($failed) {
            return ['type' => 'notice', 'tone' => 'danger', 'text' => $this->text('years.failed', 'The connector failed to read the fiscal years of the source. The detail is in the server log.')];
        }
        if ($years?->status === SourceYears::NO_CONNECTOR) {
            return ['type' => 'notice', 'tone' => 'warning', 'text' => $this->text('years.noConnector', 'The source kind has no connector in this data source, so its fiscal years are not known.')];
        }
        if ($years === null || !$years->available()) {
            return ['type' => 'notice', 'tone' => 'warning', 'text' => $this->text('years.noSnapshot', 'The source has no active snapshot, so its fiscal years are not known.')];
        }
        if ($years->years === []) {
            return ['type' => 'empty', 'text' => $this->text('years.none', 'The source has no fiscal years.')];
        }

        $convertFrom = self::day($record['convert_from'] ?? null);
        $firstKey = trim((string) ($record['first_fiscal_year'] ?? ''));
        $rows = [];
        foreach ($years->years as $year) {
            $converted = $convertFrom === null ? null : $year->dateBegin >= $convertFrom;
            $row = [
                'name'      => $year->name,
                'period'    => $this->formatDate($year->dateBegin) . ' – ' . $this->formatDate($year->dateEnd),
                'docs'      => $this->count($year->docsCount),
                'converted' => $converted === null ? null : $this->yesNoText($converted),
            ];
            if ($converted === false) {
                $row['_class'] = 'muted';
            }
            $rows[] = $row;
        }
        $table = [
            'type'    => 'table',
            'columns' => [
                ['id' => 'name', 'label' => $this->text('years.name', 'Year')],
                ['id' => 'period', 'label' => $this->text('years.period', 'From – to')],
                ['id' => 'docs', 'label' => $this->text('years.docs', 'Documents'), 'align' => 'right'],
                ['id' => 'converted', 'label' => $this->text('years.converted', 'Converted')],
            ],
            'rows' => $rows,
        ];
        if ($firstKey === '') {
            return $table;
        }
        return ['type' => 'composite', 'blocks' => [
            ['type' => 'badges', 'items' => [[
                'label' => $this->text('years.first', 'First converted year: {name}', ['name' => $years->find($firstKey)?->name ?? $firstKey]),
                'style' => 'primary',
            ]]],
            $table,
        ]];
    }

    // ── Mapy ───────────────────────────────────────────────────────────────

    /** @return array<string, mixed> */
    private function mapsContent(string $kind, ConversionStatus $status): array
    {
        if ($status->maps === []) {
            return ['type' => 'empty', 'text' => $this->text('empty.maps', 'No maps yet — refresh the maps of the source.')];
        }

        $rows = [];
        foreach ($status->maps as $map) {
            $mapId = (int) $map['id'];
            $counts = $status->counts[$mapId] ?? new MapCounts();
            $refreshed = (string) $this->formatDateTime($map['refreshed_at'] ?? null);
            if ($status->isStaleMap($mapId)) {
                $stale = $this->text('maps.stale', 'out of date');
                $refreshed = $refreshed === '' ? $stale : $refreshed . ' — ' . $stale;
            }
            $rows[] = [
                'map'       => $this->mapName($kind, (string) $map['map_id']),
                'target'    => $this->tableName((string) $map['target_table']),
                'policy'    => $this->policyLabel($kind, $map),
                'total'     => $this->count($counts->total),
                'unmapped'  => $this->count($counts->unmapped),
                'proposed'  => $this->proposedCell($counts),
                'approved'  => $this->count($counts->approved),
                'skipped'   => $this->count($counts->skipped),
                'absent'    => $this->count($counts->absent),
                'refreshed' => $refreshed,
                '_action'   => [
                    'id'     => 'openMap',
                    'kind'   => 'open_detail',
                    'target' => ['viewerId' => self::MAPS_VIEWER, 'recordId' => $mapId],
                ],
            ];
        }
        $table = [
            'type'    => 'table',
            'columns' => [
                ['id' => 'map', 'label' => $this->columnLabel('map_id', 'Map', MapStore::MAPS), 'link' => true],
                ['id' => 'target', 'label' => $this->columnLabel('target_table', 'Target table', MapStore::MAPS)],
                ['id' => 'policy', 'label' => $this->columnLabel('policy', 'Policy', MapStore::MAPS)],
                ['id' => 'total', 'label' => $this->text('count.total', 'Entries'), 'align' => 'right'],
                ['id' => 'unmapped', 'label' => $this->text('count.unmapped', 'Unmapped'), 'align' => 'right'],
                ['id' => 'proposed', 'label' => $this->text('count.proposed', 'Proposed')],
                ['id' => 'approved', 'label' => $this->text('count.approved', 'Approved'), 'align' => 'right'],
                ['id' => 'skipped', 'label' => $this->text('count.skipped', 'Not converted'), 'align' => 'right'],
                ['id' => 'absent', 'label' => $this->text('count.absent', 'Missing in the snapshot'), 'align' => 'right'],
                ['id' => 'refreshed', 'label' => $this->columnLabel('refreshed_at', 'Refreshed at', MapStore::MAPS)],
            ],
            'rows' => $rows,
        ];
        if ($status->staleMaps === []) {
            return $table;
        }
        return ['type' => 'composite', 'blocks' => [
            ['type' => 'notice', 'tone' => 'warning', 'text' => $this->text(
                'notice.staleMaps',
                'Some maps are not refreshed for the active snapshot and the converted period — refresh the maps.',
            )],
            $table,
        ]];
    }

    /** Navržené položky jednou buňkou: celkem a rozpad podle druhu návrhu. */
    private function proposedCell(MapCounts $counts): string
    {
        $total = $this->count($counts->proposedTotal());
        $parts = [];
        foreach (EntryProposer::cases() as $proposer) {
            $count = $counts->proposed[$proposer->value] ?? 0;
            if ($count > 0) {
                $parts[] = mb_strtolower($this->enumLabel(self::PROPOSERS, $proposer->value)) . ' ' . $this->count($count);
            }
        }
        return $parts === [] ? $total : $total . ' — ' . implode(' · ', $parts);
    }

    // ── Snímky ─────────────────────────────────────────────────────────────

    /** @return array<string, mixed> */
    private function snapshotsTable(int $sourceId): array
    {
        $rows = [];
        foreach ((new RawRegistry($this->db))->snapshotsOf($sourceId) as $snapshot) {
            $rows[] = [
                'snapshot_at' => (string) $this->formatDateTime($snapshot['snapshot_at'] ?? null),
                'state'       => $this->enumLabel(self::SNAPSHOT_STATES, (string) $snapshot['state']),
                'loaded_at'   => (string) $this->formatDateTime($snapshot['loaded_at'] ?? null),
                'tables'      => $snapshot['tables_count'] === null ? '' : $this->count((int) $snapshot['tables_count']),
                'rows'        => $snapshot['rows_total'] === null ? '' : $this->count((int) $snapshot['rows_total']),
                'attachments' => $this->enumLabel(self::ATT_STATES, (string) $snapshot['att_state']),
            ];
        }
        if ($rows === []) {
            return ['type' => 'empty', 'text' => $this->text('empty.snapshots', 'The source has no snapshot yet.')];
        }
        $snapshots = RawRegistry::SNAPSHOTS;
        return [
            'type'    => 'table',
            'columns' => [
                ['id' => 'snapshot_at', 'label' => $this->columnLabel('snapshot_at', 'Snapshot time', $snapshots)],
                ['id' => 'state', 'label' => $this->columnLabel('state', 'State', $snapshots)],
                ['id' => 'loaded_at', 'label' => $this->columnLabel('loaded_at', 'Loaded at', $snapshots)],
                ['id' => 'tables', 'label' => $this->columnLabel('tables_count', 'Tables', $snapshots), 'align' => 'right'],
                ['id' => 'rows', 'label' => $this->columnLabel('rows_total', 'Rows', $snapshots), 'align' => 'right'],
                ['id' => 'attachments', 'label' => $this->columnLabel('att_state', 'Attachments state', $snapshots)],
            ],
            'rows' => $rows,
        ];
    }

    /** @param array<string, mixed> $row */
    private function title(array $row): string
    {
        $name = trim((string) ($row['name'] ?? ''));
        return $name !== '' ? $name : (string) $row['code'];
    }
}
