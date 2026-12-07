<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Facility\Buildings\Import;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Database\TableDefinition;
use Shipard\Core\Document\DocumentRegistry;
use Shipard\Core\Document\DocumentResult;
use Shipard\Core\Document\ValidationError;
use Shipard\Core\Document\ValidationResult;
use Shipard\Module\Core\Exchange\Schema\SchemaLoader;
use Shipard\Module\Core\Exchange\Schema\SchemaValidator;
use Shipard\Module\Facility\Buildings\ContractDocument;
use Shipard\Module\Facility\Buildings\Import\ContractImportApplier;
use Shipard\Module\Facility\Buildings\Import\ContractImportResult;

/**
 * Aplikátor nad pamětí: zápisy dokumentů se zaznamenávají, DB nahrazují
 * pole. `saveHead` napodobuje `ContractDocument` jen v tom, co aplikátor
 * čte zpět: id nové hlavičky a číslo přidělené při přechodu do V pořádku.
 */
class RecordingContractImportApplier extends ContractImportApplier
{
    public TestableContractImportVerifier $spyVerifier;
    /** @var list<array<string, mixed>> */
    public array $savedHeads = [];
    /** @var list<array<string, mixed>> */
    public array $savedRows = [];
    /** @var list<string> */
    public array $log = [];
    /** @var \Closure(array<string, mixed>, int): ?ValidationResult|null odmítnutí n-tého uložení hlavičky */
    public ?\Closure $headFailure = null;
    /** @var \Closure(array<string, mixed>, int): ?ValidationResult|null odmítnutí n-tého uložení řádku */
    public ?\Closure $rowFailure = null;
    /** @var \Closure(array<string, mixed>, int): ?ValidationResult|null varování n-tého uložení hlavičky */
    public ?\Closure $headWarnings = null;
    public ?string $headDomainError = null;
    public string $assignedNumber = 'KA-2025-0001';

    private int $nextId = 500;

    /** @param array<string, TableDefinition>|null $tables */
    public function __construct(?array $tables = null)
    {
        $def = static fn (int $tableId, string $name): TableDefinition => TableDefinition::fromArray([
            'tableId' => $tableId,
            'name'    => $name,
            'columns' => [['id' => 'id', 'name' => 'ID', 'type' => 'int', 'primaryKey' => true, 'autoIncrement' => true]],
        ]);
        // Konstruktor ConfigRuntime je privátní — anonymní potomek nad pamětí.
        $config = new class extends ConfigRuntime {
            public function __construct()
            {
            }

            public function cfgItem(string $id): mixed
            {
                return $id === 'world.base.currencies' ? ['czk' => ['name' => 'Kč'], 'eur' => ['name' => '€']] : null;
            }
        };
        $this->spyVerifier = new TestableContractImportVerifier(null, $config);
        $this->spyVerifier->kinds = [
            3 => [
                'id' => 3, 'type' => 'office', 'default_place' => 12, 'docState' => 40,
                'inv_doc_type' => 'invno', 'inv_number_series' => 5, 'inv_due_days' => 14, 'inv_timing' => 'start',
                'inv_vat_mode' => 1, 'inv_payment_method' => 1, 'inv_bank_account' => null,
            ],
            4 => ['id' => 4, 'type' => 'office', 'default_place' => null, 'docState' => 40],
        ];
        $this->spyVerifier->docSeries = [
            5 => ['id' => 5, 'doc_type' => 'invno', 'docState' => 40],
            6 => ['id' => 6, 'doc_type' => 'invno', 'docState' => 40],
        ];
        $this->spyVerifier->references = [
            'base_persons_persons'            => [41],
            'economy_codebooks_cost_centers'  => [2],
            'economy_codebooks_bank_accounts' => [1],
            'base_places_places'              => [12, 15],
            'economy_items'                   => [15],
        ];
        $this->spyVerifier->units = ['mnth' => 7];
        $this->spyVerifier->vatCodes = ['cz-120'];

        parent::__construct(
            null,
            $config,
            null,
            new DocumentRegistry(),
            $tables ?? [
                ContractDocument::TABLE      => $def(474, 'Contracts'),
                ContractDocument::ROWS_TABLE => $def(476, 'Contract rows'),
            ],
            new SchemaValidator(new SchemaLoader(ContractImportApplier::schemasDir())),
            $this->spyVerifier,
        );
    }

