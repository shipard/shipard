<?php

declare(strict_types=1);

namespace Shipard\Tests\Integration\Imports;

use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Auth\CurrentUser;
use Shipard\Core\I18n\ConfigLocalizer;
use Shipard\Core\Reports\Export\ReportExportContextFactory;
use Shipard\Core\Reports\Export\ReportExporter;
use Shipard\Core\Reports\Export\ReportExportFormat;
use Shipard\Core\Reports\DbFiscalPeriodProvider;
use Shipard\Core\Reports\ReportDefinition;
use Shipard\Core\Reports\ReportRegistry;
use Shipard\Core\Reports\ReportRequest;
use Shipard\Core\Reports\ReportResult;
use Shipard\Core\Reports\ReportRunner;
use Shipard\Core\Utils\JsoncParser;
use Shipard\Module\Imports\Core\Bridge\BridgeComposer;
use Shipard\Module\Imports\Core\Connector\AccountTurnoverSource;
use Shipard\Module\Imports\Core\Connector\ImportConnector;
use Shipard\Module\Imports\Core\Connector\ImportConnectors;
use Shipard\Module\Imports\Core\Connector\ImportPeriod;
use Shipard\Module\Imports\Core\Maps\EntryDecisions;
use Shipard\Module\Imports\Core\Maps\MapStore;
use Shipard\Module\Imports\Core\Raw\RawRegistry;
use Shipard\Module\Imports\Core\Raw\RawSnapshotReader;
use Shipard\Module\Imports\Core\Reports\AccountBridgeBuilder;
use Shipard\Module\Test\ImportConnector\TestSystemConnector;

/**
 * Builder můstku s konektory testu — zkompilovaná konfigurace zdroje dat
 * konektor `testSystem` nezná (fixture modul v něm zapnutý není) a runner
 * staví builder bez argumentů. Zdroje převodu omezuje na zdroje testu:
 * sdílený zdroj dat může mít otevřené i jiné.
 */
final class AccountBridgeTestBuilder extends AccountBridgeBuilder
{
    public static ?ImportConnectors $registry = null;

    /** @var list<string> kódy zdrojů převodu tohoto testu */
    public static array $codes = [];

    protected function openSources(ReportRequest $request): array
    {
        return array_values(array_filter(
            parent::openSources($request),
            static fn (array $source): bool => in_array((string) $source['code'], self::$codes, true),
        ));
    }

    protected function connectors(ReportRequest $request): ImportConnectors
    {
        return self::$registry ?? new ImportConnectors(['testSystem' => new TestSystemConnector()]);
    }
}

/**
 * Report „Převodní můstek účtů“ (#185 D43, U7) přes `ReportRunner` nad
 * syntetickým snímkem: obraty z deníku fixtury seskupené podle nového účtu,
 * kontroly, zdroje, které můstek přeskočí, a export.
 *
 * Fixtura má deník za roky 2022–2024, zdroj dat testů jiné fiskální roky —
 * test si proto zakládá vlastní roky s náhodným názvem a po sobě je maže.
 */
final class AccountBridgeReportTest extends ImportMapsTestCase
{
    private const string REPORT = 'imports.core.accountBridge';
    private const string AC = 'accounts';
    private const string YEARS = 'economy_codebooks_fiscal_years';
    private const string MONTHS = 'economy_codebooks_fiscal_months';
    private const int USER = 7;

    private ConfigRuntime $config;

