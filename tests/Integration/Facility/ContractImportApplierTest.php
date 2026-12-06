<?php

declare(strict_types=1);

namespace Shipard\Tests\Integration\Facility;

use Shipard\Api\DocumentEventHandlerLoader;
use Shipard\Api\DocumentLoader;
use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Module\ModulePathResolver;
use Shipard\Module\Facility\Buildings\ContractDocument;
use Shipard\Module\Facility\Buildings\ContractInvoicingSource;
use Shipard\Module\Facility\Buildings\ContractKindDocument;
use Shipard\Module\Facility\Buildings\Import\ContractImportApplier;
use Shipard\Module\Core\Exchange\Records\RecordFormatContext;
use Shipard\Module\Facility\Buildings\Import\ContractImportResult;
use Shipard\Module\Facility\Buildings\Import\ContractRecordFormat;
use Shipard\Tests\Integration\IntegrationTestCase;

/**
 * Pokyn `shpd.buildings.contract.v1` nad skutečnými dokumenty (#185 D130):
 * hlavička s místy a původem, řádky předpisu, cílový stav s číslem podle
 * druhu, výchozí místo druhu, přepisy jen odlišné od druhu, existující
 * původ a kontrola bez zápisu, která nechá tabulky i čítač čísel.
 *
 * Unit test aplikátoru zápisy jen zaznamenává; tady běží skutečný
 * `ContractDocument` (šablona řádků, čítač, zámky řádků) a transakce.
 */
class ContractImportApplierTest extends IntegrationTestCase
{
    private const PREFIX = 'IT-BLX';
    private const CODE = 'ITX';
    private const SOURCE_KIND = 'import.test';

    private ContractImportApplier $applier;
    private ContractRecordFormat $format;
    private int $kindId;
    private int $customerId;
    private int $seriesId;
    private int $unitId;
    /** @var list<int> dvě místnosti a parkovací stání */
    private array $placeIds = [];

    protected function setUp(): void
    {
        parent::setUp();

        if (!isset($this->tables[ContractDocument::ROWS_TABLE])) {
            $this->markTestSkipped('Zdroj dat nemá zapnutý doplněk facility.buildings s fakturací smluv.');
        }
        if (!$this->dsConfig->isFree()) {
            $this->markTestSkipped('Test zapisuje a maže smlouvy — jen nad zdrojem dat s třídou `free`.');
        }
        $series = $this->db->fetchSingle(
            'SELECT [id] FROM [docs_core_number_series] WHERE [doc_type] = %s AND [docState] = 40 ORDER BY [id] LIMIT 1',
            'invno',
        );
        $unit = $this->db->fetchSingle('SELECT [id] FROM [core_units] WHERE [system_code] = %s AND [docState] = 40 LIMIT 1', 'mnth');
        $placeKinds = $this->db->getDibiConnection()->fetchPairs(
            'SELECT [type], MIN([id]) FROM [base_places_kinds] WHERE [type] IN %in AND [docState] = 40 GROUP BY [type]',
            ['room', 'spot'],
        );
        if ($series === null || $unit === null || count($placeKinds) < 2) {
            $this->markTestSkipped('Zdroj dat nemá řadu faktur vydaných, jednotku měsíc nebo druhy míst (místnost, stání).');
        }
        $this->seriesId = (int) $series;
        $this->unitId = (int) $unit;

        $this->purge();

        foreach ([['201', 'room'], ['202', 'room'], ['P1', 'spot']] as $pos => [$name, $type]) {
            $this->placeIds[] = $this->db->insertRow('base_places_places', [
                'name' => self::PREFIX . ' ' . $name, 'kind' => (int) $placeKinds[$type], 'order_pos' => $pos,
                'docState' => 40, 'docStateMain' => 3,
            ]);
        }
        $this->kindId = $this->db->insertRow(ContractKindDocument::TABLE, [
            'name' => self::PREFIX . ' kancelář', 'type' => 'office', 'number_code' => self::CODE,
            'number_pattern' => '%C-%Y-%4', 'reset_scope' => 'yearly', 'default_place' => $this->placeIds[0],
            'inv_doc_type' => 'invno', 'inv_number_series' => $this->seriesId, 'inv_due_days' => 14,
            'docState' => 40, 'docStateMain' => 3,
        ]);
        // Šablona řádků druhu — import ji kopírovat nesmí.
        $this->db->insertRow(ContractDocument::KIND_ROWS_TABLE, [
            'kind' => $this->kindId, 'order_pos' => 1, 'description' => self::PREFIX . ' Šablona',
            'quantity' => '1.0000', 'unit_price' => '999.0000',
        ]);
        $this->customerId = $this->db->insertRow('base_persons_persons', [
            'person_id' => self::PREFIX . '-1', 'person_type' => 2,
            'full_name' => self::PREFIX . ' nájemce', 'last_name' => self::PREFIX . ' nájemce', 'first_name' => '',
            'docState' => 40, 'docStateMain' => 3,
        ]);

        $resolver = new ModulePathResolver([dirname(__DIR__, 3) . '/modules']);
        $config = ConfigRuntime::load($this->realDsPath, 'cs');
        $dibi = $this->db->getDibiConnection();
        $documents = DocumentLoader::load($this->dsConfig, $resolver);
        $dispatcher = DocumentEventHandlerLoader::load($this->dsConfig, $resolver, $dibi, $config);
        $this->applier = ContractImportApplier::create($dibi, $config, $this->dsConfig, $documents, $this->tables, $dispatcher);
        $this->format = new ContractRecordFormat(
            new RecordFormatContext($this->db, $config, $this->dsConfig, $documents, $this->tables, $dispatcher),
        );
    }

