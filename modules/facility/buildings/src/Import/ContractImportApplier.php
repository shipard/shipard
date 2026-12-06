<?php

declare(strict_types=1);

namespace Shipard\Module\Facility\Buildings\Import;

use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Database\NestedTransaction;
use Shipard\Core\Database\TableDefinition;
use Shipard\Core\Document\DocumentEventDispatcher;
use Shipard\Core\Document\DocumentRegistry;
use Shipard\Core\Document\DocumentResult;
use Shipard\Core\Document\TableGateway;
use Shipard\Core\Document\ValidationError;
use Shipard\Module\Core\Exchange\Common\TransactionlessTableGateway;
use Shipard\Module\Core\Exchange\Document\DocumentApplier;
use Shipard\Module\Core\Exchange\Schema\SchemaLoader;
use Shipard\Module\Core\Exchange\Schema\SchemaValidator;
use Shipard\Module\Economy\PeriodicInvoicing\InvoicingSettings;
use Shipard\Module\Facility\Buildings\ContractDocument;
use Shipard\Module\Facility\Buildings\ContractRowDocument;

/**
 * Zápis pokynu `shpd.buildings.contract.v1` (#185 D130) — jedna smlouva
 * včetně míst, řádků předpisu a cílového stavu, vzor importu zakázek.
 *
 * Průběh:
 *
 *  1. Schéma (schéma leží v adresáři `schemas/` doplňku).
 *  2. Smlouva se stejným původem (`source.kind` + `source.ref`) mimo
 *     Smazanou → `skipped` s varováním `contract_exists`, nic se nemění.
 *     Hledá se před kontrolou — opakovaný pokyn se neposuzuje.
 *  3. Kontrola před zápisem ({@see ContractImportVerifier}).
 *  4. V jedné transakci cestou dokumentů (`TransactionlessTableGateway`):
 *     hlavička v **Konceptu** s místy a původem → řádky předpisu v pořadí
 *     pokynu → **cílový stav** uložením hlavičky (Ukončená a Zrušená přes
 *     V pořádku, jako ve formuláři). Číslo přidělí potvrzení podle druhu
 *     v cíli; čítač běží v téže transakci, vrácení ho nevyčerpá.
 *
 * Od formuláře se zápis liší jen dvěma věcmi: šablona řádků druhu se
 * nekopíruje (`ContractDocument::IMPORT_KEY`; řádky nese pokyn) a hodnoty
 * fakturace se ukládají jako přepis jen tam, kde se liší od druhu v cíli
 * ({@see overrides()}). Prázdná místa dostanou výchozí místo druhu
 * (poznámka `places_from_kind`). Chyby dokumentů se překládají na cesty
 * pokynu, jeho varování (překryv míst) jdou do poznámek a uložení nezastaví.
 *
 * `validate()` je tentýž průběh s vrácením transakce — pravidla potvrzení
 * závisejí na uložené hlavičce a řádcích. Transakce je `NestedTransaction`:
 * vlastní, nebo `SAVEPOINT` uvnitř transakce volajícího.
 */
class ContractImportApplier
{
    public const FORMAT_ID = 'shpd.buildings.contract';
    public const FORMAT_VERSION = '1';

    public const STATUS_CREATED = 'created';
    public const STATUS_SKIPPED = 'skipped';

    public const WARNING_EXISTS = 'contract_exists';
    public const NOTE_PLACES_FROM_KIND = 'places_from_kind';
    public const NOTE_KIND_VALUE_APPLIES = 'kind_value_applies';

    /** Stav pokynu → stav smlouvy. */
    public const STATES = [
        'draft'     => ContractDocument::STATE_DRAFT,
        'confirmed' => ContractDocument::STATE_CONFIRMED,
        'finished'  => ContractDocument::STATE_FINISHED,
        'cancelled' => ContractDocument::STATE_CANCELLED,
    ];

    /** Klíč pokynu → sloupec hlavičky. */
    private const HEAD_COLUMNS = [
        'kind'             => 'kind',
        'title'            => 'title',
        'customer'         => 'customer',
        'dateStart'        => 'date_start',
        'dateEnd'          => 'date_end',
        'internalNote'     => 'internal_note',
        'costCenter'       => 'cost_center',
        'currency'         => 'currency',
        'paymentReference' => 'payment_reference',
    ];

    /** Klíč `invoicing` → sloupec, který má jen smlouva (jde, jak je). */
    private const RECORD_INVOICING_COLUMNS = [
        'periodicity' => 'inv_periodicity',
        'invoiceFrom' => 'inv_from',
        'docText'     => 'inv_doc_text',
    ];