    protected function saveHead(array $head): DocumentResult
    {
        $this->savedHeads[] = $head;
        $n = count($this->savedHeads);
        if ($this->headDomainError !== null) {
            return DocumentResult::domainError($this->headDomainError);
        }
        $failure = $this->headFailure !== null ? ($this->headFailure)($head, $n) : null;
        if ($failure !== null) {
            return DocumentResult::validationFailed($failure);
        }
        $data = $head;
        unset($data[ContractDocument::IMPORT_KEY]);
        if (empty($data['id'])) {
            $data['id'] = $this->nextId++;
        } elseif ((int) $data['docState'] === ContractDocument::STATE_CONFIRMED && empty($data['number'])) {
            $data['number'] = $this->assignedNumber;
        }
        return DocumentResult::ok($data, $this->headWarnings !== null ? ($this->headWarnings)($head, $n) : null);
    }

    protected function saveRow(array $row): DocumentResult
    {
        $this->savedRows[] = $row;
        $failure = $this->rowFailure !== null ? ($this->rowFailure)($row, count($this->savedRows)) : null;
        if ($failure !== null) {
            return DocumentResult::validationFailed($failure);
        }
        return DocumentResult::ok($row + ['id' => $this->nextId++]);
    }

    protected function transaction(callable $work, bool $dryRun): ContractImportResult
    {
        $this->log[] = 'begin';
        $result = $work();
        $this->log[] = $dryRun || !$result->success ? 'rollback' : 'commit';
        return $result;
    }
}

/**
 * Zápis pokynu `shpd.buildings.contract.v1` (#185 D130): hlavička
 * v Konceptu s místy a původem → řádky → cílový stav přes V pořádku, bez
 * šablony řádků druhu, přepisy jen odlišné od druhu, existující původ =
 * `skipped`, kontrola bez zápisu = vrácená transakce, chyby dokumentů na
 * cestách pokynu.
 */
class ContractImportApplierTest extends TestCase
{
    /**
     * @param array<string, mixed> $contract
     * @param array<string, mixed>|null $invoicing přepisy bloku fakturace; `null` v `$contract['invoicing']` blok vypne
     * @return array<string, mixed>
     */
    private function payload(array $contract = [], ?array $invoicing = [], array $places = [12, 15], ?array $rows = null): array
    {
        return [
            'format'   => 'shpd.buildings.contract.v1',
            'source'   => ['kind' => 'import.oldShipard', 'ref' => '1234'],
            'contract' => $contract + [
                'kind' => 3, 'title' => 'Pronájem kanceláře', 'state' => 'confirmed', 'customer' => 41,
                'dateStart' => '2025-01-01', 'dateEnd' => null, 'internalNote' => null, 'costCenter' => 2,
                'currency' => 'CZK', 'paymentReference' => null,
                'invoicing' => ($invoicing ?? []) + [
                    'periodicity' => 'month', 'invoiceFrom' => '2027-01-01', 'docText' => 'Pronájem kanceláře',
                    'docType' => 'invno', 'numberSeries' => 5, 'dueDays' => 14, 'timing' => 'start',
                    'vatMode' => 'fromBase', 'paymentMethod' => 'bankTransfer', 'bankAccount' => null,
                ],
            ],
            'places' => $places,
            'rows'   => $rows ?? [
                ['item' => 15, 'description' => 'Nájemné', 'quantity' => 1, 'unit' => 'mnth', 'unitPrice' => 4500, 'vatCode' => 'cz-120'],
                ['item' => null, 'description' => 'Služby', 'quantity' => 1, 'unit' => null, 'unitPrice' => 800, 'validFrom' => '2025-06-01'],
            ],
        ];
    }

