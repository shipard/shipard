<?php

declare(strict_types=1);

namespace Shipard\Module\Facility\Buildings\Import;

use Shipard\Core\Config\ConfigRuntime;
use Shipard\Module\Base\Places\PlaceDocument;
use Shipard\Module\Economy\PeriodicInvoicing\InvoicingSettings;
use Shipard\Module\Economy\PeriodicInvoicing\InvoicingSettingsResolver;
use Shipard\Module\Economy\PeriodicInvoicing\Rows\PrescriptionRowImportChecks;
use Shipard\Module\Facility\Buildings\ContractDocument;
use Shipard\Module\Facility\Buildings\ContractKindDocument;

/**
 * Kontrola pokynu `shpd.buildings.contract.v1` před zápisem (#185 D130).
 * Tvar už ohlídalo JSON Schema; tady se ověřuje, co schéma neumí a co by
 * `ContractDocument` ohlásil až uprostřed zápisu nebo vůbec:
 *
 *  - existence referencí podle id cíle: druh (živý — Koncept, V pořádku,
 *    V opravě), nájemce, středisko, bankovní účet, místa, položky a řada
 *    dokladů typu efektivního dokladu (`InvoicingSettingsResolver`:
 *    pokyn → druh);
 *  - kódy: měna (`world.base.currencies`), jednotka, kód DPH a pohyb řádku
 *    — pravidlem enginu periodické fakturace
 *    ({@see PrescriptionRowImportChecks}), stejným jako u zakázek;
 *  - pravidla cílového stavu: mimo `draft` nájemce a zahájení, `finished`
 *    a `cancelled` ukončení, ukončení ne před zahájením, s periodicitou
 *    mimo `draft` aspoň jeden řádek.
 *
 * Co ověřit nejde bez zápisu (typ místa podle typu druhu, překryv, řádky
 * v platnosti smlouvy), hlídá `ContractDocument` a aplikátor jeho chyby
 * překládá na cesty pokynu. Kontrola nic nezapisuje.
 *
 * DB přístup je v protected metodách (přepsatelné v testech). Bez databáze
 * nebo zkompilované konfigurace se příslušná pravidla přeskočí — degradace,
 * ne pád.
 */
class ContractImportVerifier
{
    public const CODE_NOT_FOUND = 'not_found';
    public const CODE_INVALID_STATE = 'invalid_state';
    public const CODE_REQUIRED = 'required';
    public const CODE_INVALID_RANGE = 'invalid_range';
    public const CODE_ROWS_REQUIRED = 'rows_required';
    public const CODE_CURRENCY_UNKNOWN = 'currency_unknown';
    public const CODE_UNIT_NOT_FOUND = 'unit_not_found';
    public const CODE_VAT_CODE_UNKNOWN = 'vat_code_unknown';
    public const CODE_OPERATION_INVALID = 'operation_invalid';
    public const CODE_SERIES_TYPE_MISMATCH = 'series_type_mismatch';
    public const CODE_CUSTOMER_NOT_FOUND = 'customer_not_found';
    public const CODE_COST_CENTER_NOT_FOUND = 'cost_center_not_found';
    public const CODE_BANK_ACCOUNT_NOT_FOUND = 'bank_account_not_found';
    public const CODE_PLACE_NOT_FOUND = 'place_not_found';
    public const CODE_ITEM_NOT_FOUND = 'item_not_found';

    public const CURRENCIES_CFG_ITEM = 'world.base.currencies';

    private const STATE_DELETED = 90;

    public function __construct(
        protected readonly ?\Dibi\Connection $db,
        protected readonly ?ConfigRuntime $config,
    ) {
    }

    /**
     * Živá smlouva s tímto původem — nejnovější, koš se nepočítá. Shoda
     * identifikátoru je přesná včetně velikosti písmen (collation sloupce
     * dává jen kandidáty).
     *
     * @return array{id: int, number: ?string}|null
     */
    public function existing(string $sourceKind, string $sourceRef): ?array
    {
        foreach ($this->findBySource($sourceKind, $sourceRef) as $row) {
            if ((string) ($row['source_kind'] ?? '') === $sourceKind && (string) ($row['source_ref'] ?? '') === $sourceRef) {
                $number = trim((string) ($row['number'] ?? ''));
                return ['id' => (int) $row['id'], 'number' => $number !== '' ? $number : null];
            }
        }
        return null;
    }