    /** Klíč `invoicing` → sloupec s výchozí hodnotou na druhu (přepis jen odlišné hodnoty). */
    private const KIND_INVOICING_COLUMNS = [
        'docType'       => 'inv_doc_type',
        'numberSeries'  => 'inv_number_series',
        'dueDays'       => 'inv_due_days',
        'timing'        => 'inv_timing',
        'vatMode'       => 'inv_vat_mode',
        'paymentMethod' => 'inv_payment_method',
        'bankAccount'   => 'inv_bank_account',
    ];

    /** Klíč řádku pokynu → sloupec řádku předpisu. */
    private const ROW_COLUMNS = [
        'item'        => 'item',
        'description' => 'description',
        'quantity'    => 'quantity',
        'unit'        => 'unit',
        'unitPrice'   => 'unit_price',
        'vatCode'     => 'vat_code',
        'operation'   => 'operation',
        'validFrom'   => 'valid_from',
        'validTo'     => 'valid_to',
    ];

    /** Sloupce hlavičky bez vlastního pole pokynu → cesta, které se chyba týká. */
    private const HEAD_EXTRA_PATHS = [
        'type'            => 'contract.kind',
        'number'          => 'contract.kind',
        'sequence_number' => 'contract.kind',
        'number_year'     => 'contract.kind',
        'docState'        => 'contract.state',
        'source_kind'     => 'source.kind',
        'source_ref'      => 'source.ref',
    ];

    /**
     * @param array<string, TableDefinition> $tables aktivní tabulky zdroje dat
     */
    public function __construct(
        protected readonly ?\Dibi\Connection $db,
        protected readonly ?ConfigRuntime $config,
        protected readonly ?DataSourceConfig $dsConfig,
        protected readonly ?DocumentRegistry $documents,
        protected readonly array $tables,
        private readonly SchemaValidator $schemaValidator,
        private readonly ContractImportVerifier $verifier,
        protected readonly ?DocumentEventDispatcher $dispatcher = null,
    ) {
    }

    /**
     * @param array<string, TableDefinition> $tables aktivní tabulky zdroje dat
     */
    public static function create(
        ?\Dibi\Connection $db,
        ?ConfigRuntime $config,
        ?DataSourceConfig $dsConfig,
        ?DocumentRegistry $documents,
        array $tables,
        ?DocumentEventDispatcher $dispatcher = null,
    ): self {
        return new self(
            $db,
            $config,
            $dsConfig,
            $documents,
            $tables,
            new SchemaValidator(new SchemaLoader(self::schemasDir())),
            new ContractImportVerifier($db, $config),
            $dispatcher,
        );
    }

    /** Adresář schémat doplňku (`shpd.buildings.contract.v1.json`). */
    public static function schemasDir(): string
    {
        return dirname(__DIR__, 2) . '/schemas';
    }

    /**
     * Kontrola bez trvalého zápisu — průběh `apply()` s vrácením transakce.
     *
     * @param array<string, mixed> $payload
     */
    public function validate(array $payload): ContractImportResult
    {
        return $this->run($payload, true);
    }

    /**
     * Status 201 = smlouva založena, 200 = přeskočena.
     *
     * @param array<string, mixed> $payload
     */
    public function apply(array $payload): ContractImportResult
    {
        return $this->run($payload, false);
    }

    /** @param array<string, mixed> $payload */
    private function run(array $payload, bool $dryRun): ContractImportResult
    {
        $schemaIssues = $this->schemaValidator->validate($payload, self::FORMAT_ID, self::FORMAT_VERSION);
        if ($schemaIssues !== []) {
            return ContractImportResult::error('schema_invalid', 'Struktura smlouvy neodpovídá schématu.', $schemaIssues, 400);
        }
        if ($this->documents === null
            || !isset($this->tables[ContractDocument::TABLE], $this->tables[ContractRowDocument::TABLE])
        ) {
            return ContractImportResult::error('contracts_unavailable', 'Smlouvy nejsou na tomto zdroji dat dostupné — zapni doplněk a spusť ds-upgrade.', [], 500);
        }

        $sourceKind = (string) $payload['source']['kind'];
        $sourceRef = (string) $payload['source']['ref'];
        $existing = $this->verifier->existing($sourceKind, $sourceRef);
        if ($existing !== null) {
            return ContractImportResult::ok(self::STATUS_SKIPPED, $existing['id'], $existing['number'], [[
                'code'    => self::WARNING_EXISTS,
                'path'    => 'source.ref',
                'message' => "Smlouva s původem {$sourceKind} / {$sourceRef} už v tomto zdroji dat je — import ji nemění.",
            ]]);
        }

        $check = $this->verifier->verify($payload);
        if (!$check->isValid()) {
            return ContractImportResult::error('validation_failed', 'Validace smlouvy selhala.', $check->errors(), 422);
        }

        $result = $this->transaction(fn (): ContractImportResult => $this->import($payload, $check), $dryRun);
        return $dryRun ? $result->withoutRecord() : $result;
    }

