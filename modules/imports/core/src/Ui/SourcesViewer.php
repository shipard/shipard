<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Ui;

use Shipard\Core\Database\SearchCondition;
use Shipard\Core\Logging\ErrorLogger;
use Shipard\Core\Viewer\Detail\DetailHeader;
use Shipard\Module\Imports\Core\Areas\AreaDiffGroup;
use Shipard\Module\Imports\Core\Areas\AreaFocus;
use Shipard\Module\Imports\Core\Areas\AreaMode;
use Shipard\Module\Imports\Core\Areas\AreaState;
use Shipard\Module\Imports\Core\Areas\AreaStatus;
use Shipard\Module\Imports\Core\Areas\PlanStatus;
use Shipard\Module\Imports\Core\Jobs\Job;
use Shipard\Module\Imports\Core\Jobs\JobLog;
use Shipard\Module\Imports\Core\Maps\EntryProposer;
use Shipard\Module\Imports\Core\Maps\MapStore;
use Shipard\Module\Imports\Core\Maps\SourceYears;
use Shipard\Module\Imports\Core\Overview\AreaAdvice;
use Shipard\Module\Imports\Core\Overview\ConversionStatus;
use Shipard\Module\Imports\Core\Overview\MapCounts;
use Shipard\Module\Imports\Core\Overview\NextStep;
use Shipard\Module\Imports\Core\Raw\ByteSize;
use Shipard\Module\Imports\Core\Raw\Package\ConfigFile;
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
 * - *Kroky* — plán převodu (#185 D66): kroky v pořadí se stavem a jejich
 *   oblasti se způsobem, stavem a počty plánu převodu; jen u otevřeného
 *   zdroje,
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
    /** @var array<int, ConversionStatus> id zdroje → stav převodu */
    private array $statuses = [];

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

        $status = $this->statusOf($record);
        $plan = $this->planStatus($record, $status);
        [$years, $yearsFailed] = $this->loadYears($record);
        $history = $hasJobs ? $jobs->recentOf($sourceId, self::JOBS_SHOWN) : [];
        $snapshots = (new RawRegistry($this->db))->snapshotsOf($sourceId);
        $told = new JobTelling($jobs, $this->userNames($history), array_column($snapshots, 'snapshot_at', 'id'));

        return [
            $this->overviewTab($record, $status, $plan, $years, $history[0] ?? null, $told),
            // Plán kroků se týká jen otevřeného zdroje — zamčený převod ukončil.
            ...($plan === null ? [] : [['id' => 'steps', 'label' => $this->text('tab.steps', 'Steps'), 'content' => $this->stepsContent($plan)]]),
            ['id' => 'years', 'label' => $this->text('tab.years', 'Years'), 'content' => $this->yearsContent($record, $years, $yearsFailed)],
            ['id' => 'maps', 'label' => $this->text('tab.maps', 'Maps'), 'content' => $this->mapsContent((string) $record['source_kind'], $status)],
            ['id' => 'snapshots', 'label' => $this->text('tab.snapshots', 'Snapshots'), 'content' => $this->snapshotsTable($snapshots)],
            ['id' => 'jobs', 'label' => $this->text('tab.jobs', 'Jobs'), 'content' => $this->jobsTable($history, $told)],
        ];
    }

    /**
     * Hlavní tlačítko detailu vede na oblast, na které převod stojí —
     * tam jsou její akce (Způsob, Převést, Hotovo).
     */
    protected function detailActions(array $record): array
    {
        $status = $this->statusOf($record);
        $plan = $this->planStatus($record, $status);
        $focus = $plan?->focus();
        if ($focus === null || $focus->recordId === null) {
            return [];
        }
        $next = $status->nextStep($focus);
        // Jen rada, která se provádí u oblasti — a jen když je to opravdu další krok
        // (ne úloha na pozadí, obnova map nebo Převést vše).
        $advice = AreaAdvice::of($focus->state, $focus->takeSetup);
        if ($advice === null || $advice->onSource() || $advice->nextStep() !== $next) {
            return [];
        }
        // Rozhodování položek mapy: rovnou k položkám, které čekají (D91). Oblast
        // `settings` mapu nemá — její parametry se rozhodují v Nastavení.
        $decide = $next === NextStep::DecideArea ? $this->decideEntriesAction($plan?->area($focus->areaId)) : null;
        return [...($decide === null ? [] : [$decide]), [
            'id'      => 'openArea',
            'label'   => $this->text('action.openArea', 'Open the area {area}', ['area' => $focus->areaName]),
            'kind'    => 'open_viewer',
            'variant' => $decide === null ? 'primary' : 'secondary',
            'target'  => ['viewerId' => self::AREAS_VIEWER, 'recordId' => $focus->recordId],
        ]];
    }

    /**
     * Stav převodu zdroje včetně úloh — jedno čtení na odpověď (taby
     * i tlačítko detailu vycházejí z téhož „Dalšího kroku“).
     *
     * @param array<string, mixed> $record
     */
    private function statusOf(array $record): ConversionStatus
    {
        $jobs = $this->jobs();
        // Zdroj dat před `ds-upgrade` tabulku úloh ještě nemá — detail se bez ní obejde.
        return $this->statuses[(int) $record['id']] ??= ConversionStatus::load(
            $this->db,
            $this->connectors(),
            $record,
            $jobs->available() ? $jobs : null,
        );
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
    private function overviewTab(array $record, ConversionStatus $status, ?PlanStatus $plan, ?SourceYears $years, ?Job $lastJob, JobTelling $told): array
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
            $this->addItem($snapshot, $this->text('snapshot.config', 'Config files'), $this->configFilesText($active));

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
        $overview['content'] = ['type' => 'composite', 'blocks' => [
            $this->nextStepNotice($kind, $status, $plan?->focus(), $pairing),
            ...($plan === null ? [] : $this->newValuesNotices($plan)),
            $overview['content'],
        ]];
        return $overview;
    }

    /**
     * Upozornění „Další krok“ — jedno, podle první nesplněné podmínky.
     *
     * @param AreaFocus|null $focus oblast plánu, na které převod stojí
     * @param ResolvedPairing|null $pairing párování zdroje se vzdáleným zdrojem v `main.json`
     * @return array<string, mixed>
     */
    private function nextStepNotice(string $kind, ConversionStatus $status, ?AreaFocus $focus, ?ResolvedPairing $pairing): array
    {
        $step = $status->nextStep($focus);
        $area = ['step' => (string) $focus?->stepName, 'area' => (string) $focus?->areaName];
        // Oblast `settings` se nerozhoduje v mapě, ale v Nastavení (D73).
        $settings = $focus !== null && $this->plan()->area($focus->areaId)?->isSettings() === true;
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
            NextStep::SourceLocked => [
                'title' => $this->text('nextStep.sourceLocked.title', 'The import source is locked'),
                'text'  => $this->text('nextStep.sourceLocked.text', 'The source accepts no further snapshot and nothing is converted from it any more.'),
            ],
            NextStep::RefreshMaps => [
                'title' => $this->text('nextStep.refreshMaps.title', 'Next step: refresh the maps'),
                'text'  => $this->text('nextStep.refreshMaps.text', 'The maps are not refreshed for the active snapshot and the converted period. Run the action Refresh maps.'),
            ],
            NextStep::TakeSetup => [
                'title' => $this->text('nextStep.takeSetup.title', 'Next step: {step} — take it from the source', $area),
                'text'  => $this->text(
                    'nextStep.takeSetup.text',
                    'The source can fill areas of this step that nobody has decided yet ({count}). Run the action Take the initial setup from the source — or open the area and choose its mode yourself.',
                    ['count' => $this->count((int) $focus?->takeSetup)],
                ),
            ],
            NextStep::ChooseMode => [
                'title' => $this->text('nextStep.chooseMode.title', 'Next step: {step} — {area}: choose the mode', $area),
                'text'  => $focus?->proposedMode === null
                    ? $this->text('nextStep.chooseMode.text', 'Nobody has decided how the area is filled. Open the area and run the action Mode.')
                    : $this->text(
                        'nextStep.chooseMode.proposed',
                        'Nobody has decided how the area is filled. Open the area and run the action Mode — the source proposes: {mode}. Reason: {reason}',
                        [
                            'mode'   => $this->enumLabel(self::AREA_MODES_CFG_ITEM, $focus->proposedMode->value),
                            'reason' => $focus->proposedReason,
                        ],
                    ),
            ],
            NextStep::RestartForMode => [
                'title' => $this->text('nextStep.restartForMode.title', 'Next step: {step} — {area}: Start over', $area),
                'text'  => $this->text('nextStep.restartForMode.text', 'The area holds records converted from the source, but it is filled another way now. The change of the mode reaches the data only with the action Start over — or open the area and return its mode to From the source.'),
            ],
            NextStep::DecideArea => $settings ? [
                'title' => $this->text('nextStep.decideSettings.title', 'Next step: {step} — {area}: decide the parameters ({count})', $area + ['count' => $this->count((int) $focus?->toDecide)]),
                'text'  => $this->text('nextStep.decideSettings.text', 'Parameters of the data source wait for a decision. Set them in Settings → Data source setup.'),
            ] : [
                'title' => $this->text('nextStep.decideArea.title', 'Next step: {step} — {area}: decide the entries ({count})', $area + ['count' => $this->count((int) $focus?->toDecide)]),
                'text'  => $this->text('nextStep.decideArea.text', 'Entries of the map of the area wait for a decision. The button Decide entries shows them — approve the proposals, or choose the target or Do not convert.'),
            ],
            NextStep::ConvertArea => [
                'title' => $this->text('nextStep.convertArea.title', 'Next step: {step} — {area}: Convert', $area),
                'text'  => match (true) {
                    $settings => $this->text('nextStep.convertSettings.text', 'The parameters of the data source do not match what the source proposes. Open the area and run the action Convert — it sets the undecided parameters. A parameter decided otherwise or one the source does not propose is a finding of the conversion plan.'),
                    $focus?->state === AreaState::LockedToConvert => $this->text('nextStep.convertLocked.text', 'The area is marked as done, but its records do not match its decisions. Open the area and run the action Convert. If it reports a conflict, unlock the area and change the decisions.'),
                    default => $this->text('nextStep.convertArea.text', 'The records of the area do not match the decisions of its map. Open the area and run the action Convert, or Convert all here.'),
                },
            ],
            NextStep::ConvertAll => [
                'title' => $this->text('nextStep.convertAll.title', 'Next step: Convert all ({count} areas)', ['count' => $this->count((int) $focus?->lockedToConvert)]),
                'text'  => $this->text('nextStep.convertAll.text', 'The areas marked as done hold decisions, but their records are missing in the data source or do not match them. Run the action Convert all — it builds the records step by step from the decisions.'),
            ],
            NextStep::LockArea => [
                'title' => $this->text('nextStep.lockArea.title', 'Next step: {step} — {area}: mark as Done', $area),
                'text'  => $this->text('nextStep.lockArea.text', 'The area is ready. Open the area and run the action Done — the next step opens when every area of this step is done.'),
            ],
            NextStep::Done => [
                'title' => $this->text('nextStep.done.title', 'The conversion plan is done'),
                'text'  => $this->text('nextStep.done.text', 'Every area of every step is marked as done. Further steps of the conversion come with the next stages.'),
            ],
        };
    }

    /**
     * Upozornění tabu Kroky: hotové oblasti, jejichž cíl neodpovídá
     * rozhodnutím (po Začít znovu, D72), oblasti s daty z jiného způsobu
     * (D89) a nový snímek, který přinesl hodnoty k rozhodnutí — oblast
     * zůstává hotová, přehled na ně upozorní (U7).
     *
     * @return list<array<string, mixed>>
     */
    private function newValuesNotices(PlanStatus $plan): array
    {
        $notices = [];
        $toConvert = $plan->lockedToConvert();
        if ($toConvert !== []) {
            $notices[] = ['type' => 'notice', 'tone' => 'warning', 'text' => $this->text(
                'notice.lockedToConvert',
                'Areas marked as done whose records do not match their decisions: {areas}. Run the action Convert all — the following steps wait until then.',
                ['areas' => implode(', ', array_map(static fn (AreaStatus $area): string => $area->area->name, $toConvert))],
            )];
        }
        $mismatch = array_values(array_filter($plan->areas(), static fn (AreaStatus $area): bool => $area->state === AreaState::Mismatch));
        if ($mismatch !== []) {
            $notices[] = ['type' => 'notice', 'tone' => 'warning', 'text' => $this->text(
                'notice.mismatch',
                'Areas that hold records converted from the source, but are filled another way now: {areas}. The change of the mode reaches the data only with the action Start over.',
                ['areas' => implode(', ', array_map(static fn (AreaStatus $area): string => $area->area->name, $mismatch))],
            )];
        }
        foreach ($plan->areas() as $area) {
            if ($area->hasNewValues()) {
                $notices[] = ['type' => 'notice', 'tone' => 'warning', 'text' => $this->text(
                    'notice.newValues',
                    'The snapshot brought new values to the area {area}, which is marked as done ({count}) — unlock the area and decide them.',
                    ['area' => $area->area->name, 'count' => $this->count($area->toDecide())],
                )];
            }
        }
        return $notices;
    }

    // ── Kroky ──────────────────────────────────────────────────────────────

    /**
     * Plán kroků: každý krok nadpisem se stavem a tabulkou svých oblastí.
     *
     * @return array<string, mixed>
     */
    private function stepsContent(PlanStatus $plan): array
    {
        $lockers = $this->userNamesOf(array_map(static fn (AreaStatus $area): mixed => $area->row['locked_by'] ?? null, $plan->areas()));
        $blocks = $this->newValuesNotices($plan);
        foreach ($plan->steps as $step) {
            $blocks[] = ['type' => 'heading', 'text' => $this->text('steps.heading', '{step} — {state}', [
                'step'  => $step->step->name,
                'state' => $this->enumLabel(self::STEP_STATES_CFG_ITEM, $step->state->value),
            ])];
            $rows = [];
            foreach ($step->areas as $area) {
                $diff = $area->diff;
                $count = fn (AreaDiffGroup $group): string => $diff === null ? '' : $this->count($diff->count($group));
                // Výchozí data Shipardu (D84) a položky mapy v oblasti, kterou převod nestaví (D86).
                $standard = $area->standard;
                $counted = $diff !== null || $standard !== null;
                $lockedBy = (int) ($area->row['locked_by'] ?? 0);
                $rows[] = [
                    'area'      => $area->area->name,
                    'mode'      => $this->enumLabel(self::AREA_MODES_CFG_ITEM, $area->mode->value),
                    'state'     => $this->enumLabel(self::AREA_STATES_CFG_ITEM, $area->state->value),
                    'toDecide'  => $diff === null && $area->mapPending === 0 ? '' : $this->count($area->toDecide() + $area->mapPending),
                    'create'    => $count(AreaDiffGroup::Create),
                    'update'    => $count(AreaDiffGroup::Update),
                    'archive'   => $count(AreaDiffGroup::Archive),
                    'restore'   => $count(AreaDiffGroup::Restore),
                    // Nálezy: konflikty, blokované záznamy, závislé záznamy, které ve zdroji zmizely,
                    // a co zbylo po posledním běhu Převést (zápis, který selhal).
                    'standard'  => $standard === null || $standard->fills === [] ? '' : $this->count($standard->missingRows()),
                    'findings'  => $counted ? $this->count($area->findings() + count($area->convertFindings())) : '',
                    'children'  => $diff === null ? '' : $this->childSummary($diff),
                    'converted' => (string) $this->formatDateTime($area->convertedAt()),
                    'locked'    => $area->locked
                        ? trim(($lockers[$lockedBy] ?? '') . ' ' . (string) $this->formatDateTime($area->row['locked_at'] ?? null))
                        : '',
                    '_action'   => isset($area->row['id']) ? [
                        'id'     => 'openArea',
                        'kind'   => 'open_viewer',
                        'target' => ['viewerId' => self::AREAS_VIEWER, 'recordId' => (int) $area->row['id']],
                    ] : null,
                ];
            }
            $blocks[] = [
                'type'    => 'table',
                'columns' => [
                    ['id' => 'area', 'label' => $this->text('steps.area', 'Area'), 'link' => true],
                    ['id' => 'mode', 'label' => $this->text('steps.mode', 'Mode')],
                    ['id' => 'state', 'label' => $this->text('steps.state', 'State')],
                    ['id' => 'toDecide', 'label' => $this->text('steps.toDecide', 'To decide'), 'align' => 'right'],
                    ['id' => 'create', 'label' => $this->text('steps.create', 'Create'), 'align' => 'right'],
                    ['id' => 'update', 'label' => $this->text('steps.update', 'Update'), 'align' => 'right'],
                    ['id' => 'archive', 'label' => $this->text('steps.archive', 'Archive'), 'align' => 'right'],
                    ['id' => 'restore', 'label' => $this->text('steps.restore', 'Restore'), 'align' => 'right'],
                    ['id' => 'standard', 'label' => $this->text('steps.standard', 'Default rows'), 'align' => 'right'],
                    ['id' => 'findings', 'label' => $this->text('steps.findings', 'Findings'), 'align' => 'right'],
                    ['id' => 'children', 'label' => $this->text('steps.children', 'Dependent records')],
                    ['id' => 'converted', 'label' => $this->text('steps.converted', 'Converted at')],
                    ['id' => 'locked', 'label' => $this->text('steps.locked', 'Marked as done')],
                ],
                'rows' => array_map(static fn (array $row): array => array_filter($row, static fn (mixed $cell): bool => $cell !== null), $rows),
            ];
            // Návrh způsobu od zdroje (D82) — dokud o oblasti nikdo nerozhodl.
            foreach ($step->areas as $area) {
                if ($area->mode === AreaMode::Undecided && $area->proposedMode() !== null) {
                    $blocks[] = ['type' => 'hint', 'text' => $this->text(
                        'steps.modeProposed',
                        '{area} — the source proposes: {mode} — {reason}',
                        [
                            'area'   => $area->area->name,
                            'mode'   => $this->enumLabel(self::AREA_MODES_CFG_ITEM, $area->proposedMode()->value),
                            'reason' => $area->proposedReason(),
                        ],
                    )];
                }
            }
            // Oblast `settings` (D73): pod krokem i její plán po parametrech.
            foreach ($step->areas as $area) {
                if ($area->settings?->diff === null) {
                    continue;
                }
                $blocks[] = ['type' => 'hint', 'text' => $this->text('steps.parameters', '{area} — parameters', ['area' => $area->area->name])];
                $blocks[] = $this->settingsTable($area->settings->diff);
            }
            // Parametry, které nastavuje způsob oblasti (`modeParameters`, D84).
            foreach ($step->areas as $area) {
                if ($area->standard?->parameters === null) {
                    continue;
                }
                $blocks[] = ['type' => 'hint', 'text' => $this->text('steps.modeParameters', '{area} — parameters set by the mode', ['area' => $area->area->name])];
                $blocks[] = $this->settingsTable($area->standard->parameters, true);
            }
        }
        return ['type' => 'composite', 'blocks' => $blocks];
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
        return $this->userNamesOf(array_map(static fn (Job $job): ?int => $job->user, $jobs));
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
                'config'      => $this->configFilesText($snapshot),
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
                ['id' => 'config', 'label' => $this->text('snapshot.config', 'Config files')],
            ],
            'rows' => $rows,
        ];
    }

    /**
     * Konfigurační soubory zdroje ve snímku (D74): kolik jich snímek nese
     * a které profil chtěl, ale snímek je nemá — s důvodem (na zdroji není /
     * zdroj neposkytuje; starší balík důvod nenese). Prázdné u snímku, jehož
     * profil žádné nejmenoval.
     *
     * @param array<string, mixed> $snapshot
     */
    private function configFilesText(array $snapshot): string
    {
        $files = ConfigFile::listFromStored($snapshot['manifest'] ?? null);
        if ($files === []) {
            return '';
        }
        $missing = ConfigFile::missingEntries($files);
        $groups = ConfigFile::missingByReason($missing);
        $parts = [$this->count(count($files) - count($missing))];
        if ($groups[ConfigFile::REASON_ABSENT] !== []) {
            $parts[] = $this->text('snapshot.configAbsent', 'not on the source: {files}', ['files' => implode(', ', $groups[ConfigFile::REASON_ABSENT])]);
        }
        if ($groups[ConfigFile::REASON_NOT_PROVIDED] !== []) {
            $parts[] = $this->text('snapshot.configNotProvided', 'not provided by the source: {files}', ['files' => implode(', ', $groups[ConfigFile::REASON_NOT_PROVIDED])]);
        }
        if ($groups['unknown'] !== []) {
            $parts[] = $this->text('snapshot.configMissing', 'missing: {files}', ['files' => implode(', ', $groups['unknown'])]);
        }
        return implode(' · ', $parts);
    }

    /** @param array<string, mixed> $row */
    private function title(array $row): string
    {
        $name = trim((string) ($row['name'] ?? ''));
        return $name !== '' ? $name : (string) $row['code'];
    }
}