    /** @var list<int> */
    private array $yearIds = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach ([self::YEARS, self::MONTHS] as $table) {
            if (!isset($this->tables[$table])) {
                $this->markTestSkipped("Zdroj dat nemá tabulku {$table}.");
            }
        }
        $this->config = $this->connectorConfig();
        AccountBridgeTestBuilder::$registry = null;
        AccountBridgeTestBuilder::$codes = [$this->code->code()];
    }

    protected function onTearDown(): void
    {
        // Úklid rodiče (surové databáze) musí proběhnout, i když ten vlastní selže.
        try {
            AccountBridgeTestBuilder::$registry = null;
            AccountBridgeTestBuilder::$codes = [];
            CurrentUser::reset();
            if ($this->yearIds !== []) {
                $this->db->deleteWhere(self::MONTHS, '[fiscal_year] IN %in', $this->yearIds);
                $this->db->deleteWhere(self::YEARS, '[id] IN %in', $this->yearIds);
            }
        } finally {
            parent::onTearDown();
        }
    }

    // ── Pomocníci ──────────────────────────────────────────────────────────

    /** Fiskální rok nového zdroje dat pro kalendářní rok fixtury; vrací jeho název. */
    private function fiscalYear(int $year): string
    {
        $name = $this->prefix . '-' . $year;
        $id = $this->db->insertRow(self::YEARS, [
            'name' => $name,
            'doc_number_prefix' => substr((string) $year, 2),
            'date_begin' => "{$year}-01-01",
            'date_end' => "{$year}-12-31",
            'currency' => 'czk',
            'docState' => 40,
            'docStateMain' => 3,
        ]);
        $this->yearIds[] = $id;
        for ($month = 1; $month <= 12; $month++) {
            $begin = new \DateTimeImmutable(sprintf('%d-%02d-01', $year, $month));
            $this->db->insertRow(self::MONTHS, [
                'fiscal_year' => $id,
                'date_begin' => $begin->format('Y-m-d'),
                'date_end' => $begin->modify('last day of this month')->format('Y-m-d'),
                'period_type' => 1,
                'calendar_year' => $year,
                'calendar_month' => $month,
            ]);
        }
        return $name;
    }

    private function registry(): ReportRegistry
    {
        $declarations = JsoncParser::parseFile(dirname(__DIR__, 3) . '/modules/imports/core/config/reports.jsonc');
        $registry = new ReportRegistry();
        foreach ($declarations as $declaration) {
            $registry->add(ReportDefinition::fromArray(
                ['builder' => AccountBridgeTestBuilder::class] + ConfigLocalizer::localize($declaration, 'cs'),
                'imports.core',
            ));
        }
        return $registry;
    }

    /** @param array<string, string> $params */
    private function report(string $year, array $params = [], int $monthFrom = 1, int $monthTo = 12): ReportResult
    {
        $runner = new ReportRunner(
            $this->registry(),
            $this->db,
            $this->config,
            $this->dsConfig->getId(),
            'cs',
            country: $this->dsConfig->getCountry(),
            dsConfig: $this->dsConfig,
        );
        return $runner->run(self::REPORT, ['fiscalYear' => $year, 'monthFrom' => (string) $monthFrom, 'monthTo' => (string) $monthTo] + $params);
    }

    /** @return list<string> řádky zkráceně: `druh účet|název|MD|D|stav|návrh`, čísla účtů bez prefixu testu */
    private function outline(ReportResult $result): array
    {
        $lines = [];
        foreach ($result->rows as $row) {
            $lines[] = str_replace($this->prefix, '', implode('|', [
                $row->kind->value . ' ' . ($row->account ?? '-'),
                $row->label,
                isset($row->values['turnover']) ? $row->values['turnover']['md'] : '',
                isset($row->values['turnover']) ? $row->values['turnover']['d'] : '',
                $row->values['state'] ?? '',
                $row->values['proposedBy'] ?? '',
            ]));
        }
        return $lines;
    }

    /** @return array<string, string> kód zprávy → závažnost */
    private static function messageCodes(ReportResult $result): array
    {
        $codes = [];
        foreach ($result->messages as $message) {
            $codes[$message->code] = $message->severity->value;
        }
        return $codes;
    }

    private function approveEntry(string $account): void
    {
        $entry = $this->store->entry((int) $this->entries(self::AC)[$account]['id']);
        (new EntryDecisions($this->db, $this->targets(), $this->config, null, $this->connectors()))->approve($entry, $this->map(self::AC), self::USER);
    }

    // ── Testy ──────────────────────────────────────────────────────────────

    public function testBridgeForAYearGroupsTurnoversByTheNewAccount(): void
    {
        $this->targetAccount($this->account('501'), 'Spotřeba materiálu v cíli');
        $this->targetAccount($this->account('321'), 'Dodavatelé v cíli');
        $this->loadSnapshot();
        $this->refresher()->refresh($this->code);
        $this->store->updateEntry((int) $this->entries(self::AC)['501']['id'], ['state' => 'approved', 'approved_by' => self::USER]);
        $year = $this->fiscalYear(2023);

        $result = $this->report($year);

        // Obraty roku 2023 z deníku fixtury: MD 2 500 = D 2 500.
        $this->assertSame([
            'subtotal 221|Bankovní účet (založí se)|0|250||',
            'detail 221|Bankovní účet|0|250|Navrženo|V cíli chybí',
            'subtotal 321|Dodavatelé v cíli|250|2250||',
            'detail 321|Dodavatelé|250|2250|Navrženo|Stejný kód',
            'subtotal 501|Spotřeba materiálu v cíli|750|0||',
            'detail 501|Spotřeba materiálu|750|0|Schváleno|Stejný kód',
            'subtotal 518|Ostatní služby (založí se)|1500|0||',
            'detail 518|Ostatní služby|1500|0|Navrženo|V cíli chybí',
            'total -|Celkem|2500|2500||',
        ], $this->outline($result));
        $this->assertSame('ok', $result->status->value);
        $this->assertSame([], $result->messages);
        $this->assertSame(['turnover', 'state', 'proposedBy'], array_map(static fn ($column) => $column->id, $result->columns));
        $this->assertSame(['Obrat', 'Stav položky mapy', 'Návrh'], array_map(static fn ($column) => $column->label, $result->columns));
        $this->assertSame('sides', $result->columns[0]->display);

        // Řádek starého účtu vede na svou položku mapy.
        $this->assertSame(
            ['kind' => 'open_viewer', 'target' => ['viewerId' => 'imports.core.mapEntries', 'recordId' => (int) $this->entries(self::AC)['501']['id']]],
            $result->rows[5]->link,
        );

        // Jen k řešení: schválený účet 501 zmizí, celkem sčítá zbytek.
        $issues = $this->outline($this->report($year, ['show' => BridgeComposer::SHOW_ISSUES]));
        $this->assertCount(7, $issues);
        $this->assertNotContains('detail 501|Spotřeba materiálu|750|0|Schváleno|Stejný kód', $issues);
        $this->assertSame('total -|Celkem|1750|2500||', $issues[6]);

        // Čtvrtletí bere jen své měsíce: ve 2Q je jediný zápis 321 / 221.
        $this->assertSame([
            'subtotal 221|Bankovní účet (založí se)|0|250||',
            'detail 221|Bankovní účet|0|250|Navrženo|V cíli chybí',
            'subtotal 321|Dodavatelé v cíli|250|0||',
            'detail 321|Dodavatelé|250|0|Navrženo|Stejný kód',
            'total -|Celkem|250|250||',
        ], $this->outline($this->report($year, [], 4, 6)));
    }

    public function testApprovedCreateTakesTheNameFromTheConvertedRecord(): void
    {
        $this->loadSnapshot();
        $this->refresher()->refresh($this->code);
        $year = $this->fiscalYear(2023);

        // Schválení účet nezakládá (D68) — do Převést má dovětek „(založí se)“.
        $this->approveEntry('518');
        $approved = $this->outline($this->report($year));
        $this->assertContains('subtotal 518|Ostatní služby (založí se)|1500|0||', $approved);
        $this->assertContains('detail 518|Ostatní služby|1500|0|Schváleno|V cíli chybí', $approved);
        // Schválené rozhodnutí už není k řešení.
        $this->assertNotContains(
            'detail 518|Ostatní služby|1500|0|Schváleno|V cíli chybí',
            $this->outline($this->report($year, ['show' => BridgeComposer::SHOW_ISSUES])),
        );

        // Převedený účet se hledá podle původu záznamu; název v cíli pak může žít vlastním životem.
        $number = $this->account('518');
        $this->db->insertRow(self::ACCOUNTS, [
            'number' => $number, 'name' => 'Služby přejmenované v cíli', 'account_level' => 4,
            'g1' => substr($number, 0, 1), 'g2' => substr($number, 0, 2), 'g3' => substr($number, 0, 3),
            'docState' => 40, 'docStateMain' => 3,
            'source_kind' => 'import.' . $this->code->kind, 'source_ref' => $number,
        ]);
        $after = $this->outline($this->report($year));
        $this->assertContains('subtotal 518|Služby přejmenované v cíli|1500|0||', $after);
        $this->assertContains('detail 518|Ostatní služby|1500|0|Schváleno|V cíli chybí', $after);

        // Řádek lidí se stejným číslem převedený účet není.
        $this->db->updateWhere(self::ACCOUNTS, ['source_kind' => null, 'source_ref' => null], '[number] = %s', $number);
        $this->assertContains('subtotal 518|Ostatní služby (založí se)|1500|0||', $this->outline($this->report($year)));
    }

    public function testChecksReportUnmappedSkippedAndUnbalancedTurnovers(): void
    {
        $this->loadSnapshot();
        $this->refresher()->refresh($this->code);
        // Rok 2022: 501 a 321 se zakládají, 395 má jednostranný zápis.
        $entries = $this->entries(self::AC);
        $this->store->updateEntry((int) $entries['395']['id'], ['state' => 'approved', 'action' => 'skip', 'proposed_by' => 'user']);
        $this->store->updateEntry((int) $entries['321']['id'], ['state' => 'unmapped', 'action' => null, 'proposed_by' => null]);
        $year = $this->fiscalYear(2022);

        $result = $this->report($year);

        $this->assertSame([
            'subtotal 501|Spotřeba materiálu (založí se)|1000|0||',
            'detail 501|Spotřeba materiálu|1000|0|Navrženo|V cíli chybí',
            'subtotal -|Nepřevádí se|200|0||',
            'detail 395|Vnitřní zúčtování|200|0|Schváleno|Uživatel',
            'subtotal -|Bez rozhodnutí|0|1000||',
            'detail 321|Dodavatelé|0|1000|Bez rozhodnutí|',
            'total -|Celkem|1200|1000||',
        ], $this->outline($result));
        $this->assertSame('warnings', $result->status->value);
        $this->assertSame([
            BridgeComposer::CODE_UNMAPPED => 'warning',
            BridgeComposer::CODE_SKIPPED => 'warning',
            BridgeComposer::CODE_UNBALANCED => 'warning',
        ], self::messageCodes($result));

        $messages = array_column(array_map(static fn ($message) => $message->toArray(), $result->messages), null, 'code');
        $this->assertSame("Účty bez rozhodnutí s obratem: 1 (MD 0,00, D 1\u{a0}000,00).", $messages[BridgeComposer::CODE_UNMAPPED]['text']);
        $this->assertSame('rows.4', $messages[BridgeComposer::CODE_UNMAPPED]['rowRef']);
        $this->assertStringStartsWith('Účty označené „nepřevádět“ mají v období obrat: 1 (MD 200,00, D 0,00).', $messages[BridgeComposer::CODE_SKIPPED]['text']);
        $this->assertSame('rows.2', $messages[BridgeComposer::CODE_SKIPPED]['rowRef']);
        $this->assertSame(
            "Obraty MD a D zdroje se v období nerovnají: MD 1\u{a0}200,00, D 1\u{a0}000,00, rozdíl 200,00.",
            $messages[BridgeComposer::CODE_UNBALANCED]['text'],
        );
        $this->assertSame('rows.6', $messages[BridgeComposer::CODE_UNBALANCED]['rowRef']);
    }

    public function testMapThatWasNotRefreshedLeavesEverythingUnmapped(): void
    {
        $this->loadSnapshot();
        $year = $this->fiscalYear(2023);

        $result = $this->report($year);

        $this->assertSame([
            'subtotal -|Bez rozhodnutí|2500|2500||',
            'detail 221|V mapě účtů chybí|0|250|Bez rozhodnutí|',
            'detail 321|V mapě účtů chybí|250|2250|Bez rozhodnutí|',
            'detail 501|V mapě účtů chybí|750|0|Bez rozhodnutí|',
            'detail 518|V mapě účtů chybí|1500|0|Bez rozhodnutí|',
            'total -|Celkem|2500|2500||',
        ], $this->outline($result));
        $this->assertSame(
            [BridgeComposer::CODE_UNMAPPED => 'warning', AccountBridgeBuilder::CODE_MAP_MISSING => 'info'],
            self::messageCodes($result),
        );
        $this->assertNull($result->rows[1]->link);
    }

    public function testSourcesThatCannotBeBridgedAreSkippedWithAMessage(): void
    {
        $year = $this->fiscalYear(2023);

        // Otevřený zdroj bez snímku.
        $this->registry->createSource($this->code, null);
        $result = $this->report($year);
        $this->assertSame([], $result->rows);
        $this->assertSame([AccountBridgeBuilder::CODE_NO_SNAPSHOT => 'info'], self::messageCodes($result));
        $this->assertSame('ok', $result->status->value);

        // Snímek je, konektor ve zdroji dat chybí.
        $this->loadSnapshot();
        AccountBridgeTestBuilder::$registry = new ImportConnectors();
        $result = $this->report($year);
        $this->assertSame([AccountBridgeBuilder::CODE_NO_CONNECTOR => 'info'], self::messageCodes($result));
        $this->assertStringContainsString('testSystem', $result->messages[0]->text);

        // Konektor bez rozhraní obratů můstek nepodporuje.
        AccountBridgeTestBuilder::$registry = new ImportConnectors(['testSystem' => new class implements ImportConnector {
            public function fiscalYears(RawSnapshotReader $raw): array
            {
                return [];
            }

            public function maps(): array
            {
                return [];
            }

            public function sourceValues(string $mapId, RawSnapshotReader $raw, ImportPeriod $period): iterable
            {
                return [];
            }
        }]);
        $result = $this->report($year);
        $this->assertSame([], $result->rows);
        $this->assertSame([AccountBridgeBuilder::CODE_NOT_SUPPORTED => 'info'], self::messageCodes($result));
        $this->assertSame('Konektor druhu zdroje testSystem převodní můstek nepodporuje — přeskočen.', $result->messages[0]->text);

        // Zamčený zdroj převod ukončil — do můstku nepatří vůbec.
        AccountBridgeTestBuilder::$registry = null;
        $this->db->updateWhere(RawRegistry::SOURCES, ['state' => 'locked'], '[id] = %i', (int) $this->sourceRow($this->code)['id']);
        $result = $this->report($year);
        $this->assertSame([], $result->rows);
        $this->assertSame([AccountBridgeBuilder::CODE_NO_SOURCES => 'info'], self::messageCodes($result));
    }

    public function testOneFailingSourceDoesNotBreakTheReport(): void
    {
        $this->loadSnapshot();
        $this->refresher()->refresh($this->code);
        $year = $this->fiscalYear(2023);

        // Druhý zdroj, jehož konektor při čtení obratů spadne.
        // Dva otevřené zdroje dnes nevzniknou (D75) — první se na dobu načtení zamkne.
        $broken = $this->newSource();
        $working = $this->code;
        $this->lockSource($working);
        $this->code = $broken;
        $this->loadSnapshot();
        $this->code = $working;
        $this->reopenSource($working);
        AccountBridgeTestBuilder::$codes = [$working->code(), $broken->code()];
        $this->db->updateWhere(RawRegistry::SOURCES, ['source_kind' => 'brokenSystem'], '[code] = %s', $broken->code());
        AccountBridgeTestBuilder::$registry = new ImportConnectors([
            'testSystem' => new TestSystemConnector(),
            'brokenSystem' => new class implements ImportConnector, AccountTurnoverSource {
                public function fiscalYears(RawSnapshotReader $raw): array
                {
                    return [];
                }

                public function maps(): array
                {
                    return (new TestSystemConnector())->maps();
                }

                public function sourceValues(string $mapId, RawSnapshotReader $raw, ImportPeriod $period): iterable
                {
                    return [];
                }

                public function accountsMapId(): string
                {
                    return 'accounts';
                }

                public function accountTurnovers(RawSnapshotReader $raw, string $dateFrom, string $dateTo): iterable
                {
                    throw new \RuntimeException('journal table is gone');
                }
            },
        ]);

        $result = $this->report($year);

        $this->assertSame('errors', $result->status->value);
        $failed = array_values(array_filter($result->messages, static fn ($message): bool => $message->code === AccountBridgeBuilder::CODE_SOURCE_FAILED));
        $this->assertCount(1, $failed);
        $this->assertSame('error', $failed[0]->severity->value);
        // Při více zdrojích zpráva jmenuje zdroj a řádky zdravého zdroje zůstávají.
        $this->assertStringStartsWith($broken->code() . ': Obraty zdroje se nepodařilo načíst: journal table is gone', $failed[0]->text);
        $labels = array_map(static fn ($row): string => $row->label, $result->rows);
        $this->assertContains('Celkem ' . $working->code(), $labels);
        $this->assertSame(['source:' . $working->code()], array_values(array_filter(
            array_map(static fn ($row): ?string => $row->key, $result->rows),
            static fn (?string $key): bool => $key !== null && str_starts_with($key, 'source:'),
        )));
    }

    public function testReportExportsToXlsxAndCsv(): void
    {
        $this->targetAccount($this->account('501'), 'Spotřeba materiálu v cíli');
        $this->loadSnapshot();
        $this->refresher()->refresh($this->code);
        $result = $this->report($this->fiscalYear(2023));

        $definition = $this->registry()->get(self::REPORT);
        $this->assertNotNull($definition);
        $context = (new ReportExportContextFactory('Test company', $this->config, 'cs', new DbFiscalPeriodProvider($this->db)))
            ->create($definition, $result);
        $exporter = new ReportExporter();

        $xlsx = $exporter->export($result, ReportExportFormat::Xlsx, $context);
        $this->assertStringStartsWith('PK', $xlsx->body);
        $this->assertStringStartsWith('prevodni-mustek-uctu-', $xlsx->fileName);
        $this->assertStringEndsWith('.xlsx', $xlsx->fileName);

        $csv = $exporter->export($result, ReportExportFormat::Csv, $context);
        $lines = preg_split('/\r\n/', trim(substr($csv->body, 3)));
        $this->assertSame('Účet;Název;"Obrat — MD";"Obrat — D";"Obrat — Zůstatek";"Stav položky mapy";Návrh', $lines[0]);
        $this->assertContains($this->account('501') . ';"Spotřeba materiálu v cíli";750,00;0,00;750,00;;', $lines);
        $this->assertContains($this->account('501') . ';"Spotřeba materiálu";750,00;0,00;750,00;Navrženo;"Stejný kód"', $lines);
    }
}