    public function testConfirmedContractGoesDraftRowsThenConfirmation(): void
    {
        $applier = new RecordingContractImportApplier();
        $result = $applier->apply($this->payload());

        $this->assertTrue($result->success, (string) $result->errorMessage);
        $this->assertSame(201, $result->statusCode);
        $this->assertSame(ContractImportApplier::STATUS_CREATED, $result->status);
        $this->assertSame(500, $result->contractId);
        $this->assertSame('KA-2025-0001', $result->number);
        $this->assertSame(['begin', 'commit'], $applier->log);

        // Hlavička v Konceptu: místa v pořadí pokynu, původ, marker importu.
        $draft = $applier->savedHeads[0];
        $this->assertSame(ContractDocument::STATE_DRAFT, $draft['docState']);
        $this->assertTrue($draft[ContractDocument::IMPORT_KEY]);
        $this->assertSame([['place' => 12, 'order_pos' => 0], ['place' => 15, 'order_pos' => 1]], $draft['places']);
        $this->assertSame('import.oldShipard', $draft['source_kind']);
        $this->assertSame('1234', $draft['source_ref']);
        $this->assertSame('czk', $draft['currency'], 'měna malými písmeny');
        $this->assertSame(['month', '2027-01-01', 'Pronájem kanceláře'], [$draft['inv_periodicity'], $draft['inv_from'], $draft['inv_doc_text']]);
        $this->assertArrayNotHasKey('number', $draft, 'číslo formát nenese');

        // Řádky v pořadí pokynu s id jednotky.
        $this->assertSame([1, 2], array_column($applier->savedRows, 'order_pos'));
        $this->assertSame([500, 500], array_column($applier->savedRows, 'contract'));
        $this->assertSame(7, $applier->savedRows[0]['unit']);
        $this->assertNull($applier->savedRows[1]['unit']);
        $this->assertSame('2025-06-01', $applier->savedRows[1]['valid_from']);
        $this->assertSame(4500, $applier->savedRows[0]['unit_price']);

        // Potvrzení: táž hlavička s id, bez míst a bez markeru.
        $this->assertCount(2, $applier->savedHeads);
        $confirm = $applier->savedHeads[1];
        $this->assertSame(500, $confirm['id']);
        $this->assertSame(ContractDocument::STATE_CONFIRMED, $confirm['docState']);
        $this->assertArrayNotHasKey('places', $confirm, 'přechod stavu na vazby míst nesahá');
        $this->assertArrayNotHasKey(ContractDocument::IMPORT_KEY, $confirm);
    }

    public function testFinishedAndCancelledGoThroughConfirmedAndDraftStays(): void
    {
        $applier = new RecordingContractImportApplier();
        $applier->apply($this->payload(['state' => 'finished', 'dateEnd' => '2025-12-31']));
        $this->assertSame([10, 40, 70], array_column($applier->savedHeads, 'docState'));
        $this->assertSame('2025-12-31', $applier->savedHeads[2]['date_end'], 'ukončení z pokynu');

        $applier = new RecordingContractImportApplier();
        $result = $applier->apply($this->payload(['state' => 'cancelled', 'dateEnd' => '2025-03-31']));
        $this->assertSame([10, 40, 30], array_column($applier->savedHeads, 'docState'));
        $this->assertSame('KA-2025-0001', $result->number);

        $applier = new RecordingContractImportApplier();
        $result = $applier->apply($this->payload(['state' => 'draft']));
        $this->assertSame([10], array_column($applier->savedHeads, 'docState'));
        $this->assertNull($result->number);

        $this->assertSame([], ContractImportApplier::statePath(ContractDocument::STATE_DRAFT));
        $this->assertSame([40], ContractImportApplier::statePath(ContractDocument::STATE_CONFIRMED));
        $this->assertSame([40, 70], ContractImportApplier::statePath(ContractDocument::STATE_FINISHED));
        $this->assertSame([40, 30], ContractImportApplier::statePath(ContractDocument::STATE_CANCELLED));
    }

    public function testOverridesAreStoredOnlyWhereTheyDifferFromTheKind(): void
    {
        $applier = new RecordingContractImportApplier();
        $result = $applier->apply($this->payload([], [
            'numberSeries' => 6, 'dueDays' => 30, 'vatMode' => 'fromTotal', 'bankAccount' => 1,
        ]));
        $head = $applier->savedHeads[0];

        $this->assertTrue($result->success, (string) $result->errorMessage);
        $this->assertNull($head['inv_doc_type'], 'shodné s druhem = dědí');
        $this->assertNull($head['inv_timing']);
        $this->assertNull($head['inv_payment_method'], 'bankTransfer = 1 jako druh');
        $this->assertSame(6, $head['inv_number_series']);
        $this->assertSame(30, $head['inv_due_days']);
        $this->assertSame(2, $head['inv_vat_mode']);
        $this->assertSame(1, $head['inv_bank_account'], 'druh účet nemá — hodnota pokynu je přepis');
        $this->assertSame([], $result->notes);
    }

