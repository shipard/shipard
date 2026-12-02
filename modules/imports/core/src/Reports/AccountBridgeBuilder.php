<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Reports;

use Shipard\Core\Logging\ErrorLogger;
use Shipard\Core\Reports\ReportBuilder;
use Shipard\Core\Reports\ReportColumn;
use Shipard\Core\Reports\ReportMessage;
use Shipard\Core\Reports\ReportMessageSeverity;
use Shipard\Core\Reports\ReportRequest;
use Shipard\Core\Reports\ReportResult;
use Shipard\Core\Reports\ReportRow;
use Shipard\Core\Reports\ReportRowKind;
use Shipard\Module\Imports\Core\Bridge\BridgeComposer;
use Shipard\Module\Imports\Core\Bridge\BridgeSection;
use Shipard\Module\Imports\Core\Bridge\BridgeTexts;
use Shipard\Module\Imports\Core\Connector\AccountTurnoverSource;
use Shipard\Module\Imports\Core\Connector\ImportConnectors;
use Shipard\Module\Imports\Core\Maps\EntryAction;
use Shipard\Module\Imports\Core\Maps\MapStore;
use Shipard\Module\Imports\Core\Maps\TargetTables;
use Shipard\Module\Imports\Core\Raw\RawRegistry;
use Shipard\Module\Imports\Core\Raw\RawSnapshotReader;
use Shipard\Module\Imports\Core\Raw\SourceCode;
use Shipard\Module\Imports\Core\Raw\SourceState;

/**
 * Report „Převodní můstek účtů“ (#185 D8, D23, D34, D43): obraty starých
 * účtů ve zvoleném období seskupené podle nového účtu, na který je mapa
 * posílá — podklad, nad kterým účetní mapu účtů schvaluje.
 *
 * **Report nad vlastní evidencí** (docs/reports.md §6): nečte deník zdroje
 * dat, ale surovou vrstvu (obraty dodá konektor s rozhraním
 * {@see AccountTurnoverSource}) a mapy převodu. Nic nezapisuje.
 *
 * Období je období **nového** zdroje dat — builder z něj vezme první
 * a poslední den a obraty zdroje filtruje podle data. Počítá každý otevřený
 * zdroj převodu; zdroj bez snímku, konektoru nebo rozhraní se přeskočí se
 * zprávou a chyba jednoho zdroje report neshodí. Pravidla řádků a kontrol
 * drží {@see BridgeComposer}.
 */
class AccountBridgeBuilder implements ReportBuilder
{
    public const string CODE_NO_SOURCES = 'imports.bridge.noSources';
    public const string CODE_NO_CONFIG = 'imports.bridge.noDataSourceConfig';
    public const string CODE_NO_SNAPSHOT = 'imports.bridge.noSnapshot';
    public const string CODE_NO_CONNECTOR = 'imports.bridge.noConnector';
    public const string CODE_NOT_SUPPORTED = 'imports.bridge.notSupported';
    public const string CODE_MAP_MISSING = 'imports.bridge.mapMissing';
    public const string CODE_SOURCE_FAILED = 'imports.bridge.sourceFailed';

