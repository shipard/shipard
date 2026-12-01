<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Ui;

use Shipard\Core\Database\SearchCondition;
use Shipard\Core\Logging\ErrorLogger;
use Shipard\Core\Viewer\Detail\DetailHeader;
use Shipard\Module\Imports\Core\Jobs\Job;
use Shipard\Module\Imports\Core\Jobs\JobLog;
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
 * - *Snímky* — historie načtení,
 * - *Úlohy* — posledních 50 úloh zdroje (načtení snímku z aplikace
 *   i z konzole, #185 D61); poslední z nich je i v Přehledu.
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
    private const string JOB_KINDS = 'imports.core.jobKinds';
    private const string JOB_STATES = 'imports.core.jobStates';
    private const string JOB_PHASES = 'imports.core.jobPhases';

    /** Kolik úloh zdroje ukazuje tab Úlohy. */
    private const int JOBS_SHOWN = 50;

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
        $sourceId = (int) $record['id'];
        $jobs = $this->jobs();
        // Zdroj dat před `ds-upgrade` tabulku úloh ještě nemá — detail se bez ní obejde.
        $hasJobs = $jobs->available();

        $status = ConversionStatus::load($this->db, $this->connectors(), $record, $hasJobs ? $jobs : null);
        [$years, $yearsFailed] = $this->loadYears($record);
        $history = $hasJobs ? $jobs->recentOf($sourceId, self::JOBS_SHOWN) : [];
        $snapshots = (new RawRegistry($this->db))->snapshotsOf($sourceId);
        $told = new JobTelling($jobs, $this->userNames($history), array_column($snapshots, 'snapshot_at', 'id'));

        return [
            $this->overviewTab($record, $status, $years, $history[0] ?? null, $told),
            ['id' => 'years', 'label' => $this->text('tab.years', 'Years'), 'content' => $this->yearsContent($record, $years, $yearsFailed)],
            ['id' => 'maps', 'label' => $this->text('tab.maps', 'Maps'), 'content' => $this->mapsContent((string) $record['source_kind'], $status)],
            ['id' => 'snapshots', 'label' => $this->text('tab.snapshots', 'Snapshots'), 'content' => $this->snapshotsTable($snapshots)],
            ['id' => 'jobs', 'label' => $this->text('tab.jobs', 'Jobs'), 'content' => $this->jobsTable($history, $told)],
        ];
    }

    /** Evidence úloh se sondou zámku zdroje (přepsatelné v testech). */
    protected function jobs(): JobLog
    {
        return JobLog::forDataSource($this->db, $this->dsConfig);
    }

    // ── Přehled ────────────────────────────────────────────────────────────

    /**
     * @param array<string, mixed> $record
     * @param SourceYears|null $years roky zdroje, jsou-li k mání — první rok se vypíše názvem
     * @param Job|null $lastJob poslední úloha zdroje
     * @return array<string, mixed>
     */
    private function overviewTab(array $record, ConversionStatus $status, ?SourceYears $years, ?Job $lastJob, JobTelling $told): array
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
            ['title' => $this->text('group.lastJob', 'Last job'), 'items' => $lastJob === null ? [] : $this->lastJobItems($lastJob, $told)],
            ['title' => $this->text('group.convertedPeriod', 'Period'), 'items' => $period],
            ['title' => $this->text('group.maps', 'Maps'), 'items' => $maps],
            ['title' => $this->text('group.source', 'Source'), 'items' => $source],
        ]);
        $overview['content'] = ['type' => 'composite', 'blocks' => [$this->nextStepNotice($kind, $status, $pairing), $overview['content']]];
        return $overview;
    }

    /**
     * Upozornění „Další krok“ — jedno, podle první nesplněné podmínky.
     *
     * @param ResolvedPairing|null $pairing párování zdroje se vzdáleným zdrojem v `main.json`
     * @return array<string, mixed>
     */
    private function nextStepNotice(string $kind, ConversionStatus $status, ?ResolvedPairing $pairing): array
    {
        $step = $status->nextStep();
        $notice = ['type' => 'notice', 'tone' => $step->tone()];

        return $notice + match ($step) {
            NextStep::JobRunning => [
                'title' => $this->text('nextStep.jobRunning.title', 'A job is running: {kind}', [
                    'kind' => $this->enumLabel(self::JOB_KINDS, (string) $status->runningJob?->kind),
                ]),
                'text'  => $this->text(
                    'nextStep.jobRunning.text',
                    'The job runs in the background (phase: {phase}). Its progress is in the status bar; the result will be here when it finishes.',
                    ['phase' => $this->phaseName($status->runningJob?->phase)],
                ),
            ],
            NextStep::RestartFailed => [
                'title' => $this->text('nextStep.restartFailed.title', 'Next step: start over again'),
                'text'  => $this->text('nextStep.restartFailed.text', 'Starting over did not finish — the data source may be incomplete. Run the action again.'),
            ],
            NextStep::FetchFailed => [
                'title' => $this->text('nextStep.fetchFailed.title', 'Next step: fetch the snapshot again'),
                'text'  => $status->lastFetchState === Job::STATE_INTERRUPTED
                    ? $this->text('nextStep.fetchInterrupted.text', 'The last fetch of the snapshot was interrupted — its process ended before it finished. Run the action Fetch a new snapshot again.')
                    : $this->text('nextStep.fetchFailed.text', 'The last fetch of the snapshot failed: {message} Run the action Fetch a new snapshot again.', [
                        'message' => self::sentence($status->lastFetch?->message) ?? $this->text('job.noMessage', 'the reason was not recorded.'),
                    ]),
            ],
            // Spárovaný zdroj si snímek načte akcí; napojení nastavuje jen správce serveru (D54).
            NextStep::LoadSnapshot => [
                'title' => $this->text('nextStep.loadSnapshot.title', 'Next step: load a snapshot'),
                'text'  => match (true) {
                    $pairing?->usable() === true => $this->text('nextStep.fetchSnapshot.text', 'The source has no active snapshot. Run the action Fetch a new snapshot.'),
                    $pairing !== null => $this->text('nextStep.pairingUnusable.text', 'The source has no active snapshot and its pairing with the remote source cannot be used — shpd-ds raw-source list says why. The pairing is set by the server administrator.'),
                    default => $this->text('nextStep.loadSnapshot.text', 'The source has no active snapshot and is not paired with a remote source. The pairing is set by the server administrator (shpd-ds raw-source set); until then a snapshot can be loaded by hand with shpd-ds raw-load <package>.'),
                },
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

    // ── Úlohy ──────────────────────────────────────────────────────────────

    /**
     * Poslední úloha zdroje pro Přehled: druh a režim, stav, kdo, začátek,
     * trvání a výsledek nebo chyba.
     *
     * @return array<int, array{label: string, value: string}>
     */
    private function lastJobItems(Job $job, JobTelling $told): array
    {
        $items = [];
        $this->addItem($items, $this->text('job.job', 'Job'), $this->jobName($job));
        $this->addItem($items, $this->columnLabel('state', 'State', JobLog::TABLE), $this->jobState($job, $told));
        $this->addItem($items, $this->text('job.startedBy', 'Started by'), $this->jobWho($job, $told));
        $this->addItem($items, $this->columnLabel('started_at', 'Started at', JobLog::TABLE), $this->formatDateTime($job->startedAt));
        $this->addItem($items, $this->text('job.duration', 'Duration'), $this->duration($job->durationSeconds($told->jobs->now())));
        $this->addItem($items, $this->text('job.result', 'Result'), $this->jobResult($job, $told));
        return $items;
    }

    /**
     * @param list<Job> $history úlohy zdroje od nejnovější
     * @return array<string, mixed>
     */
    private function jobsTable(array $history, JobTelling $told): array
    {
        if ($history === []) {
            return ['type' => 'empty', 'text' => $this->text('empty.jobs', 'The source has no job yet.')];
        }
        $rows = [];
        foreach ($history as $job) {
            $rows[] = [
                'started'  => (string) $this->formatDateTime($job->startedAt),
                'job'      => $this->jobName($job),
                'state'    => $this->jobState($job, $told),
                'who'      => $this->jobWho($job, $told),
                'duration' => $this->duration($job->durationSeconds($told->jobs->now())),
                'result'   => $this->jobResult($job, $told),
            ];
        }
        return [
            'type'    => 'table',
            'columns' => [
                ['id' => 'started', 'label' => $this->columnLabel('started_at', 'Started at', JobLog::TABLE)],
                ['id' => 'job', 'label' => $this->text('job.job', 'Job')],
                ['id' => 'state', 'label' => $this->columnLabel('state', 'State', JobLog::TABLE)],
                ['id' => 'who', 'label' => $this->text('job.startedBy', 'Started by')],
                ['id' => 'duration', 'label' => $this->text('job.duration', 'Duration'), 'align' => 'right'],
                ['id' => 'result', 'label' => $this->text('job.result', 'Result')],
            ],
            'rows' => $rows,
        ];
    }

    /** Druh úlohy s režimem: „Načtení snímku — jen přílohy“. */
    private function jobName(Job $job): string
    {
        $kind = $this->enumLabel(self::JOB_KINDS, $job->kind);
        $mode = match ($job->mode) {
            Job::MODE_SNAPSHOT => $this->text('job.mode.snapshot', 'whole snapshot'),
            Job::MODE_ATTACHMENTS => $this->text('job.mode.attachments', 'attachments only'),
            default => null,
        };
        return $mode === null ? $kind : $this->text('job.kindMode', '{kind} — {mode}', ['kind' => $kind, 'mode' => $mode]);
    }

    /** Stav, jak ho má vidět čtenář; u běžící úlohy s fází. */
    private function jobState(Job $job, JobTelling $told): string
    {
        $state = $told->jobs->effectiveState($job);
        $label = $this->enumLabel(self::JOB_STATES, $state);
        return $state === Job::STATE_RUNNING
            ? $this->text('job.runningPhase', '{state} — {phase}', ['state' => $label, 'phase' => $this->phaseName($job->phase)])
            : $label;
    }

    /** Název fáze malými písmeny; úloha před první fází teprve startuje. */
    private function phaseName(?string $phase): string
    {
        return $phase === null
            ? $this->text('job.phase.starting', 'starting')
            : mb_strtolower($this->enumLabel(self::JOB_PHASES, $phase));
    }

    private function jobWho(Job $job, JobTelling $told): string
    {
        if ($job->origin === Job::ORIGIN_CLI) {
            return $this->text('job.who.console', '{user} (console)', ['user' => $job->osUser ?? '?']);
        }
        return $told->users[(int) $job->user] ?? $this->text('job.who.unknown', 'unknown user');
    }

    /** Výsledek hotové úlohy (snímek a stav příloh), jinak hláška chyby. */
    private function jobResult(Job $job, JobTelling $told): ?string
    {
        $state = $told->jobs->effectiveState($job);
        if ($state === Job::STATE_RUNNING) {
            return null;
        }
        if ($state === Job::STATE_INTERRUPTED) {
            return $this->text('job.result.interrupted', 'The process ended before the job finished.');
        }
        $message = self::sentence($job->message);
        if ($state === Job::STATE_FAILED) {
            return $message ?? $this->text('job.result.failed', 'The job failed; the reason was not recorded.');
        }

        $attachments = $job->attState === null ? null : mb_strtolower($this->enumLabel(self::ATT_STATES, $job->attState));
        $snapshotAt = $job->snapshot === null ? null : $this->formatDateTime($told->snapshotTimes[$job->snapshot] ?? null);
        $result = match (true) {
            $snapshotAt !== null && $attachments !== null => $this->text('job.result.snapshot', 'Snapshot of {date}, attachments: {attachments}', ['date' => $snapshotAt, 'attachments' => $attachments]),
            $attachments !== null => $this->text('job.result.attachments', 'Attachments: {attachments}', ['attachments' => $attachments]),
            default => $this->enumLabel(self::JOB_STATES, $state),
        };
        return $message === null ? $result : $result . ' — ' . $message;
    }

    private function duration(int $seconds): string
    {
        return match (true) {
            $seconds < 60 => $this->text('duration.seconds', '{s} s', ['s' => $seconds]),
            $seconds < 3600 => $this->text('duration.minutes', '{m} min {s} s', ['m' => intdiv($seconds, 60), 's' => $seconds % 60]),
            default => $this->text('duration.hours', '{h} h {m} min', ['h' => intdiv($seconds, 3600), 'm' => intdiv($seconds % 3600, 60)]),
        };
    }

    /**
     * Jména uživatelů, kteří úlohy spustili z aplikace — jedním dotazem.
     *
     * @param list<Job> $jobs
     * @return array<int, string> id uživatele → jméno (bez jména přihlašovací jméno)
     */
    private function userNames(array $jobs): array
    {
        $ids = array_values(array_unique(array_filter(array_map(static fn (Job $job): ?int => $job->user, $jobs))));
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

    /** Hláška úlohy jednou větou — víceřádkový výpis problémů na jeden řádek. */
    private static function sentence(?string $message): ?string
    {
        $message = trim((string) preg_replace('/\s+/', ' ', (string) $message));
        return $message === '' ? null : $message;
    }

    // ── Snímky ─────────────────────────────────────────────────────────────

    /**
     * @param list<array<string, mixed>> $snapshots snímky zdroje od nejnovějšího
     * @return array<string, mixed>
     */
    private function snapshotsTable(array $snapshots): array
    {
        $rows = [];
        foreach ($snapshots as $snapshot) {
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