    public function testEmptyValueAgainstAKindValueKeepsTheKindValueWithANote(): void
    {
        [$columns, $notes] = ContractImportApplier::overrides(
            ['docType' => null, 'dueDays' => 14, 'bankAccount' => null],
            ['inv_doc_type' => 'invno', 'inv_due_days' => '14', 'inv_bank_account' => null],
        );

        $this->assertNull($columns['inv_doc_type']);
        $this->assertNull($columns['inv_due_days'], 'hodnota z databáze jako text se rovná číslu pokynu');
        $this->assertNull($columns['inv_bank_account']);
        $this->assertSame(
            [['code' => 'kind_value_applies', 'path' => 'contract.invoicing.docType']],
            array_map(static fn (array $n): array => ['code' => $n['code'], 'path' => $n['path']], $notes),
        );

        // Druh bez hodnot: každá hodnota pokynu je přepis.
        [$columns] = ContractImportApplier::overrides(['dueDays' => 14, 'paymentMethod' => 'cash'], null);
        $this->assertSame(14, $columns['inv_due_days']);
        $this->assertSame(0, $columns['inv_payment_method']);
    }

    public function testContractWithoutInvoicingHasNoInvoicingColumns(): void
    {
        $applier = new RecordingContractImportApplier();
        $payload = $this->payload(['invoicing' => null], null, [12], []);
        $result = $applier->apply($payload);
        $head = $applier->savedHeads[0];

        $this->assertTrue($result->success, (string) $result->errorMessage);
        foreach (['inv_periodicity', 'inv_from', 'inv_doc_text', 'inv_doc_type', 'inv_number_series', 'inv_due_days',
            'inv_timing', 'inv_vat_mode', 'inv_payment_method', 'inv_bank_account'] as $column) {
            $this->assertNull($head[$column], $column);
        }
        $this->assertSame([], $result->notes, 'nefakturovaná smlouva hodnoty druhu neřeší');
    }

    public function testEmptyPlacesTakeTheDefaultPlaceOfTheKindWithANote(): void
    {
        $applier = new RecordingContractImportApplier();
        $result = $applier->apply($this->payload([], [], []));

        $this->assertSame([], $applier->savedHeads[0]['places'], 'prázdný seznam — místo doplní dokument z druhu');
        $this->assertSame(
            [['code' => 'places_from_kind', 'path' => 'places']],
            array_map(static fn (array $n): array => ['code' => $n['code'], 'path' => $n['path']], $result->notes),
        );

        // Druh bez výchozího místa poznámku nedává.
        $applier = new RecordingContractImportApplier();
        $result = $applier->apply($this->payload(['kind' => 4, 'invoicing' => null], null, [], []));
        $this->assertTrue($result->success, (string) $result->errorMessage);
        $this->assertSame([], $result->notes);
    }

    public function testExistingLineageIsSkippedBeforeAnyCheckOrWrite(): void
    {
        $applier = new RecordingContractImportApplier();
        $applier->spyVerifier->contracts = [
            ['id' => 80, 'number' => 'KA-2025-0002', 'source_kind' => 'import.oldShipard', 'source_ref' => '1234'],
        ];
        // Pokyn by kontrolou neprošel (neznámý nájemce) — existující smlouva se neposuzuje.
        $result = $applier->apply($this->payload(['customer' => 999]));

        $this->assertTrue($result->success);
        $this->assertSame(200, $result->statusCode);
        $this->assertSame(ContractImportApplier::STATUS_SKIPPED, $result->status);
        $this->assertSame(80, $result->contractId);
        $this->assertSame('KA-2025-0002', $result->number);
        $this->assertSame('contract_exists', $result->warnings[0]['code']);
        $this->assertSame('source.ref', $result->warnings[0]['path']);
        $this->assertSame([], $applier->savedHeads);
        $this->assertSame([], $applier->log);
    }

    public function testValidateRunsTheSameFlowAndRollsBack(): void
    {
        $applier = new RecordingContractImportApplier();
        $result = $applier->validate($this->payload());

        $this->assertTrue($result->success);
        $this->assertSame(['begin', 'rollback'], $applier->log);
        $this->assertCount(2, $applier->savedHeads, 'kontrola projde i potvrzením');
        $this->assertNull($result->contractId, 'smlouva po vrácení neexistuje');
        $this->assertSame('KA-2025-0001', $result->number);
        $this->assertSame(ContractImportApplier::STATUS_CREATED, $result->status);
    }

