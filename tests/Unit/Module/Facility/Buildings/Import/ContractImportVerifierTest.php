<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Facility\Buildings\Import;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Config\ConfigRuntime;
use Shipard\Module\Facility\Buildings\Import\ContractImportCheck;
use Shipard\Module\Facility\Buildings\Import\ContractImportVerifier;

/**
 * Kontrola pokynu `shpd.buildings.contract.v1` před zápisem (#185 D130):
 * reference podle id, kódy, pravidla cílového stavu, řada dokladů proti
 * typu efektivního dokladu a cesty nálezů do pokynu.
 */
class ContractImportVerifierTest extends TestCase
{
    private const OPERATIONS = [
        'sale.service'   => ['name' => 'Prodej služby', 'docTypes' => ['invno' => ['order' => 1], 'invpo' => ['order' => 1]]],
        'purchase.goods' => ['name' => 'Nákup zboží', 'docTypes' => ['invni' => ['order' => 1]]],
        'asset.depr'     => ['name' => 'Odpis', 'system' => true, 'docTypes' => ['invno' => ['order' => 9]]],
    ];

    private function verifier(bool $withConfig = true): TestableContractImportVerifier
    {
        $config = null;
        if ($withConfig) {
            $config = $this->createMock(ConfigRuntime::class);
            $config->method('cfgItem')->willReturnMap([
                [ContractImportVerifier::CURRENCIES_CFG_ITEM, ['czk' => ['name' => 'Kč'], 'eur' => ['name' => '€']]],
            ]);
        }
        $v = new TestableContractImportVerifier($this->createMock(\Dibi\Connection::class), $config);
        $v->kinds = [
            3 => ['id' => 3, 'type' => 'office', 'default_place' => 12, 'docState' => 40, 'inv_doc_type' => 'invno', 'inv_number_series' => 5],
            4 => ['id' => 4, 'type' => 'office', 'default_place' => null, 'docState' => 10],
            7 => ['id' => 7, 'type' => 'office', 'default_place' => null, 'docState' => 70],
            9 => ['id' => 9, 'type' => 'office', 'default_place' => null, 'docState' => 90],
        ];
        $v->docSeries = [
            5 => ['id' => 5, 'doc_type' => 'invno', 'docState' => 40],
            6 => ['id' => 6, 'doc_type' => 'invpo', 'docState' => 40],
            8 => ['id' => 8, 'doc_type' => 'invno', 'docState' => 90],
        ];
        $v->references = [
            'base_persons_persons'            => [41],
            'economy_codebooks_cost_centers'  => [2],
            'economy_codebooks_bank_accounts' => [1],
            'base_places_places'              => [12, 15],
            'economy_items'                   => [15],
        ];
        $v->units = ['mnth' => 7];
        $v->vatCodes = ['cz-120', 'cz-202'];
        $v->operations = self::OPERATIONS;
        return $v;
    }

    /**
     * @param array<string, mixed> $contract
     * @param list<array<string, mixed>>|null $rows
     * @param array<string, mixed> $invoicing
     * @return array<string, mixed>
     */
    private function payload(array $contract = [], ?array $rows = null, array $invoicing = [], array $places = [12, 15]): array
    {
        return [
            'format'   => 'shpd.buildings.contract.v1',
            'source'   => ['kind' => 'import.oldShipard', 'ref' => '1234'],
            'contract' => $contract + [
                'kind' => 3, 'title' => 'Pronájem kanceláře', 'state' => 'confirmed', 'customer' => 41,
                'dateStart' => '2025-01-01', 'dateEnd' => null, 'costCenter' => 2, 'currency' => 'czk',
                'invoicing' => $invoicing + [
                    'periodicity' => 'month', 'invoiceFrom' => '2027-01-01', 'docText' => 'Pronájem',
                    'docType' => 'invno', 'numberSeries' => 5, 'dueDays' => 14, 'timing' => 'start',
                    'vatMode' => 'fromTotal', 'paymentMethod' => 'bankTransfer', 'bankAccount' => 1,
                ],
            ],
            'places' => $places,
            'rows'   => $rows ?? [[
                'item' => 15, 'description' => 'Nájemné', 'quantity' => 1, 'unit' => 'mnth', 'unitPrice' => 4500,
                'vatCode' => 'cz-120', 'operation' => 'sale.service', 'validFrom' => null, 'validTo' => null,
            ]],
        ];
    }