    public function build(ReportRequest $request): ReportResult
    {
        $texts = new BridgeTexts($request->config, $request->language);
        $rows = [];
        $messages = [];

        $sources = $request->dsConfig === null ? [] : $this->openSources($request);
        if ($request->dsConfig === null) {
            $messages[] = new ReportMessage(
                ReportMessageSeverity::Error,
                self::CODE_NO_CONFIG,
                $texts->t('bridge.msg.noConfig', 'The report did not get the data source configuration.'),
            );
        } elseif ($sources === []) {
            $messages[] = new ReportMessage(
                ReportMessageSeverity::Info,
                self::CODE_NO_SOURCES,
                $texts->t('bridge.msg.noSources', 'No import source is open.'),
            );
        }

        if ($sources !== []) {
            [$dateFrom, $dateTo] = $this->periodDates($request);
            $several = count($sources) > 1;
            $composer = new BridgeComposer($texts);
            $context = new BridgeContext($request, $this->connectors($request), $texts, $composer, $dateFrom, $dateTo);

            foreach ($sources as $source) {
                $code = (string) $source['code'];
                try {
                    $section = $this->section($context, $source, $several);
                } catch (\Throwable $e) {
                    // Jeden zdroj report neshodí (U4) — čísla ale nejsou úplná, proto chyba.
                    ErrorLogger::logException($e, "Account bridge: source {$code} failed");
                    $section = new BridgeSection([], [[
                        'severity' => ReportMessageSeverity::Error,
                        'code' => self::CODE_SOURCE_FAILED,
                        'text' => $texts->t('bridge.msg.failed', 'The turnovers of the source could not be read: {error}', ['error' => $e->getMessage()]),
                        'row' => null,
                    ]]);
                }

                $offset = count($rows);
                if ($several && $section->rows !== []) {
                    // Nadpis zdroje — řádek bez hodnot; posouvá řádky části o jeden.
                    $name = trim((string) ($source['name'] ?? ''));
                    $rows[] = new ReportRow(ReportRowKind::Subtotal, 0, null, $name !== '' ? $code . ' — ' . $name : $code, [], 'source:' . $code);
                    $offset++;
                }
                array_push($rows, ...$section->rows);
                foreach ($section->notes as $note) {
                    $messages[] = new ReportMessage(
                        $note['severity'],
                        $note['code'],
                        $several ? $texts->t('bridge.msg.ofSource', '{source}: {text}', ['source' => $code, 'text' => $note['text']]) : $note['text'],
                        $note['row'] === null ? null : 'rows.' . ($offset + $note['row']),
                    );
                }
            }
        }

        return new ReportResult(
            reportId: $request->reportId,
            params: $request->params,
            dataSource: $request->dataSource,
            messages: $messages,
            columns: [
                new ReportColumn('turnover', ReportColumn::TYPE_MONEY, $texts->t('bridge.column.turnover', 'Turnover'), ReportColumn::DISPLAY_SIDES),
                new ReportColumn('state', ReportColumn::TYPE_TEXT, $texts->t('bridge.column.state', 'Map entry state')),
                new ReportColumn('proposedBy', ReportColumn::TYPE_TEXT, $texts->t('bridge.column.proposedBy', 'Proposal')),
            ],
            rows: $rows,
        );
    }

    /** Konektory zdroje dat (přepsatelné v testech — fixture konektor ve zdroji dat zapnutý není). */
    protected function connectors(ReportRequest $request): ImportConnectors
    {
        return ImportConnectors::fromConfig($request->config);
    }

    /** Cílové tabulky map (přepsatelné v testech). */
    protected function targets(ReportRequest $request): TargetTables
    {
        $dsConfig = $request->dsConfig ?? throw new \RuntimeException('Account bridge needs the data source configuration');
        return TargetTables::forDataSource($request->db, $dsConfig);
    }