    /**
     * Jednotka řádku číslem je id aktivní jednotky (#185 D139) — tak ji
     * převod posílá z mapy jednotek; text se hledá dál podle kódu.
     */
    public function testRowUnitByIdPassesTheSchemaAndReachesTheRow(): void
    {
        $row = static fn (mixed $unit): array => [
            'item' => 15, 'description' => 'Nájemné', 'quantity' => 1, 'unit' => $unit, 'unitPrice' => 4500, 'vatCode' => 'cz-120',
        ];

        $applier = new RecordingContractImportApplier();
        $applier->spyVerifier->units[9] = 9;
        $result = $applier->apply($this->payload([], [], [12, 15], [$row(9), $row('mnth')]));
        $this->assertTrue($result->success, (string) $result->errorMessage);
        $this->assertSame([9, 7], array_column($applier->savedRows, 'unit'));

        // Id, které zdroj dat nemá (nebo jednotka není aktivní), je nález řádku.
        $applier = new RecordingContractImportApplier();
        $result = $applier->apply($this->payload([], [], [12, 15], [$row(404)]));
        $this->assertSame(['validation_failed', 422], [$result->errorCode, $result->statusCode]);
        $this->assertSame(
            [['rows.0.unit', 'unit_not_found', 'Jednotka #404 v tomto zdroji dat neexistuje nebo není aktivní.']],
            array_map(static fn (array $i): array => [$i['path'], $i['code'], $i['message']], $result->issues),
        );

        // Nula ani záporné číslo id není.
        $result = $applier->apply($this->payload([], [], [12, 15], [$row(0)]));
        $this->assertSame(['schema_invalid', 'rows.0.unit'], [$result->errorCode, $result->issues[0]['path']]);
        $this->assertSame([], $applier->savedHeads);
    }

    public function testSchemaAndVerifierErrorsStopBeforeTheTransaction(): void
    {
        $applier = new RecordingContractImportApplier();

        $payload = $this->payload();
        unset($payload['source']);
        $result = $applier->apply($payload);
        $this->assertSame(['schema_invalid', 400], [$result->errorCode, $result->statusCode]);

        $payload = $this->payload();
        $payload['places'] = [12, null];
        $this->assertSame('schema_invalid', $applier->apply($payload)->errorCode, 'místo null vypouští formát záznamů před aplikátorem');

        $payload = $this->payload();
        $payload['contract']['number'] = 'KA-1';
        $this->assertSame('schema_invalid', $applier->apply($payload)->errorCode, 'číslo formát nenese');

        $result = $applier->apply($this->payload(['customer' => 999]));
        $this->assertSame(['validation_failed', 422], [$result->errorCode, $result->statusCode]);
        $this->assertSame('contract.customer', $result->issues[0]['path']);

        $this->assertSame([], $applier->log);
        $this->assertSame([], $applier->savedHeads);
    }

    public function testMissingTablesAreReported(): void
    {
        $result = new RecordingContractImportApplier([])->apply($this->payload());
        $this->assertSame(['contracts_unavailable', 500], [$result->errorCode, $result->statusCode]);
    }

    public function testDocumentErrorsAreTranslatedToInstructionPaths(): void
    {
        $applier = new RecordingContractImportApplier();
        $applier->headFailure = static function (array $head, int $n): ?ValidationResult {
            if ($n !== 1) {
                return null;
            }
            $validation = new ValidationResult();
            $validation->addError('places.1.place', 'Místo nejde dát do smlouvy typu Kancelář.', 'place_type');
            $validation->addError('inv_periodicity', 'Neznámá periodicita.', 'invalid');
            $validation->addError('date_end', 'Datum ukončení nesmí být dříve než zahájení.', 'invalid_range');
            $validation->addError(ValidationError::FIELD_FORM, 'Obecná chyba.', '');
            return $validation;
        };
        $result = $applier->apply($this->payload());

        $this->assertFalse($result->success);
        $this->assertSame('validation_failed', $result->errorCode);
        $this->assertSame(
            ['places.1:place_type', 'contract.invoicing.periodicity:invalid', 'contract.dateEnd:invalid_range', 'contract:invalid'],
            array_map(static fn (array $i): string => $i['path'] . ':' . $i['code'], $result->issues),
        );
        $this->assertSame(['begin', 'rollback'], $applier->log);
        $this->assertSame([], $applier->savedRows);
    }