    /** @return list<string> */
    private function codes(ContractImportCheck $check): array
    {
        return array_map(static fn (array $i): string => $i['path'] . ':' . $i['code'], $check->errors());
    }

    public function testValidInstructionPassesAndCarriesTheKindAndUnits(): void
    {
        $v = $this->verifier();
        $check = $v->verify($this->payload());

        $this->assertSame([], $check->issues);
        $this->assertTrue($check->isValid());
        $this->assertSame(12, $check->kind['default_place']);
        $this->assertSame([0 => 7], $check->unitIds);
        $this->assertSame(['invno'], $v->vatCodeQueries, 'kódy DPH jednou, pro efektivní typ dokladu');
    }

    public function testKindMustExistAndBeLive(): void
    {
        $v = $this->verifier();

        $this->assertSame(['contract.kind:not_found'], $this->codes($v->verify($this->payload(['kind' => 99]))));
        $this->assertSame(['contract.kind:invalid_state'], $this->codes($v->verify($this->payload(['kind' => 9]))), 'koš');
        $this->assertSame(['contract.kind:invalid_state'], $this->codes($v->verify($this->payload(['kind' => 7]))), 'archiv');
        $this->assertSame([], $this->codes($v->verify($this->payload(['kind' => 4]))), 'koncept druhu je živý');
    }

    public function testTargetStateRules(): void
    {
        $v = $this->verifier();

        $check = $v->verify($this->payload(['customer' => null, 'dateStart' => null]));
        $this->assertSame(['contract.customer:required', 'contract.dateStart:required'], $this->codes($check));

        $check = $v->verify($this->payload(['state' => 'draft', 'customer' => null, 'dateStart' => null], []));
        $this->assertSame([], $this->codes($check), 'koncept nájemce, zahájení ani řádky nepotřebuje');

        foreach (['finished', 'cancelled'] as $state) {
            $this->assertSame(['contract.dateEnd:required'], $this->codes($v->verify($this->payload(['state' => $state]))));
            $check = $v->verify($this->payload(['state' => $state, 'dateEnd' => '2024-12-31']));
            $this->assertSame(['contract.dateEnd:invalid_range'], $this->codes($check));
            $this->assertSame([], $this->codes($v->verify($this->payload(['state' => $state, 'dateEnd' => '2025-01-01']))), 'ukončení v den zahájení');
        }
    }

    public function testPeriodicContractOutsideDraftNeedsARow(): void
    {
        $v = $this->verifier();

        $this->assertSame(['rows:rows_required'], $this->codes($v->verify($this->payload([], []))));
        $this->assertSame([], $this->codes($v->verify($this->payload(['invoicing' => null], []))), 'bez periodicity se nefakturuje');
    }

    public function testHeadReferencesAndCurrency(): void
    {
        $v = $this->verifier();
        $check = $v->verify($this->payload(['customer' => 42, 'costCenter' => 3, 'currency' => 'USD'], null, ['bankAccount' => 2]));

        $this->assertSame([
            'contract.customer:customer_not_found',
            'contract.costCenter:cost_center_not_found',
            'contract.currency:currency_unknown',
            'contract.invoicing.bankAccount:bank_account_not_found',
        ], $this->codes($check));

        $this->assertSame([], $this->codes($v->verify($this->payload(['currency' => 'EUR']))), 'měna bez ohledu na velikost písmen');
    }