    /**
     * @param array<string, mixed> $payload pokyn, který prošel schématem
     */
    public function verify(array $payload): ContractImportCheck
    {
        $contract = $payload['contract'];
        $invoicing = is_array($contract['invoicing'] ?? null) ? $contract['invoicing'] : null;
        $places = is_array($payload['places'] ?? null) ? array_values($payload['places']) : [];
        $rows = is_array($payload['rows'] ?? null) ? array_values($payload['rows']) : [];
        $state = (string) $contract['state'];
        $draft = $state === 'draft';
        $issues = [];

        // ── Druh ────────────────────────────────────────────────────────────
        $kindId = (int) $contract['kind'];
        $kind = $this->loadKind($kindId);
        if ($kind === null) {
            if ($this->db !== null) {
                $issues[] = $this->issue('contract.kind', self::CODE_NOT_FOUND, "Druh smlouvy #{$kindId} v tomto zdroji dat neexistuje.");
            }
        } elseif (!in_array((int) ($kind['docState'] ?? 0), ContractKindDocument::LIVE_STATES, true)) {
            $issues[] = $this->issue('contract.kind', self::CODE_INVALID_STATE, "Druh smlouvy #{$kindId} je v koši nebo v archivu — smlouvu na něj založit nejde.");
            $kind = null;
        }

        // ── Pravidla cílového stavu ─────────────────────────────────────────
        $start = self::date($contract['dateStart'] ?? null);
        $end = self::date($contract['dateEnd'] ?? null);
        if (!$draft && empty($contract['customer'])) {
            $issues[] = $this->issue('contract.customer', self::CODE_REQUIRED, 'Smlouva mimo koncept musí mít nájemce.');
        }
        if (!$draft && $start === null) {
            $issues[] = $this->issue('contract.dateStart', self::CODE_REQUIRED, 'Smlouva mimo koncept musí mít datum zahájení.');
        }
        if (in_array($state, ['finished', 'cancelled'], true) && $end === null) {
            $issues[] = $this->issue('contract.dateEnd', self::CODE_REQUIRED, 'Ukončená a zrušená smlouva musí mít datum ukončení.');
        }
        if ($start !== null && $end !== null && $end < $start) {
            $issues[] = $this->issue('contract.dateEnd', self::CODE_INVALID_RANGE, 'Datum ukončení nesmí být dříve než zahájení.');
        }
        if (!$draft && $invoicing !== null && $rows === []) {
            $issues[] = $this->issue('rows', self::CODE_ROWS_REQUIRED, 'Smlouva s periodicitou mimo koncept potřebuje aspoň jeden řádek předpisu.');
        }

        // ── Reference hlavičky a kódy ───────────────────────────────────────
        $customer = $contract['customer'] ?? null;
        if ($customer !== null && !$this->referenceExists('base_persons_persons', (int) $customer)) {
            $issues[] = $this->issue('contract.customer', self::CODE_CUSTOMER_NOT_FOUND, "Osoba #{$customer} v tomto zdroji dat neexistuje.");
        }
        $costCenter = $contract['costCenter'] ?? null;
        if ($costCenter !== null && !$this->referenceExists('economy_codebooks_cost_centers', (int) $costCenter)) {
            $issues[] = $this->issue('contract.costCenter', self::CODE_COST_CENTER_NOT_FOUND, "Středisko #{$costCenter} v tomto zdroji dat neexistuje.");
        }
        $currency = $contract['currency'] ?? null;
        $currencies = $this->config?->cfgItem(self::CURRENCIES_CFG_ITEM);
        if (is_string($currency) && $currency !== '' && is_array($currencies) && $currencies !== []
            && !isset($currencies[strtolower($currency)])
        ) {
            $issues[] = $this->issue('contract.currency', self::CODE_CURRENCY_UNKNOWN, "Měna „{$currency}“ není v číselníku měn.");
        }

        // ── Fakturace: řada dokladů typu efektivního dokladu, bankovní účet ─
        $settings = InvoicingSettingsResolver::resolve([
            'inv_doc_type'      => $invoicing['docType'] ?? null,
            'inv_number_series' => $invoicing['numberSeries'] ?? null,
        ], $kind);
        $docType = $settings->docType;
        $seriesId = $invoicing['numberSeries'] ?? null;
        if ($seriesId !== null) {
            $series = $this->loadDocSeries((int) $seriesId);
            if ($series === null) {
                if ($this->db !== null) {
                    $issues[] = $this->issue('contract.invoicing.numberSeries', self::CODE_NOT_FOUND, "Řada dokladů #{$seriesId} v tomto zdroji dat neexistuje.");
                }
            } elseif ((int) ($series['docState'] ?? 0) === self::STATE_DELETED) {
                $issues[] = $this->issue('contract.invoicing.numberSeries', self::CODE_INVALID_STATE, "Řada dokladů #{$seriesId} je v koši.");
            } elseif ($docType !== null && (string) ($series['doc_type'] ?? '') !== $docType) {
                $issues[] = $this->issue('contract.invoicing.numberSeries', self::CODE_SERIES_TYPE_MISMATCH, "Řada dokladů #{$seriesId} není řadou dokladu „{$docType}“.");
            }
        }
        $bankAccount = $invoicing['bankAccount'] ?? null;
        if ($bankAccount !== null && !$this->referenceExists('economy_codebooks_bank_accounts', (int) $bankAccount)) {
            $issues[] = $this->issue('contract.invoicing.bankAccount', self::CODE_BANK_ACCOUNT_NOT_FOUND, "Bankovní účet #{$bankAccount} v tomto zdroji dat neexistuje.");
        }

        // ── Místa ───────────────────────────────────────────────────────────
        foreach ($places as $index => $place) {
            if (!$this->referenceExists(PlaceDocument::TABLE, (int) $place)) {
                $issues[] = $this->issue("places.{$index}", self::CODE_PLACE_NOT_FOUND, "Místo #{$place} v tomto zdroji dat neexistuje.");
            }
        }

        // ── Řádky ───────────────────────────────────────────────────────────
        $unitIds = [];
        $vatCodes = null;
        $operations = $this->operations();
        foreach ($rows as $index => $row) {
            $item = $row['item'] ?? null;
            if ($item !== null && !$this->referenceExists('economy_items', (int) $item)) {
                $issues[] = $this->issue("rows.{$index}.item", self::CODE_ITEM_NOT_FOUND, "Položka #{$item} v tomto zdroji dat neexistuje.");
            }
            // Jednotka textem (kód), nebo číslem (id aktivní jednotky, #185 D139).
            $unit = PrescriptionRowImportChecks::unitOf($row['unit'] ?? null);
            if ($unit !== null) {
                $unitId = $this->resolveUnit($unit);
                if ($unitId === null) {
                    $issues[] = $this->issue("rows.{$index}.unit", self::CODE_UNIT_NOT_FOUND, PrescriptionRowImportChecks::unitNotFoundMessage($unit));
                } else {
                    $unitIds[$index] = $unitId;
                }
            }
            $vatCode = trim((string) ($row['vatCode'] ?? ''));
            if ($vatCode !== '') {
                $vatCodes ??= $this->vatCodes($docType);
                if ($vatCodes !== [] && !in_array($vatCode, $vatCodes, true)) {
                    $issues[] = $this->issue("rows.{$index}.vatCode", self::CODE_VAT_CODE_UNKNOWN, "Kód DPH „{$vatCode}“ není mezi kódy pro „{$docType}“.");
                }
            }
            $operation = trim((string) ($row['operation'] ?? ''));
            if ($operation !== '' && $docType !== null && $operations !== []
                && !PrescriptionRowImportChecks::operationAllowed($operation, $docType, $operations)
            ) {
                $issues[] = $this->issue("rows.{$index}.operation", self::CODE_OPERATION_INVALID, "Pohyb „{$operation}“ není pohybem dokladu „{$docType}“ (nebo je systémový).");
            }
        }

        return new ContractImportCheck($issues, $kind, $unitIds);
    }