    protected function onTearDown(): void
    {
        if (isset($this->tables[ContractDocument::ROWS_TABLE]) && $this->dsConfig->isFree()) {
            $this->purge();
        }
    }

    /** Smaže vše, co test založil (i zbytky po spadlém běhu). */
    private function purge(): void
    {
        $dibi = $this->db->getDibiConnection();
        $kinds = $dibi->fetchPairs('SELECT [id], [id] FROM [' . ContractKindDocument::TABLE . '] WHERE [number_code] = %s', self::CODE);
        if ($kinds !== []) {
            $contracts = $dibi->fetchPairs('SELECT [id], [id] FROM [' . ContractDocument::TABLE . '] WHERE [kind] IN %in', $kinds);
            if ($contracts !== []) {
                $dibi->query('DELETE FROM [' . ContractDocument::ROWS_TABLE . '] WHERE [contract] IN %in', $contracts);
                $dibi->query('DELETE FROM [' . ContractInvoicingSource::PERIODS_TABLE . '] WHERE [contract] IN %in', $contracts);
                $dibi->query('DELETE FROM [' . ContractDocument::PLACES_TABLE . '] WHERE [contract] IN %in', $contracts);
                $dibi->query('DELETE FROM [' . ContractDocument::TABLE . '] WHERE [id] IN %in', $contracts);
            }
            $dibi->query('DELETE FROM [' . ContractDocument::KIND_ROWS_TABLE . '] WHERE [kind] IN %in', $kinds);
            $dibi->query('DELETE FROM [' . ContractDocument::COUNTERS_TABLE . '] WHERE [kind] IN %in', $kinds);
            $dibi->query('DELETE FROM [' . ContractKindDocument::TABLE . '] WHERE [id] IN %in', $kinds);
        }
        $dibi->query('DELETE FROM [base_places_places] WHERE [name] LIKE %like~', self::PREFIX . ' ');
        $dibi->query('DELETE FROM [base_persons_persons] WHERE [person_id] = %s', self::PREFIX . '-1');
    }

    /**
     * @param array<string, mixed> $contract
     * @param array<string, mixed>|null $invoicing přepisy bloku fakturace, `null` = smlouva se nefakturuje
     * @param list<int>|null $places
     * @param list<array<string, mixed>>|null $rows
     * @return array<string, mixed>
     */
    private function payload(string $ref, array $contract = [], ?array $invoicing = [], ?array $places = null, ?array $rows = null): array
    {
        return [
            'format'   => 'shpd.buildings.contract.v1',
            'source'   => ['kind' => self::SOURCE_KIND, 'ref' => $ref],
            'contract' => $contract + [
                'kind' => $this->kindId, 'title' => self::PREFIX . ' smlouva ' . $ref, 'state' => 'confirmed',
                'customer' => $this->customerId, 'dateStart' => '2027-03-01', 'dateEnd' => null,
                'invoicing' => $invoicing === null ? null : $invoicing + [
                    'periodicity' => 'month', 'invoiceFrom' => '2027-03-01', 'docText' => 'Pronájem kanceláře',
                    'docType' => 'invno', 'numberSeries' => $this->seriesId, 'dueDays' => 14,
                ],
            ],
            'places' => $places ?? [$this->placeIds[1], $this->placeIds[0]],
            'rows'   => $rows ?? [
                ['item' => null, 'description' => self::PREFIX . ' Nájemné', 'quantity' => 1, 'unit' => 'mnth', 'unitPrice' => 4500],
                ['item' => null, 'description' => self::PREFIX . ' Služby', 'quantity' => 2, 'unit' => null, 'unitPrice' => 800, 'validFrom' => '2027-06-01'],
            ],
        ];
    }

