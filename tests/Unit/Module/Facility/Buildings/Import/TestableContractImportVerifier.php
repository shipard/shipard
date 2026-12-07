<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Facility\Buildings\Import;

use Shipard\Module\Facility\Buildings\Import\ContractImportVerifier;

/** Kontrola pokynu smlouvy nad pamětí: DB dotazy nahrazují pole. */
class TestableContractImportVerifier extends ContractImportVerifier
{
    /** @var array<int, array<string, mixed>> druhy smluv podle id */
    public array $kinds = [];
    /** @var array<int, array<string, mixed>> řady dokladů podle id */
    public array $docSeries = [];
    /** @var array<string, list<int>> tabulka → existující id */
    public array $references = [];
    /** @var array<string, int> kód jednotky → id */
    public array $units = [];
    /** @var list<string> kódy DPH; prázdné = kontext neznámý */
    public array $vatCodes = [];
    /** @var array<string, mixed> pohyby dokladů */
    public array $operations = [];
    /** @var list<array<string, mixed>> smlouvy s původem (kandidáti dotazu) */
    public array $contracts = [];
    /** @var list<?string> typy dokladů, pro které se ptal na kódy DPH */
    public array $vatCodeQueries = [];

    protected function findBySource(string $sourceKind, string $sourceRef): array
    {
        // Collation sloupce nerozlišuje velikost písmen — vrací kandidáty.
        return array_values(array_filter(
            $this->contracts,
            static fn (array $row): bool => strcasecmp((string) $row['source_kind'], $sourceKind) === 0
                && strcasecmp((string) $row['source_ref'], $sourceRef) === 0,
        ));
    }

    protected function loadKind(int $kindId): ?array
    {
        return $this->kinds[$kindId] ?? null;
    }

    protected function loadDocSeries(int $seriesId): ?array
    {
        return $this->docSeries[$seriesId] ?? null;
    }

    protected function referenceExists(string $table, int $id): bool
    {
        return in_array($id, $this->references[$table] ?? [], true);
    }

    protected function resolveUnit(string|int $unit): ?int
    {
        return $this->units[$unit] ?? null;
    }

    protected function vatCodes(?string $docType): array
    {
        $this->vatCodeQueries[] = $docType;
        return $this->vatCodes;
    }

    protected function operations(): array
    {
        return $this->operations;
    }
}