    // ── Průběh importu ──────────────────────────────────────────────────────

    /** @param array<string, mixed> $payload */
    private function import(array $payload, ContractImportCheck $check): ContractImportResult
    {
        $contract = $payload['contract'];
        $places = is_array($payload['places'] ?? null) ? array_values($payload['places']) : [];
        $rows = is_array($payload['rows'] ?? null) ? array_values($payload['rows']) : [];
        $targetState = self::STATES[(string) $contract['state']];
        $notes = [];
        $headPath = static fn (string $column): string => self::headPath($column, count($places));

        // 1. Hlavička v Konceptu s místy a původem — řádky se smí zapsat jen
        //    do nepotvrzené smlouvy. Šablonu řádků druhu vypíná marker importu.
        [$head, $overrideNotes] = $this->headRow($contract, $check);
        $notes = [...$notes, ...$overrideNotes];
        $head['source_kind'] = (string) $payload['source']['kind'];
        $head['source_ref'] = (string) $payload['source']['ref'];
        $head['docState'] = ContractDocument::STATE_DRAFT;

        $first = $head;
        $first[ContractDocument::IMPORT_KEY] = true;
        $first[ContractDocument::PLACES_KEY] = array_map(
            static fn (int $pos, mixed $place): array => ['place' => (int) $place, 'order_pos' => $pos],
            array_keys($places),
            $places,
        );
        $saved = $this->saveHead($first);
        if (!$saved->isSuccess()) {
            return $this->failure('Validace smlouvy selhala.', $saved, $headPath);
        }
        $id = (int) ($saved->getData()['id'] ?? 0);
        $number = $saved->getData()['number'] ?? null;
        $notes = self::withWarnings($notes, $saved, $headPath);
        if ($places === [] && (int) ($check->kind['default_place'] ?? 0) > 0) {
            $notes[] = [
                'code'    => self::NOTE_PLACES_FROM_KIND,
                'path'    => 'places',
                'message' => 'Pokyn místa nenese — smlouva dostala výchozí místo druhu.',
            ];
        }

        // 2. Řádky předpisu v pořadí pokynu.
        foreach ($rows as $index => $row) {
            $saved = $this->saveRow($this->rowRow($row, $id, $index, $check));
            if (!$saved->isSuccess()) {
                return $this->failure(
                    'Validace řádku předpisu selhala.',
                    $saved,
                    static fn (string $c): string => "rows.{$index}." . (array_flip(self::ROW_COLUMNS)[$c] ?? $c),
                    "rows.{$index}",
                );
            }
        }

        // 3. Cílový stav přes V pořádku — číslo vzniká jako ve formuláři.
        //    Bez klíče míst: přechod stavu na vazby nesahá.
        $head['id'] = $id;
        foreach (self::statePath($targetState) as $state) {
            $head['docState'] = $state;
            $saved = $this->saveHead($head);
            if (!$saved->isSuccess()) {
                return $this->failure('Validace smlouvy selhala.', $saved, $headPath);
            }
            $number = $saved->getData()['number'] ?? $number;
            $notes = self::withWarnings($notes, $saved, $headPath);
        }

        return ContractImportResult::ok(
            self::STATUS_CREATED,
            $id,
            self::hasValue($number) ? (string) $number : null,
            $check->warnings(),
            $notes,
            201,
        );
    }

    /**
     * Stavy, kterými hlavička projde z Konceptu do cílového stavu: koncové
     * stavy přes V pořádku (sada stavů vede do Ukončená / Zrušená jen
     * z V pořádku a V opravě).
     *
     * @return list<int>
     */
    public static function statePath(int $targetState): array
    {
        return match ($targetState) {
            ContractDocument::STATE_DRAFT     => [],
            ContractDocument::STATE_CONFIRMED => [ContractDocument::STATE_CONFIRMED],
            default                           => [ContractDocument::STATE_CONFIRMED, $targetState],
        };
    }