    /**
     * Jeden zdroj převodu: obraty z konektoru, položky mapy účtů jedním
     * dotazem, názvy cílů jedním dotazem.
     *
     * @param array<string, mixed> $source řádek `imports_core_sources`
     */
    private function section(BridgeContext $context, array $source, bool $several): BridgeSection
    {
        $request = $context->request;
        $texts = $context->texts;
        $dsConfig = $request->dsConfig ?? throw new \RuntimeException('Account bridge needs the data source configuration');
        $sourceId = (int) $source['id'];
        $code = SourceCode::parse((string) $source['code']);
        $kind = (string) $source['source_kind'];

        $skip = static fn (string $messageCode, string $text): BridgeSection => new BridgeSection([], [[
            'severity' => ReportMessageSeverity::Info,
            'code' => $messageCode,
            'text' => $text,
            'row' => null,
        ]]);

        if ((new RawRegistry($request->db))->activeSnapshot($sourceId) === null) {
            return $skip(self::CODE_NO_SNAPSHOT, $texts->t('bridge.msg.noSnapshot', 'The source has no active snapshot — skipped.'));
        }
        $connector = $context->connectors->get($kind);
        if ($connector === null) {
            return $skip(self::CODE_NO_CONNECTOR, $texts->t(
                'bridge.msg.noConnector',
                'The data source has no connector for the source kind {kind} — skipped.',
                ['kind' => $kind],
            ));
        }
        if (!$connector instanceof AccountTurnoverSource) {
            return $skip(self::CODE_NOT_SUPPORTED, $texts->t(
                'bridge.msg.notSupported',
                'The connector of the source kind {kind} does not support the account bridge — skipped.',
                ['kind' => $kind],
            ));
        }

        $reader = RawSnapshotReader::forSource($request->db, $dsConfig, $code);
        try {
            $turnovers = [];
            foreach ($connector->accountTurnovers($reader, $context->dateFrom, $context->dateTo) as $turnover) {
                $turnovers[] = $turnover;
            }
        } finally {
            $reader->disconnect();
        }

        $mapKey = $connector->accountsMapId();
        $store = new MapStore($request->db);
        $map = $store->findMap($sourceId, $mapKey);
        $entries = $map === null ? [] : $store->entriesOf((int) $map['id']);
        $table = (string) ($map['target_table'] ?? $context->connectors->map($kind, $mapKey)?->targetTable ?? '');

        $targets = $context->targets ??= $this->targets($request);
        $keyColumn = $table === '' ? null : $targets->keyColumn($table);

        // Názvy jen těch cílů, na které vede účet s obratem. Převod na cíl
        // se hledá klíčem; „založit“ podle původu záznamu (D68) — bez řádku,
        // který převodník z položky založil, má účet dovětek „(založí se)“.
        $keys = [];
        $creates = [];
        foreach ($turnovers as $turnover) {
            $entry = $entries[$turnover->key] ?? null;
            $action = (string) ($entry['action'] ?? '');
            if ($action === EntryAction::Map->value && is_string($entry['target_ref'] ?? null) && str_starts_with($entry['target_ref'], '@')) {
                $keys[] = substr($entry['target_ref'], 1);
            } elseif ($action === EntryAction::Create->value && $keyColumn !== null && is_array($entry['create_values'] ?? null)) {
                $creates[$turnover->key] = trim((string) ($entry['create_values'][$keyColumn] ?? ''));
            }
        }
        $names = $table === '' ? [] : $targets->names($table, $keys, $request->language);
        if ($table !== '' && $creates !== []) {
            $converted = $targets->lineageRows($table, $kind, array_map('strval', array_keys($creates)), $request->language);
            foreach ($creates as $sourceKey => $key) {
                if ($key !== '' && isset($converted[$sourceKey])) {
                    $names[$key] ??= $converted[$sourceKey]['name'];
                }
            }
        }

        $section = $context->composer->compose(
            $code->code(),
            $turnovers,
            $entries,
            $keyColumn,
            $names,
            (string) ($request->params['show'] ?? BridgeComposer::SHOW_ALL),
            $several ? $texts->t('bridge.totalOf', 'Total {source}', ['source' => $code->code()]) : null,
        );
        if ($map !== null) {
            return $section;
        }
        // Mapa ještě nevznikla — všechny obraty jsou nezmapované a člověk má vědět proč.
        return new BridgeSection($section->rows, [...$section->notes, [
            'severity' => ReportMessageSeverity::Info,
            'code' => self::CODE_MAP_MISSING,
            'text' => $texts->t('bridge.msg.mapMissing', 'The account map has not been refreshed yet — all turnovers are unmapped.'),
            'row' => null,
        ]]);
    }

    /**
     * Otevřené zdroje převodu podle kódu. Zamčený zdroj převod ukončil
     * a do můstku nepatří; otevřený zdroj bez snímku se ohlásí zprávou.
     * Přepsatelné v testech — sdílený zdroj dat může mít i cizí zdroje.
     *
     * @return list<array<string, mixed>>
     */
    protected function openSources(ReportRequest $request): array
    {
        return array_values(array_filter(
            (new RawRegistry($request->db))->sources(),
            static fn (array $source): bool => (string) $source['state'] === SourceState::Open->value,
        ));
    }

    /**
     * První a poslední den zvoleného období nového zdroje dat.
     *
     * @return array{0: string, 1: string}
     */
    private function periodDates(ReportRequest $request): array
    {
        $range = $request->range ?? throw new \RuntimeException("Report '{$request->reportId}' requires a fiscal period");
        $row = $request->db->fetchRow(
            'SELECT MIN([date_begin]) AS [date_from], MAX([date_end]) AS [date_to]'
            . ' FROM [economy_codebooks_fiscal_months] WHERE [id] IN %in',
            $range->monthIdsInRange,
        );
        $from = self::date($row['date_from'] ?? null);
        $to = self::date($row['date_to'] ?? null);
        if ($from === null || $to === null) {
            throw new \RuntimeException("Report '{$request->reportId}': the fiscal period has no months");
        }
        return [$from, $to];
    }

    private static function date(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        return $value instanceof \DateTimeInterface ? $value->format('Y-m-d') : substr((string) $value, 0, 10);
    }
}