    private function assertOk(ContractImportResult $result): ContractImportResult
    {
        $this->assertTrue(
            $result->success,
            json_encode([$result->errorCode, $result->errorMessage, $result->issues], JSON_UNESCAPED_UNICODE),
        );
        return $result;
    }

    /** @return array<string, mixed> */
    private function head(int $id): array
    {
        return (array) $this->db->getDibiConnection()->fetch('SELECT * FROM [' . ContractDocument::TABLE . '] WHERE [id] = %i', $id);
    }

    /** @return list<int> místa smlouvy v pořadí */
    private function placesOf(int $id): array
    {
        return array_map('intval', array_values($this->db->getDibiConnection()->fetchPairs(
            'SELECT [id], [place] FROM [' . ContractDocument::PLACES_TABLE . '] WHERE [contract] = %i ORDER BY [order_pos], [id]',
            $id,
        )));
    }

    /** @return list<array<string, mixed>> řádky předpisu v pořadí */
    private function rowsOf(int $id): array
    {
        return $this->db->fetchAll(
            'SELECT * FROM [' . ContractDocument::ROWS_TABLE . '] WHERE [contract] = %i ORDER BY [order_pos], [id]',
            $id,
        );
    }

    private function contractCount(): int
    {
        return (int) $this->db->fetchSingle('SELECT COUNT(*) FROM [' . ContractDocument::TABLE . '] WHERE [kind] = %i', $this->kindId);
    }

    private function counter(): ?int
    {
        $value = $this->db->fetchSingle('SELECT [last_assigned] FROM [' . ContractDocument::COUNTERS_TABLE . '] WHERE [kind] = %i', $this->kindId);
        return $value === null ? null : (int) $value;
    }

    public function testConfirmedContractWithPlacesRowsAndNumberOfTheKind(): void
    {
        $result = $this->assertOk($this->applier->apply($this->payload('100', [], ['dueDays' => 30])));

        $this->assertSame(201, $result->statusCode);
        $this->assertSame(ContractImportApplier::STATUS_CREATED, $result->status);
        $this->assertSame(self::CODE . '-2027-0001', $result->number, 'číslo podle druhu v cíli a roku zahájení');
        $this->assertSame(1, $this->counter());

        $head = $this->head((int) $result->contractId);
        $this->assertSame(40, (int) $head['docState']);
        $this->assertSame(3, (int) $head['docStateMain']);
        $this->assertSame('office', $head['type']);
        $this->assertSame(self::CODE . '-2027-0001', $head['number']);
        $this->assertSame([self::SOURCE_KIND, '100'], [$head['source_kind'], $head['source_ref']]);
        $this->assertSame('month', $head['inv_periodicity']);

        // Přepisy jen tam, kde se pokyn liší od druhu.
        $this->assertNull($head['inv_doc_type']);
        $this->assertNull($head['inv_number_series']);
        $this->assertSame(30, (int) $head['inv_due_days']);

        // Místa v pořadí pokynu, řádky pokynu — šablona druhu se nezkopírovala.
        $this->assertSame([$this->placeIds[1], $this->placeIds[0]], $this->placesOf((int) $result->contractId));
        $rows = $this->rowsOf((int) $result->contractId);
        $this->assertSame([self::PREFIX . ' Nájemné', self::PREFIX . ' Služby'], array_column($rows, 'description'));
        $this->assertSame([1, 2], array_map('intval', array_column($rows, 'order_pos')));
        $this->assertSame($this->unitId, (int) $rows[0]['unit']);
        $this->assertNull($rows[1]['unit']);
        $this->assertSame(4500.0, (float) $rows[0]['unit_price']);
        $this->assertSame('2027-06-01', substr((string) $rows[1]['valid_from'], 0, 10));

        // Opakovaný pokyn se stejným původem smlouvu nemění — ani když by
        // mezitím kontrolou neprošel.
        $again = $this->applier->apply($this->payload('100', ['customer' => 999999999, 'title' => self::PREFIX . ' jiná']));
        $this->assertTrue($again->success);
        $this->assertSame(200, $again->statusCode);
        $this->assertSame(ContractImportApplier::STATUS_SKIPPED, $again->status);
        $this->assertSame($result->contractId, $again->contractId);
        $this->assertSame($result->number, $again->number);
        $this->assertSame('contract_exists', $again->warnings[0]['code']);
        $this->assertSame(1, $this->contractCount());
        $this->assertSame(self::PREFIX . ' smlouva 100', $this->head((int) $result->contractId)['title']);
        $this->assertSame(1, $this->counter());

        // Jiný původ dostane další číslo řady.
        $next = $this->assertOk($this->applier->apply($this->payload('101', [], [], [$this->placeIds[1]])));
        $this->assertSame(self::CODE . '-2027-0002', $next->number);
    }

