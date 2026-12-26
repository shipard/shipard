<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Core\Exchange\Dataset;

use PHPUnit\Framework\TestCase;
use Shipard\Module\Core\Exchange\Dataset\DatasetManifest;
use Shipard\Module\Core\Exchange\Dataset\DatasetPreflight;
use Shipard\Module\Core\Exchange\Dataset\DatasetReader;
use Shipard\Module\Core\Exchange\Dataset\DatasetWriter;

class DatasetPreflightTest extends TestCase
{
    private string $tmp;

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/shpd_preflight_' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        DatasetReader::removeTree($this->tmp);
    }

    /** @return array<string, mixed> */
    public static function person(): array
    {
        return [
            'format' => 'shpd.persons.person', 'formatVersion' => '1.0', 'personType' => 'company', 'country' => 'cz',
            'companyId' => '12345678', 'name' => ['fullName' => 'Acme s.r.o.'],
            'applyOptions' => ['mergeStrategy' => 'createOnly', 'matchStrategy' => 'identifiersOnly', 'targetDocState' => 40],
        ];
    }

    /** @return array<string, mixed> */
    public static function item(): array
    {
        return [
            'format' => 'shpd.items.item', 'formatVersion' => '1.0', 'code' => 'K-001', 'name' => 'Konzultace',
            'kind' => ['code' => 'service'], 'unit' => 'h', 'status' => ['docState' => 40],
        ];
    }

    /** @return array<string, mixed> */
    public static function doc(): array
    {
        return [
            'format' => 'shpd.docs.document', 'formatVersion' => '1.0', 'docType' => 'invoiceReceived',
            'selfParty' => 'customer', 'supplier' => ['ref' => '@F00001', 'name' => 'Acme s.r.o.', 'companyId' => '12345678'],
            'dates' => ['issueDate' => '2026-06-01', 'accountingDate' => '2026-06-01'],
            'currency' => 'CZK', 'vat' => ['mode' => 'fromBase', 'place' => 'domestic', 'registration' => '@cz'],
            'rows' => [['rowKind' => 'item', 'item' => ['ref' => '@K-001', 'name' => 'Konzultace'], 'unit' => 'hour',
                        'quantity' => 1.0, 'unitPrice' => 100.0, 'totalPrice' => 100.0, 'vat' => ['code' => 'cz-110', 'pct' => 21.0]]],
            'applyOptions' => ['targetDocState' => 10],
        ];
    }

    /** @return array<string, mixed> */
    public static function registryDoc(): array
    {
        return [
            'format' => 'shpd.dataset.registryDocument.v1',
            'document' => ['schema' => 'shpd.registry.document.v1', 'docType' => 'contract', 'title' => 'Smlouva', 'kindFields' => new \stdClass()],
            'docState' => 40, 'sourceKind' => 'mail', 'binder' => 'Smlouvy', 'created' => '2026-02-01T09:30:00',
            'attachments' => [['file' => 'smlouva.pdf', 'mimeType' => 'application/pdf']],
        ];
    }

    /** @return array<string, mixed> */
    public static function mail(): array
    {
        return [
            'format' => 'shpd.mail.incomingMessage', 'formatVersion' => '1.0', 'messageId' => 'MSG-20260601-0001',
            'mailbox' => 'default', 'subject' => 'Faktura', 'senderEmail' => 'a@b.example', 'receivedAt' => '2026-06-01T07:55:10',
            'docState' => 40, 'analysisState' => 30,
            'attachments' => [['file' => 'faktura.pdf']],
            'analyses' => [['analyzedAt' => '2026-06-01T08:00:00', 'status' => 2, 'modelName' => 'm', 'promptVersion' => 'v1',
                            'canonicalJson' => ['format' => 'shpd.docs.document', 'attachments' => [['ref' => 'att:1']]]]],
        ];
    }

    /**
     * Kurzovní lístek (#121 D10) — denní lístek ČNB.
     *
     * @param array<string, mixed> $override
     * @return array<string, mixed>
     */
    /**
     * Výpis sekce bank (#131 fáze 2a): příjem od odběratele, výplata mezd bez
     * partnera a VS, poplatek s výslovným pohybem.
     *
     * @param array<string, mixed> $override
     * @return array<string, mixed>
     */
    public static function bankStatement(array $override = []): array
    {
        return array_replace([
            'format'      => 'shpd.dataset.bankStatement.v1',
            'bankAccount' => 'BU1',
            'statement'   => [
                'statementNumber' => '1/2026', 'externalId' => 'BU1-2026-01', 'periodStart' => '2026-01-01', 'periodEnd' => '2026-01-31',
                'openingBalance' => 480000.0, 'closingBalance' => 417647.0, 'currency' => 'CZK',
            ],
            'transactions' => [
                ['externalId' => 'BU1-202601-001', 'amount' => -70896.0, 'dateTransaction' => '2026-01-12',
                 'counterpartyAccount' => '1000000019/0800', 'counterpartyName' => 'Hromadný příkaz — mzdy', 'message' => 'Výplata mezd 12/2025'],
                ['externalId' => 'BU1-202601-002', 'amount' => 8712.0, 'dateTransaction' => '2026-01-13',
                 'counterpartyAccount' => '2440913574/0300', 'counterpartyName' => 'Autodoprava Kopretina s.r.o.', 'paymentReference' => '1260001'],
                ['externalId' => 'BU1-202601-003', 'amount' => -169.0, 'dateTransaction' => '2026-01-31',
                 'message' => 'Poplatek za vedení účtu', 'operation' => 'fee.out'],
            ],
            'docState' => 40,
        ], $override);
    }

    /**
     * Obálka zakázky (#131 fáze 2b, D30) — periodická s předpisem a dvěma
     * vystavenými obdobími (jedno koncept měsíce kotvy).
     *
     * @param array<string, mixed> $override
     * @return array<string, mixed>
     */
    public static function workOrder(array $override = []): array
    {
        return array_replace([
            'format'    => 'shpd.dataset.workOrder.v1',
            'workOrder' => [
                'number' => 'S0001', 'sequenceNumber' => 1, 'numberSeries' => 'S', 'title' => 'Správa IT — Kopretina',
                'state' => 'confirmed', 'dateStart' => '2023-04-01',
                'customer' => ['name' => 'Autodoprava Kopretina s.r.o.', 'country' => 'cz', 'companyId' => '12345678', 'taxId' => 'CZ12345678', 'vatId' => 'CZ12345678'],
                'currency' => 'czk',
                'invoicing' => [
                    'periodicity' => 'month', 'invoiceFrom' => '2026-01-01', 'docText' => 'Správa IT — paušál {období}',
                    'numberSeries' => 'invno', 'bankAccount' => 'BU2',
                ],
            ],
            'rows' => [
                ['item' => 'SPRAVA-IT', 'description' => 'Správa IT — měsíční paušál', 'quantity' => 1.0, 'unit' => 'mnth', 'unitPrice' => 16000.0, 'vatCode' => 'cz-120'],
            ],
            'periods' => [
                ['from' => '2026-01-01', 'to' => '2026-01-31', 'state' => 'issued', 'docNumber' => '1260001'],
                ['from' => '2026-10-01', 'to' => '2026-10-31', 'state' => 'issued', 'docNumber' => '!0000000155'],
            ],
        ], $override);
    }

    /**
     * Obálka karty majetku (#131 fáze 2c, D40) — server zařazený ručně,
     * typ názvem, účetní skupina kódem.
     *
     * @param array<string, mixed> $override
     * @return array<string, mixed>
     */
    public static function asset(array $override = []): array
    {
        return array_replace([
            'format' => 'shpd.dataset.asset.v1',
            'asset'  => [
                'assetNumber' => 'MA0001', 'name' => 'Server 1U, 2× CPU, 64 GB RAM', 'type' => 'Výpočetní technika',
                'category' => 'tangible', 'tracking' => 'single', 'accountingGroup' => '022',
                'taxMethod' => 'straight', 'taxRule' => 'cz-1', 'accMethod' => 'as_tax', 'state' => 'confirmed',
            ],
            'events' => [
                ['kind' => 'activation', 'scope' => 'both', 'date' => '2026-02-14', 'amount' => 150000.0, 'origin' => 'manual'],
            ],
        ], $override);
    }

    public static function exchangeRateList(array $override = []): array
    {
        return array_merge([
            'format' => 'shpd.exchangeRates.list.v1', 'listType' => 'cz.cnb.daily', 'homeCurrency' => 'CZK',
            'validFrom' => '2026-06-05', 'listNumber' => '110',
            'rates' => [['currency' => 'EUR', 'amount' => 1, 'rate' => 24.325], ['currency' => 'JPY', 'amount' => 100, 'rate' => 15.871]],
        ], $override);
    }

    /**
     * Sada v temp složce; `$mutate(DatasetWriter)` může přidat/přepsat soubory.
     */
    public function writeSet(?callable $mutate = null, array $counts = [], ?string $country = null): string
    {
        $w = DatasetWriter::create($this->tmp . '/set');
        $w->writeJsonc('setup/binders.jsonc', ['format' => 'shpd.dataset.setup.v1', 'table' => 'binders', 'rows' => [['name' => 'Smlouvy', 'docState' => 40]]]);
        $w->writeJsonc('persons/0001-acme.jsonc', self::person());
        $w->writeJsonc('items/0001-k-001.jsonc', self::item());
        $w->writeJsonc('docs/0001-koncept-invni.jsonc', self::doc());
        $w->writeJsonc('registry/0001-smlouva.jsonc', self::registryDoc());
        $w->writeRaw('registry/0001-smlouva.files/smlouva.pdf', '%PDF');
        $w->writeJsonc('mail/0001-msg-20260601-0001.jsonc', self::mail());
        $w->writeRaw('mail/0001-msg-20260601-0001.files/faktura.pdf', '%PDF');
        if ($mutate !== null) {
            $mutate($w);
        }
        $w->writeManifest(new DatasetManifest('demo', 'Demo', null, 'fixed', '2026-08-26T10:00:00Z',
            $counts ?: ['setup' => 1, 'persons' => 1, 'items' => 1, 'docs' => 1, 'registry' => 1, 'mail' => 1],
            country: $country));
        return $this->tmp . '/set';
    }

    // ── kurzovní lístky (#121 D10) ─────────────────────────────────────────

    public function testBankStatementsAreValidatedAgainstSchema(): void
    {
        $counts = ['setup' => 1, 'persons' => 1, 'items' => 1, 'docs' => 1, 'bank' => 1, 'registry' => 1, 'mail' => 1];
        $dir = $this->writeSet(static function (DatasetWriter $w): void {
            $w->writeJsonc('bank/0001-bu1-2026-01.jsonc', self::bankStatement());
        }, $counts);

        $result = (new DatasetPreflight())->check(DatasetReader::open($dir));

        $this->assertSame([], $result['errors'], implode("\n", $result['errors']));
        $this->assertSame([], $result['warnings']);
    }

    public function testInvalidBankStatementIsAnError(): void
    {
        // Partner se v sadě nepřenáší (partnerId), účet jde kódem, stav jen 10 / 40.
        $counts = ['setup' => 1, 'persons' => 1, 'items' => 1, 'docs' => 1, 'bank' => 1, 'registry' => 1, 'mail' => 1];
        $dir = $this->writeSet(static function (DatasetWriter $w): void {
            $w->writeJsonc('bank/0001-bad.jsonc', self::bankStatement([
                'docState' => 80,
                'transactions' => [['externalId' => 'x', 'amount' => 1.0, 'dateTransaction' => '2026-01-02', 'partnerId' => 5]],
            ]));
        }, $counts);

        $result = (new DatasetPreflight())->check(DatasetReader::open($dir));

        $this->assertCount(1, $result['errors']);
        $this->assertStringContainsString('bank/0001-bad.jsonc', $result['errors'][0]);
    }

    public function testWorkOrdersAreValidatedAgainstSchema(): void
    {
        // #131 fáze 2b: obálka zakázky s přirozenými klíči; období jen vystavená.
        $counts = ['setup' => 1, 'persons' => 1, 'items' => 1, 'workOrders' => 2, 'docs' => 1, 'registry' => 1, 'mail' => 1];
        $dir = $this->writeSet(static function (DatasetWriter $w): void {
            $w->writeJsonc('workOrders/0001-s0001.jsonc', self::workOrder());
            $w->writeJsonc('workOrders/0002-p0001.jsonc', [
                'format'    => 'shpd.dataset.workOrder.v1',
                'workOrder' => ['number' => 'P0001', 'numberSeries' => 'P', 'title' => 'Výměna sítě', 'state' => 'finished',
                                'dateStart' => '2026-03-17', 'dateEnd' => '2026-04-22', 'customer' => ['name' => 'X', 'companyId' => '1']],
            ]);
        }, $counts);

        $result = (new DatasetPreflight())->check(DatasetReader::open($dir));

        $this->assertSame([], $result['errors'], implode("\n", $result['errors']));
        $this->assertSame([], $result['warnings']);
    }

    public function testDocSeriesAsObjectIsAnError(): void
    {
        // #166 D17: řada dokladů je kód; tvar {docType, code} ze sad před #166 neplatí (D14).
        $counts = ['setup' => 1, 'persons' => 1, 'items' => 1, 'workOrders' => 1, 'docs' => 1, 'registry' => 1, 'mail' => 1];
        $dir = $this->writeSet(static function (DatasetWriter $w): void {
            $order = self::workOrder();
            $order['workOrder']['invoicing']['numberSeries'] = ['docType' => 'invno'];
            $w->writeJsonc('workOrders/0001-old-shape.jsonc', $order);
        }, $counts);

        $result = (new DatasetPreflight())->check(DatasetReader::open($dir));

        $this->assertNotSame([], $result['errors']);
        $this->assertStringContainsString('numberSeries', implode("\n", $result['errors']));
    }

    public function testInvalidWorkOrderIsAnError(): void
    {
        // Reference jsou přirozené klíče (řada kódem, ne id), období jen `issued` s dokladem.
        $counts = ['setup' => 1, 'persons' => 1, 'items' => 1, 'workOrders' => 1, 'docs' => 1, 'registry' => 1, 'mail' => 1];
        $dir = $this->writeSet(static function (DatasetWriter $w): void {
            $w->writeJsonc('workOrders/0001-bad.jsonc', self::workOrder([
                'workOrder' => ['numberSeries' => 3] + self::workOrder()['workOrder'],
                'periods'   => [['from' => '2026-03-01', 'to' => '2026-03-31', 'state' => 'planned']],
            ]));
        }, $counts);

        $result = (new DatasetPreflight())->check(DatasetReader::open($dir));

        $this->assertCount(1, $result['errors']);
        $this->assertStringContainsString('workOrders/0001-bad.jsonc', $result['errors'][0]);
    }

    public function testAssetsAreValidatedAgainstSchema(): void
    {
        // #131 fáze 2c: obálka karty s přirozenými klíči; události s původem,
        // drobný majetek s daty a cenou na kartě, cizí majetek s vlastníkem.
        $counts = ['setup' => 1, 'persons' => 1, 'items' => 1, 'assets' => 2, 'docs' => 1, 'registry' => 1, 'mail' => 1];
        $dir = $this->writeSet(static function (DatasetWriter $w): void {
            $w->writeJsonc('assets/0001-ma0001.jsonc', self::asset());
            $w->writeJsonc('assets/0002-ma0002.jsonc', [
                'format' => 'shpd.dataset.asset.v1',
                'asset'  => [
                    'assetNumber' => 'MA0002', 'name' => 'Vrtačka', 'category' => 'small', 'tracking' => 'single',
                    'foreign' => true, 'owner' => ['name' => 'Půjčovna s.r.o.', 'country' => 'cz', 'companyId' => '12345678'],
                    'acquiredDate' => '2025-03-01', 'disposedDate' => '2026-01-31', 'price' => 4990.0, 'state' => 'archived',
                ],
            ]);
        }, $counts);

        $result = (new DatasetPreflight())->check(DatasetReader::open($dir));

        $this->assertSame([], $result['errors'], implode("\n", $result['errors']));
        $this->assertSame([], $result['warnings']);
    }

    public function testInvalidAssetIsAnError(): void
    {
        // Reference jsou přirozené klíče (typ názvem, ne id), události nesou původ jen manual / import.
        $counts = ['setup' => 1, 'persons' => 1, 'items' => 1, 'assets' => 1, 'docs' => 1, 'registry' => 1, 'mail' => 1];
        $dir = $this->writeSet(static function (DatasetWriter $w): void {
            $w->writeJsonc('assets/0001-bad.jsonc', self::asset([
                'asset'  => ['type' => 5] + self::asset()['asset'],
                'events' => [['kind' => 'depreciation', 'scope' => 'acc', 'date' => '2026-03-31', 'amount' => 3000.0, 'origin' => 'system']],
            ]));
        }, $counts);

        $result = (new DatasetPreflight())->check(DatasetReader::open($dir));

        $this->assertCount(1, $result['errors']);
        $this->assertStringContainsString('assets/0001-bad.jsonc', $result['errors'][0]);
    }

    public function testExchangeRateListsAreValidatedAgainstSchema(): void
    {
        $dir = $this->writeSet(static function (DatasetWriter $w): void {
            $w->writeJsonc('exchangeRates/0001-cz.cnb.daily-2026-06-05.jsonc', self::exchangeRateList());
            $w->writeJsonc('exchangeRates/0002-cz.cnb.other-2026-06-01.jsonc', self::exchangeRateList(['listType' => 'cz.cnb.other', 'validFrom' => '2026-06-01', 'validTo' => '2026-06-30']));
        }, ['setup' => 1, 'exchangeRates' => 2, 'persons' => 1, 'items' => 1, 'docs' => 1, 'registry' => 1, 'mail' => 1]);
        $result = (new DatasetPreflight())->check(DatasetReader::open($dir));
        $this->assertSame([], $result['errors']);
        $this->assertSame([], $result['warnings']);
    }

    public function testInvalidExchangeRateListIsAnErrorAndCountsAreChecked(): void
    {
        $dir = $this->writeSet(static function (DatasetWriter $w): void {
            $w->writeJsonc('exchangeRates/0001-bad.jsonc', self::exchangeRateList(['rates' => [['currency' => 'eur', 'amount' => 0, 'rate' => 24.3]]]));
        }, ['setup' => 1, 'exchangeRates' => 2, 'persons' => 1, 'items' => 1, 'docs' => 1, 'registry' => 1, 'mail' => 1]);
        $result = (new DatasetPreflight())->check(DatasetReader::open($dir));
        $this->assertCount(1, $result['errors']);
        $this->assertStringContainsString('exchangeRates/0001-bad.jsonc', $result['errors'][0]);
        $this->assertContains('manifest counts.exchangeRates = 2, v sadě je souborů 1', $result['warnings']);
    }

    // ── země sady vs. DS (#103 D24) ────────────────────────────────────────

    public function testCountryMismatchIsAnError(): void
    {
        $result = (new DatasetPreflight())->check(DatasetReader::open($this->writeSet(country: 'sk')), 'cz');

        $this->assertCount(1, $result['errors']);
        $this->assertStringContainsString("country 'sk'", $result['errors'][0]);
        $this->assertStringContainsString("'cz'", $result['errors'][0]);
    }

    public function testCountryMatchPasses(): void
    {
        $result = (new DatasetPreflight())->check(DatasetReader::open($this->writeSet(country: 'cz')), 'CZ');

        $this->assertSame([], $result['errors']);
    }

    public function testCountryCheckIsSkippedWithoutManifestCountry(): void
    {
        $result = (new DatasetPreflight())->check(DatasetReader::open($this->writeSet()), 'sk');

        $this->assertSame([], $result['errors']);
    }

    public function testCountryCheckIsSkippedWithoutDsCountry(): void
    {
        $set = $this->writeSet(country: 'sk');

        $this->assertSame([], (new DatasetPreflight())->check(DatasetReader::open($set), null)['errors']);
        $this->assertSame([], (new DatasetPreflight())->check(DatasetReader::open($set), '')['errors']);
    }

    // ── sekce modulů a doplňky (#224 U2, U3) ────────────────────────────────

    /** Registr se sekcí fixturového doplňku `test.datasetSection`. */
    private function moduleSections(): \Shipard\Module\Core\Exchange\Dataset\DatasetSections
    {
        $fixtures = dirname(__DIR__, 5) . '/Fixtures/modules';
        \Shipard\Core\Module\ModuleClassLoader::register(new \Shipard\Core\Module\ModulePathResolver([
            dirname(__DIR__, 6) . '/modules', $fixtures,
        ]));
        return \Shipard\Module\Core\Exchange\Dataset\DatasetSections::forTree(
            new \Shipard\Core\Module\ModulePathResolver([$fixtures]),
        );
    }

    private function restoreClassLoader(): void
    {
        \Shipard\Core\Module\ModuleClassLoader::register(new \Shipard\Core\Module\ModulePathResolver([
            dirname(__DIR__, 6) . '/modules',
        ]));
    }

    public function testModuleSectionFilesAreValidatedAgainstTheSchemaOfTheSection(): void
    {
        $counts = ['setup' => 1, 'persons' => 1, 'items' => 1, 'docs' => 1, 'registry' => 1, 'mail' => 1, 'testThings' => 2];
        $dir = $this->writeSet(static function (DatasetWriter $w): void {
            $w->writeJsonc('testThings/0001-a.jsonc', ['format' => 'shpd.dataset.testThing.v1', 'code' => 'a']);
            $w->writeJsonc('testThings/0002-b.jsonc', ['format' => 'shpd.dataset.testThing.v1', 'name' => 'bez kódu']);
        }, $counts);
        try {
            $sections = $this->moduleSections();
            $result = (new DatasetPreflight())->check(DatasetReader::open($dir), null, $sections);
            // Bez registru se sekce modulů nekontrolují (dataset-verify, evaluace).
            $plain = (new DatasetPreflight())->check(DatasetReader::open($dir));
        } finally {
            $this->restoreClassLoader();
        }

        $this->assertCount(1, $result['errors']);
        $this->assertStringStartsWith('testThings/0002-b.jsonc: ', $result['errors'][0]);
        $this->assertSame([], $result['warnings']);
        $this->assertSame([], $result['enableAddons']);
        $this->assertSame([], $plain['errors']);
        $this->assertSame([], $plain['enableAddons']);
    }

    public function testModuleSectionCountsAreCheckedLikeCoreSections(): void
    {
        $counts = ['setup' => 1, 'persons' => 1, 'items' => 1, 'docs' => 1, 'registry' => 1, 'mail' => 1, 'testThings' => 3];
        $dir = $this->writeSet(static function (DatasetWriter $w): void {
            $w->writeJsonc('testThings/0001-a.jsonc', ['format' => 'shpd.dataset.testThing.v1', 'code' => 'a']);
        }, $counts);
        try {
            $result = (new DatasetPreflight())->check(DatasetReader::open($dir), null, $this->moduleSections());
        } finally {
            $this->restoreClassLoader();
        }

        $this->assertSame([], $result['errors']);
        $this->assertSame(['manifest counts.testThings = 3, v sadě je souborů 1'], $result['warnings']);
    }

    public function testAddonsCheckGetsTheModuleSectionsOfTheSetAndItsErrorsBlock(): void
    {
        $dir = $this->writeSet(static function (DatasetWriter $w): void {
            $w->writeJsonc('testThings/0001-a.jsonc', ['format' => 'shpd.dataset.testThing.v1', 'code' => 'a']);
        });
        $fixtures = dirname(__DIR__, 5) . '/Fixtures/modules';
        try {
            $sections = $this->moduleSections();
            $resolver = new \Shipard\Core\Module\ModulePathResolver([$fixtures]);
            $addons = static fn (bool $free): \Shipard\Module\Core\Exchange\Dataset\DatasetAddons
                => new \Shipard\Module\Core\Exchange\Dataset\DatasetAddons(
                    new \Shipard\Core\Module\DataSourceAddons(
                        \Shipard\Core\Module\ModuleLoader::loadAllModules($resolver),
                        [],
                        $resolver,
                        \Shipard\Core\Module\ModulePolicy::none(),
                        'abcd-efgh-ijkl-mnop',
                    ),
                    $sections,
                    $free,
                );
            // Manifest doplněk neuvádí → sekce bez doplňku.
            $missing = (new DatasetPreflight())->check(DatasetReader::open($dir), null, $sections, $addons(true));
        } finally {
            $this->restoreClassLoader();
        }

        $this->assertSame(
            ["sekce 'testThings/' patří modulu test.datasetSection, který manifest neuvádí v addons a zdroj dat ho nemá zapnutý"],
            $missing['errors'],
        );
        $this->assertSame([], $missing['enableAddons']);
    }

    public function testAddonToEnableIsReturnedOnlyWhenTheWholeCheckPasses(): void
    {
        $fixtures = dirname(__DIR__, 5) . '/Fixtures/modules';
        $write = function (bool $validPerson): string {
            DatasetReader::removeTree($this->tmp . '/set');
            $w = DatasetWriter::create($this->tmp . '/set');
            $w->writeJsonc('persons/0001-acme.jsonc', $validPerson ? self::person() : ['format' => 'shpd.persons.person']);
            $w->writeJsonc('testThings/0001-a.jsonc', ['format' => 'shpd.dataset.testThing.v1', 'code' => 'a']);
            $w->writeManifest(new DatasetManifest('demo', 'Demo', null, 'fixed', '2026-08-26T10:00:00Z',
                ['persons' => 1, 'testThings' => 1], addons: ['test.datasetSection']));
            return $this->tmp . '/set';
        };
        try {
            $sections = $this->moduleSections();
            $resolver = new \Shipard\Core\Module\ModulePathResolver([$fixtures]);
            $addons = new \Shipard\Module\Core\Exchange\Dataset\DatasetAddons(
                new \Shipard\Core\Module\DataSourceAddons(
                    \Shipard\Core\Module\ModuleLoader::loadAllModules($resolver), [], $resolver,
                    \Shipard\Core\Module\ModulePolicy::none(), 'abcd-efgh-ijkl-mnop',
                ),
                $sections,
                true,
            );
            $ok = (new DatasetPreflight())->check(DatasetReader::open($write(true)), null, $sections, $addons);
            $broken = (new DatasetPreflight())->check(DatasetReader::open($write(false)), null, $sections, $addons);
        } finally {
            $this->restoreClassLoader();
        }

        $this->assertSame([], $ok['errors']);
        $this->assertSame(['test.datasetSection'], $ok['enableAddons']);
        // Chyba jinde v sadě = nezapne se nic.
        $this->assertNotSame([], $broken['errors']);
        $this->assertSame([], $broken['enableAddons']);
    }

    public function testValidSetPassesWithoutErrorsOrWarnings(): void
    {
        $result = (new DatasetPreflight())->check(DatasetReader::open($this->writeSet()));

        $this->assertSame([], $result['errors']);
        $this->assertSame([], $result['warnings']);
    }

    public function testSchemaViolationsAreReportedPerFile(): void
    {
        $set = $this->writeSet(static function (DatasetWriter $w): void {
            $bad = self::person();
            unset($bad['country']);
            $w->writeJsonc('persons/0002-bad.jsonc', $bad);
            $w->writeJsonc('mail/0002-bad.jsonc', ['format' => 'shpd.mail.incomingMessage', 'formatVersion' => '1.0']);
        });

        $result = (new DatasetPreflight())->check(DatasetReader::open($set));

        $this->assertCount(2, $result['errors']);
        $this->assertStringStartsWith('persons/0002-bad.jsonc:', $result['errors'][0]);
        $this->assertStringStartsWith('mail/0002-bad.jsonc:', $result['errors'][1]);
        // counts nesedí (2 soubory v persons/mail vs. manifest 1)
        $this->assertCount(2, $result['warnings']);
    }

    public function testSemanticValidatorErrorsBlockToo(): void
    {
        $set = $this->writeSet(static function (DatasetWriter $w): void {
            $doc = self::doc();
            // DocumentValidator: pole partner faktura nenese (partner_not_supported).
            // Povinná pole pokyn nehlídá (#166 D45) — chybějící datum by prošlo.
            $doc['partner'] = '@F00001';
            $w->writeJsonc('docs/0001-koncept-invni.jsonc', $doc);
        });

        $result = (new DatasetPreflight())->check(DatasetReader::open($set));

        $this->assertCount(1, $result['errors']);
        $this->assertStringStartsWith('docs/0001-koncept-invni.jsonc:', $result['errors'][0]);
    }

    public function testMissingAttachmentIsWarning(): void
    {
        $set = $this->writeSet(static function (DatasetWriter $w): void {
            unlink($w->getRootDir() . '/mail/0001-msg-20260601-0001.files/faktura.pdf');
        });

        $result = (new DatasetPreflight())->check(DatasetReader::open($set));

        $this->assertSame([], $result['errors']);
        $this->assertCount(1, $result['warnings']);
        $this->assertStringContainsString("příloha 'faktura.pdf' v sadě chybí", $result['warnings'][0]);
    }

    public function testInvalidManifestIsTheOnlyError(): void
    {
        mkdir($this->tmp . '/set', 0755, true);
        file_put_contents($this->tmp . '/set/manifest.jsonc', json_encode([
            'format' => 'shpd.dataset.v1', 'name' => 'demo', 'title' => 'Demo', 'dateMode' => 'relative', 'created' => '2026-08-26T10:00:00Z',
        ]));

        $result = (new DatasetPreflight())->check(DatasetReader::open($this->tmp . '/set'));

        $this->assertCount(1, $result['errors']);
        $this->assertStringContainsString("Not implemented: dateMode 'relative'", $result['errors'][0]);
    }
}