    /** @return array{severity: string, path: string, code: string, message: string} */
    private function issue(string $path, string $code, string $message, string $severity = 'error'): array
    {
        return ['severity' => $severity, 'path' => $path, 'code' => $code, 'message' => $message];
    }

    private static function date(mixed $value): ?string
    {
        $string = trim((string) ($value ?? ''));
        return $string !== '' ? substr($string, 0, 10) : null;
    }

    private function rowChecks(): PrescriptionRowImportChecks
    {
        return new PrescriptionRowImportChecks($this->db, $this->config);
    }

    // ── DB přístup (přepsatelný v testech) ──────────────────────────────────

    /**
     * Kandidáti živé smlouvy s tímto původem, nejnovější první.
     *
     * @return list<array<string, mixed>> {id, number, source_kind, source_ref}
     */
    protected function findBySource(string $sourceKind, string $sourceRef): array
    {
        if ($this->db === null) {
            return [];
        }
        $rows = $this->db->fetchAll(
            'SELECT [id], [number], [source_kind], [source_ref] FROM [' . ContractDocument::TABLE . ']'
            . ' WHERE [source_kind] = %s AND [source_ref] = %s AND [docState] <> %i ORDER BY [id] DESC',
            $sourceKind,
            $sourceRef,
            ContractDocument::STATE_DELETED,
        );
        return array_map(static fn ($row): array => iterator_to_array($row), $rows);
    }