    public function testDocSeriesMustExistLiveAndMatchTheEffectiveDocType(): void
    {
        $v = $this->verifier();

        $this->assertSame(['contract.invoicing.numberSeries:not_found'], $this->codes($v->verify($this->payload([], null, ['numberSeries' => 77]))));
        $this->assertSame(['contract.invoicing.numberSeries:invalid_state'], $this->codes($v->verify($this->payload([], null, ['numberSeries' => 8]))));
        $this->assertSame(['contract.invoicing.numberSeries:series_type_mismatch'], $this->codes($v->verify($this->payload([], null, ['numberSeries' => 6]))));

        // Typ dokladu pokyn nenese → efektivní je typ druhu (invno).
        $this->assertSame(
            ['contract.invoicing.numberSeries:series_type_mismatch'],
            $this->codes($v->verify($this->payload([], null, ['docType' => null, 'numberSeries' => 6]))),
        );
        $this->assertSame([], $this->codes($v->verify($this->payload([], null, ['docType' => 'invpo', 'numberSeries' => 6]))));
    }

    public function testPlacesMustExistWithThePathOfThePlace(): void
    {
        $check = $this->verifier()->verify($this->payload([], null, [], [12, 99, 15]));
        $this->assertSame(['places.1:place_not_found'], $this->codes($check));
    }

    public function testRowItemUnitVatCodeAndOperation(): void
    {
        $v = $this->verifier();
        $row = static fn (array $over): array => $over + [
            'item' => 15, 'description' => 'a', 'quantity' => 1, 'unit' => 'mnth', 'unitPrice' => 1,
            'vatCode' => 'cz-120', 'operation' => 'sale.service',
        ];
        $check = $v->verify($this->payload([], [
            $row([]),
            $row(['item' => 16]),
            $row(['unit' => 'xx']),
            $row(['vatCode' => 'cz-110']),
            $row(['operation' => 'purchase.goods']),
            $row(['operation' => 'asset.depr']),
            $row(['item' => null, 'unit' => null, 'vatCode' => null, 'operation' => null]),
        ]));

        $this->assertSame([
            'rows.1.item:item_not_found',
            'rows.2.unit:unit_not_found',
            'rows.3.vatCode:vat_code_unknown',
            'rows.4.operation:operation_invalid',
            'rows.5.operation:operation_invalid',
        ], $this->codes($check));
        $this->assertSame([0 => 7, 1 => 7, 3 => 7, 4 => 7, 5 => 7], $check->unitIds);
    }

    public function testVatCodeCheckIsSkippedWithoutContext(): void
    {
        $v = $this->verifier();
        $v->vatCodes = [];
        $rows = [['item' => 15, 'description' => 'a', 'quantity' => 1, 'unit' => 'mnth', 'unitPrice' => 1, 'vatCode' => 'xx-1']];

        $this->assertSame([], $v->verify($this->payload([], $rows))->issues);
    }

    public function testWithoutConfigurationTheCodeChecksDegrade(): void
    {
        $v = $this->verifier(false);
        $v->operations = [];

        $check = $v->verify($this->payload(['currency' => 'XXX'], [[
            'item' => 15, 'description' => 'a', 'quantity' => 1, 'unit' => 'mnth', 'unitPrice' => 1, 'operation' => 'whatever',
        ]]));
        $this->assertSame([], $check->issues);
    }

    public function testExistingContractIsMatchedByTheExactLineage(): void
    {
        $v = $this->verifier();
        $v->contracts = [
            ['id' => 80, 'number' => 'KA-2025-0002', 'source_kind' => 'import.oldShipard', 'source_ref' => 'ab12'],
            ['id' => 70, 'number' => null, 'source_kind' => 'import.oldShipard', 'source_ref' => 'AB12'],
        ];

        $this->assertSame(['id' => 80, 'number' => 'KA-2025-0002'], $v->existing('import.oldShipard', 'ab12'));
        $this->assertSame(['id' => 70, 'number' => null], $v->existing('import.oldShipard', 'AB12'), 'shoda je přesná včetně velikosti písmen');
        $this->assertNull($v->existing('import.oldShipard', 'Ab12'));
        $this->assertNull($v->existing('api', 'ab12'));
    }
}