    public function testEmptyPlacesGetTheDefaultPlaceOfTheKind(): void
    {
        $result = $this->assertOk($this->applier->apply($this->payload('200', [], [], [])));

        $this->assertSame([$this->placeIds[0]], $this->placesOf((int) $result->contractId));
        $this->assertSame(['places_from_kind'], array_column($result->notes, 'code'));
        $this->assertSame('places', $result->notes[0]['path']);
    }

    public function testFinishedCancelledAndDraftContracts(): void
    {
        $finished = $this->assertOk($this->applier->apply(
            $this->payload('300', ['state' => 'finished', 'dateEnd' => '2027-12-31'], [], [$this->placeIds[0]]),
        ));
        $head = $this->head((int) $finished->contractId);
        $this->assertSame(70, (int) $head['docState']);
        $this->assertSame('2027-12-31', substr((string) $head['date_end'], 0, 10), 'ukončení z pokynu, ne dnešek');
        $this->assertSame(self::CODE . '-2027-0001', $head['number']);
        $this->assertCount(2, $this->rowsOf((int) $finished->contractId));

        $cancelled = $this->assertOk($this->applier->apply(
            $this->payload('301', ['state' => 'cancelled', 'dateEnd' => '2027-04-30'], [], [$this->placeIds[1]], [
                ['item' => null, 'description' => self::PREFIX . ' Nájemné', 'quantity' => 1, 'unit' => 'mnth', 'unitPrice' => 4500],
            ]),
        ));
        $head = $this->head((int) $cancelled->contractId);
        $this->assertSame(30, (int) $head['docState']);
        $this->assertSame('2027-04-30', substr((string) $head['date_end'], 0, 10));
        $this->assertSame(self::CODE . '-2027-0002', $head['number']);

        // Koncept bez řádků a bez fakturace: číslo nemá a šablona druhu se
        // nezkopírovala ani jemu.
        $draft = $this->assertOk($this->applier->apply(
            $this->payload('302', ['state' => 'draft', 'customer' => null, 'dateStart' => null], null, [], []),
        ));
        $head = $this->head((int) $draft->contractId);
        $this->assertSame(10, (int) $head['docState']);
        $this->assertNull($draft->number);
        $this->assertNull($head['number']);
        $this->assertNull($head['inv_periodicity']);
        $this->assertSame([], $this->rowsOf((int) $draft->contractId));
        $this->assertSame(2, $this->counter(), 'koncept čítač nečerpá');
    }

    public function testValidateLeavesTheTablesAndTheCounterUntouched(): void
    {
        $result = $this->assertOk($this->applier->validate($this->payload('400')));

        $this->assertSame(ContractImportApplier::STATUS_CREATED, $result->status);
        $this->assertNull($result->contractId, 'smlouva po vrácení neexistuje');
        $this->assertSame(self::CODE . '-2027-0001', $result->number, 'číslo, které by smlouva dostala');
        $this->assertSame(0, $this->contractCount());
        $this->assertNull($this->counter(), 'kontrola čítač nečerpá');
        $this->assertSame(
            0,
            (int) $this->db->fetchSingle('SELECT COUNT(*) FROM [' . ContractDocument::ROWS_TABLE . '] WHERE [description] LIKE %like~', self::PREFIX . ' '),
        );

        // Ostrý běh po kontrole dostane totéž číslo.
        $this->assertSame(self::CODE . '-2027-0001', $this->assertOk($this->applier->apply($this->payload('400')))->number);
    }