    /**
     * Přepisy výchozích hodnot druhu: hodnota pokynu (plná efektivní
     * hodnota) se uloží jen tam, kde se liší od hodnoty **druhu v cíli** —
     * shodná je `null` (smlouva dědí a změna druhu se do ní propíše).
     * Prázdnou hodnotu pokynu proti vyplněné hodnotě druhu uložit nejde
     * (`null` = dědí): platí hodnota druhu a říká to poznámka.
     *
     * @param array<string, mixed> $invoicing blok `contract.invoicing` pokynu
     * @param array<string, mixed>|null $kind řádek druhu se sloupci `inv_*`
     * @return array{0: array<string, mixed>, 1: list<array{code: string, path: string, message: string}>}
     *         sloupce `inv_*` hlavičky a poznámky
     */
    public static function overrides(array $invoicing, ?array $kind): array
    {
        $columns = [];
        $notes = [];
        foreach (self::KIND_INVOICING_COLUMNS as $key => $column) {
            $value = $invoicing[$key] ?? null;
            if ($value !== null) {
                $value = match ($key) {
                    'vatMode'       => DocumentApplier::vatModeFromCanonical((string) $value),
                    'paymentMethod' => DocumentApplier::paymentMethodFromCanonical((string) $value),
                    default         => $value,
                };
            }
            $kindValue = $kind[$column] ?? null;
            $kindHasValue = $kindValue !== null && $kindValue !== '';

            if ($value === null) {
                $columns[$column] = null;
                if ($kindHasValue) {
                    $notes[] = [
                        'code'    => self::NOTE_KIND_VALUE_APPLIES,
                        'path'    => "contract.invoicing.{$key}",
                        'message' => 'Pokyn hodnotu nenese, druh smlouvy ano — platí hodnota druhu.',
                    ];
                }
                continue;
            }
            $columns[$column] = $kindHasValue && (string) $kindValue === (string) $value ? null : $value;
        }
        return [$columns, $notes];
    }