    /**
     * Druh v cíli (id, type, default_place, docState a výchozí hodnoty
     * fakturace `inv_*`), null = neexistuje.
     *
     * @return array<string, mixed>|null
     */
    protected function loadKind(int $kindId): ?array
    {
        if ($this->db === null) {
            return null;
        }
        $row = $this->db->fetch(
            'SELECT [id], [type], [default_place], [docState], '
            . implode(', ', array_map(static fn (string $c): string => "[{$c}]", InvoicingSettings::COLUMNS))
            . ' FROM [' . ContractKindDocument::TABLE . '] WHERE [id] = %i',
            $kindId,
        );
        return $row === null || $row === false ? null : iterator_to_array($row);
    }

    /**
     * Řada dokladů (id, doc_type, docState), null = neexistuje.
     *
     * @return array<string, mixed>|null
     */
    protected function loadDocSeries(int $seriesId): ?array
    {
        if ($this->db === null) {
            return null;
        }
        $row = $this->db->fetch('SELECT [id], [doc_type], [docState] FROM [docs_core_number_series] WHERE [id] = %i', $seriesId);
        return $row === null || $row === false ? null : iterator_to_array($row);
    }

    /** Existuje nesmazaný záznam? Bez DB se bere jako existující. */
    protected function referenceExists(string $table, int $id): bool
    {
        if ($this->db === null) {
            return true;
        }
        $row = $this->db->fetch('SELECT [id] FROM [' . $table . '] WHERE [id] = %i AND [docState] <> %i', $id, self::STATE_DELETED);
        return $row !== null && $row !== false;
    }

    /** Id jednotky: text = kód (system_code, zkratka, název), číslo = id aktivní jednotky; null = nenalezena. */
    protected function resolveUnit(string|int $unit): ?int
    {
        return $this->rowChecks()->resolveUnit($unit);
    }

    /**
     * Kódy DPH pro cílový doklad; prázdné = kontext neznámý, kontrola se
     * přeskočí.
     *
     * @return list<string>
     */
    protected function vatCodes(?string $docType): array
    {
        return $this->rowChecks()->vatCodes($docType);
    }

    /**
     * Pohyby dokladů z konfigurace; prázdné = pohyb se neověřuje.
     *
     * @return array<string, mixed>
     */
    protected function operations(): array
    {
        return $this->rowChecks()->operations();
    }
}