    public function testPlaceOfAWrongTypeIsAFindingWithThePathOfThePlace(): void
    {
        $result = $this->applier->apply($this->payload('500', [], [], [$this->placeIds[0], $this->placeIds[2]]));

        $this->assertFalse($result->success);
        $this->assertSame(['validation_failed', 422], [$result->errorCode, $result->statusCode]);
        $this->assertSame(
            ['places.1:place_type'],
            array_map(static fn (array $i): string => $i['path'] . ':' . $i['code'], $result->issues),
        );
        $this->assertSame(0, $this->contractCount(), 'odmítnutý pokyn nic nezaloží');
        $this->assertNull($this->counter());
    }

    public function testErrorOfARowRollsBackTheDraft(): void
    {
        // Řádek platí před zahájením smlouvy — odmítne ho dokument řádku.
        $rows = [['item' => null, 'description' => self::PREFIX . ' Starý nájem', 'quantity' => 1, 'unit' => null, 'unitPrice' => 100, 'validFrom' => '2026-12-01']];
        $result = $this->applier->apply($this->payload('600', [], [], null, $rows));

        $this->assertFalse($result->success);
        $this->assertSame(
            ['rows.0.validFrom:outside_contract'],
            array_map(static fn (array $i): string => $i['path'] . ':' . $i['code'], $result->issues),
        );
        $this->assertSame(0, $this->contractCount(), 'hlavička v konceptu se vrátila s řádkem');
    }

    /** Formát záznamů převodu (#185 D126): existující smlouvy podle původu, kontrola a uložení. */
    public function testRecordFormatFindsExistingContractsChecksAndApplies(): void
    {
        $this->assertSame([], $this->format->existing(self::SOURCE_KIND));

        // Místo, které se nepřevádí, z pokynu vypadne s poznámkou.
        $payload = $this->payload('700');
        $payload['places'] = [$this->placeIds[1], null];
        [$payload, $notes] = $this->format->finish($payload);
        $this->assertSame([$this->placeIds[1]], $payload['places']);
        $this->assertSame(['places.notConverted'], array_column($notes, 'code'));

        // Kontrola nic neuloží a čítač nečerpá.
        $checked = $this->format->check($payload);
        $this->assertTrue($checked->passed());
        $this->assertNull($checked->savedId);
        $this->assertSame([], $checked->findings);
        $this->assertSame(0, $this->contractCount());
        $this->assertNull($this->counter());

        $applied = $this->format->apply($payload);
        $this->assertNotNull($applied->savedId);
        $this->assertSame([], $applied->findings);
        $draft = $this->format->apply($this->payload('701', ['state' => 'draft'], null, [], []));
        $this->assertSame(['places_from_kind'], array_column($draft->notes, 'code'), 'poznámky aplikátoru jsou poznámky záznamu');

        // Existující: klíč ve zdroji → id, popisek a datum zahájení; jiný
        // druh původu a smlouva v koši se nepočítají.
        $this->assertSame(
            [
                '700' => ['id' => $applied->savedId, 'label' => self::CODE . '-2027-0001 — ' . self::PREFIX . ' smlouva 700', 'date' => '2027-03-01'],
                '701' => ['id' => $draft->savedId, 'label' => self::PREFIX . ' smlouva 701', 'date' => '2027-03-01'],
            ],
            $this->format->existing(self::SOURCE_KIND),
        );
        $this->assertSame([], $this->format->existing('import.other'));
        $this->db->getDibiConnection()->query(
            'UPDATE [' . ContractDocument::TABLE . '] SET [docState] = 90, [docStateMain] = 4 WHERE [id] = %i',
            $draft->savedId,
        );
        $this->assertSame(['700'], array_map('strval', array_keys($this->format->existing(self::SOURCE_KIND))));

        // Odmítnutý pokyn: nálezy aplikátoru s cestami, nic uloženého.
        $refused = $this->format->apply($this->payload('702', [], [], [$this->placeIds[2]]));
        $this->assertNull($refused->savedId);
        $this->assertFalse($refused->passed());
        $this->assertSame(['places.0:place_type'], array_map(static fn (array $f): string => $f['path'] . ':' . $f['code'], $refused->findings));
        $this->assertSame(['places.0:place_type'], array_map(
            static fn (array $f): string => $f['path'] . ':' . $f['code'],
            $this->format->check($this->payload('702', [], [], [$this->placeIds[2]]))->findings,
        ));

        $this->format->release();
        $this->assertSame($applied->savedId, $this->format->apply($payload)->savedId, 'po uvolnění staví aplikátor znovu; existující smlouva se vrací');
    }
}