    public function testConfirmationErrorsAndRowErrorsRollBack(): void
    {
        // Potvrzení odmítne dokument (řádek mimo platnost smlouvy je chyba formuláře).
        $applier = new RecordingContractImportApplier();
        $applier->headFailure = static function (array $head, int $n): ?ValidationResult {
            if ($n !== 2) {
                return null;
            }
            $validation = new ValidationResult();
            $validation->addError(ValidationError::FIELD_FORM, 'Řádek „Služby“: platí mimo smlouvu.', 'row_outside_contract');
            return $validation;
        };
        $result = $applier->apply($this->payload());
        $this->assertSame(['contract:row_outside_contract'], array_map(static fn (array $i): string => $i['path'] . ':' . $i['code'], $result->issues));
        $this->assertSame(['begin', 'rollback'], $applier->log);

        // Řádek odmítne dokument řádku.
        $applier = new RecordingContractImportApplier();
        $applier->rowFailure = static function (array $row, int $n): ?ValidationResult {
            if ($n !== 2) {
                return null;
            }
            $validation = new ValidationResult();
            $validation->addError('valid_from', 'Platnost řádku začíná před smlouvou.', 'outside_contract');
            $validation->addError('unit_price', 'Cena není číslo.', 'invalid');
            $validation->addError(ValidationError::FIELD_FORM, 'Řádek je zamčený.', 'locked');
            return $validation;
        };
        $result = $applier->apply($this->payload());
        $this->assertSame(
            ['rows.1.validFrom:outside_contract', 'rows.1.unitPrice:invalid', 'rows.1:locked'],
            array_map(static fn (array $i): string => $i['path'] . ':' . $i['code'], $result->issues),
        );
        $this->assertCount(1, $applier->savedHeads, 'k potvrzení už nedošlo');
        $this->assertSame(['begin', 'rollback'], $applier->log);
    }

    public function testDomainErrorOfTheDocumentIsAFinding(): void
    {
        $applier = new RecordingContractImportApplier();
        $applier->headDomainError = 'Číslo KA-2025-0001 už má jiná smlouva.';
        $result = $applier->apply($this->payload());

        $this->assertSame('validation_failed', $result->errorCode);
        $this->assertSame(['path' => 'contract', 'code' => 'error'], ['path' => $result->issues[0]['path'], 'code' => $result->issues[0]['code']]);
        $this->assertStringContainsString('KA-2025-0001', $result->issues[0]['message']);
    }

    public function testWarningsOfTheDocumentBecomeNotesOnce(): void
    {
        $applier = new RecordingContractImportApplier();
        // Překryv hlásí uložení konceptu i potvrzení — poznámka je jedna.
        $applier->headWarnings = static function (array $head, int $n): ValidationResult {
            $validation = new ValidationResult();
            $validation->addWarning('places.0.place', 'Kancelář 201 je i ve smlouvě KA-2024-0007 (od 01.01.2024)', 'overlap');
            return $validation;
        };
        $result = $applier->apply($this->payload());

        $this->assertTrue($result->success);
        $this->assertSame(['begin', 'commit'], $applier->log, 'varování uložení nezastaví');
        $this->assertCount(1, $result->notes);
        $this->assertSame(['code' => 'overlap', 'path' => 'places.0'], ['code' => $result->notes[0]['code'], 'path' => $result->notes[0]['path']]);
    }

    public function testHeadPathOfColumnsWithoutAFieldOfTheirOwn(): void
    {
        $this->assertSame('places', ContractImportApplier::headPath('places'));
        $this->assertSame('places.2', ContractImportApplier::headPath('places.2.place', 3));
        $this->assertSame('places', ContractImportApplier::headPath('places.0.place', 0), 'výchozí místo druhu pokyn nenese');
        $this->assertSame('contract.kind', ContractImportApplier::headPath('number'));
        $this->assertSame('contract.state', ContractImportApplier::headPath('docState'));
        $this->assertSame('contract.invoicing.numberSeries', ContractImportApplier::headPath('inv_number_series'));
        $this->assertSame('contract.costCenter', ContractImportApplier::headPath('cost_center'));
        $this->assertSame('source.ref', ContractImportApplier::headPath('source_ref'));
        $this->assertSame('contract.something', ContractImportApplier::headPath('something'));
    }

    public function testResultSerializesStatusIdNumberWarningsAndNotes(): void
    {
        $result = new RecordingContractImportApplier()->apply($this->payload([], [], []));

        $this->assertSame(['status', 'contractId', 'number', 'warnings', 'notes'], array_keys($result->toArray()));
        $this->assertSame('created', $result->toArray()['status']);
        $this->assertSame('places_from_kind', $result->toArray()['notes'][0]['code']);
    }
}