    /**
     * Řádek hlavičky z pokynu: sloupce podle mapy, měna malými písmeny,
     * fakturace — sloupce jen smlouvy, jak jsou, a přepisy druhu jen odlišné.
     * `invoicing: null` = smlouva se nefakturuje, všechny sloupce prázdné.
     *
     * @param array<string, mixed> $contract
     * @return array{0: array<string, mixed>, 1: list<array{code: string, path: string, message: string}>}
     */
    private function headRow(array $contract, ContractImportCheck $check): array
    {
        $row = [];
        foreach (self::HEAD_COLUMNS as $key => $column) {
            $row[$column] = $contract[$key] ?? null;
        }
        if (is_string($row['currency'])) {
            $row['currency'] = strtolower($row['currency']);
        }

        $invoicing = is_array($contract['invoicing'] ?? null) ? $contract['invoicing'] : null;
        foreach (self::RECORD_INVOICING_COLUMNS as $key => $column) {
            $row[$column] = $invoicing[$key] ?? null;
        }
        if ($invoicing === null) {
            foreach (InvoicingSettings::COLUMNS as $column) {
                $row[$column] = null;
            }
            return [$row, []];
        }
        [$columns, $notes] = self::overrides($invoicing, $check->kind);
        return [$row + $columns, $notes];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function rowRow(array $row, int $contractId, int $index, ContractImportCheck $check): array
    {
        $out = ['contract' => $contractId, 'order_pos' => $index + 1];
        foreach (self::ROW_COLUMNS as $key => $column) {
            if ($key === 'unit') {
                continue;
            }
            if (array_key_exists($key, $row)) {
                $out[$column] = $row[$key];
            }
        }
        $out['unit'] = $check->unitIds[$index] ?? null;
        return $out;
    }

    /**
     * Cesta v pokynu pro sloupec hlavičky, na kterém dokument ohlásil chybu
     * nebo varování. Místo, které pokyn nenese (výchozí místo druhu), jde
     * na `places`.
     */
    public static function headPath(string $column, int $placeCount = PHP_INT_MAX): string
    {
        if ($column === ValidationError::FIELD_FORM) {
            return 'contract';
        }
        if ($column === ContractDocument::PLACES_KEY) {
            return 'places';
        }
        if (preg_match('/^places\.(\d+)(?:\.\w+)?$/', $column, $match) === 1) {
            return (int) $match[1] < $placeCount ? 'places.' . (int) $match[1] : 'places';
        }
        $head = array_flip(self::HEAD_COLUMNS);
        if (isset($head[$column])) {
            return 'contract.' . $head[$column];
        }
        $invoicing = array_flip(self::RECORD_INVOICING_COLUMNS + self::KIND_INVOICING_COLUMNS);
        if (isset($invoicing[$column])) {
            return 'contract.invoicing.' . $invoicing[$column];
        }
        return self::HEAD_EXTRA_PATHS[$column] ?? ('contract.' . $column);
    }

    /**
     * Neúspěšné uložení → chyba `validation_failed` s nálezy na cestách pokynu.
     *
     * @param callable(string): string $path sloupec → cesta v pokynu
     */
    private function failure(string $message, DocumentResult $saved, callable $path, string $formPath = 'contract'): ContractImportResult
    {
        $issues = [];
        foreach ($saved->getValidation()?->getErrors() ?? [] as $error) {
            $issues[] = [
                'severity' => 'error',
                'path'     => $error->column === ValidationError::FIELD_FORM ? $formPath : $path($error->column),
                'code'     => $error->code !== '' ? $error->code : 'invalid',
                'message'  => $error->message,
            ];
        }
        if ($issues === []) {
            $issues[] = [
                'severity' => 'error',
                'path'     => $formPath,
                'code'     => $saved->getDomainErrorCode() ?: 'error',
                'message'  => (string) ($saved->getErrorMessage() ?? 'Uložení selhalo.'),
            ];
        }
        return ContractImportResult::error('validation_failed', $message, $issues, 422);
    }

    /**
     * Přidá k poznámkám varování dokumentu z uložení (překryv míst) — každé
     * jednou, i když ho ohlásí uložení konceptu i přechod stavu.
     *
     * @param list<array{code: string, path: string, message: string}> $notes
     * @param callable(string): string $path
     * @return list<array{code: string, path: string, message: string}>
     */
    private static function withWarnings(array $notes, DocumentResult $saved, callable $path): array
    {
        foreach ($saved->getValidation()?->getWarnings() ?? [] as $warning) {
            $note = [
                'code'    => $warning->code !== '' ? $warning->code : 'warning',
                'path'    => $path($warning->column),
                'message' => $warning->message,
            ];
            if (!in_array($note, $notes, true)) {
                $notes[] = $note;
            }
        }
        return $notes;
    }

    private static function hasValue(mixed $value): bool
    {
        return $value !== null && $value !== '' && $value !== false;
    }

    // ── DB přístup (přepsatelný v testech) ──────────────────────────────────

    protected function gateway(string $table): TableGateway
    {
        if ($this->documents === null || $this->db === null || $this->config === null || $this->dsConfig === null
            || !isset($this->tables[$table])
        ) {
            throw new \RuntimeException("Tabulka {$table} není dostupná — spusťte ds-upgrade.");
        }
        return TransactionlessTableGateway::forTable(
            $table,
            $this->db,
            $this->documents,
            $this->config,
            $this->dsConfig,
            $this->tables,
            $this->dispatcher,
        );
    }

    /**
     * Uložení přes gateway; `DomainException` z hooků (číslo, které už má
     * jiná smlouva) se vrací jako doménová chyba, ne pád.
     *
     * @param array<string, mixed> $data
     */
    private function save(string $table, array $data): DocumentResult
    {
        try {
            return $this->gateway($table)->saveDocument($data);
        } catch (\DomainException $e) {
            return DocumentResult::domainError($e->getMessage(), $e->getCode() !== 0 ? (string) $e->getCode() : null);
        }
    }

    /** @param array<string, mixed> $head */
    protected function saveHead(array $head): DocumentResult
    {
        return $this->save(ContractDocument::TABLE, $head);
    }

    /** @param array<string, mixed> $row */
    protected function saveRow(array $row): DocumentResult
    {
        return $this->save(ContractRowDocument::TABLE, $row);
    }

    /**
     * Průběh v transakci, která smí běžet i uvnitř transakce volajícího.
     * Kontrola bez zápisu a neúspěšný výsledek ji vrátí celou — včetně
     * čítače čísel.
     *
     * @param callable(): ContractImportResult $work
     */
    protected function transaction(callable $work, bool $dryRun): ContractImportResult
    {
        if ($this->db === null) {
            throw new \RuntimeException('Bez připojení k databázi smlouvu uložit nejde.');
        }
        try {
            return NestedTransaction::run($this->db, static function () use ($work, $dryRun): ContractImportResult {
                $result = $work();
                if ($dryRun || !$result->success) {
                    throw new ContractImportRollback($result);
                }
                return $result;
            });
        } catch (ContractImportRollback $rollback) {
            return $rollback->result;
        }
    }
}
