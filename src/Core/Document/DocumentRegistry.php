<?php

declare(strict_types=1);

namespace Shipard\Core\Document;

class DocumentRegistry
{
    /** @var array<string, array> tableId → registration */
    private array $registrations = [];

    /**
     * Registrace providerů zámku (`documentLockProviders`, #55 D24) — jedou
     * na registru dokumentů, aby je měla po ruce každá TableGateway. Instance
     * s DB a konfigurací staví až DocumentLockRegistry::forDocuments().
     *
     * @var list<array{table: string, class: string}>
     */
    private array $lockProviders = [];

    /** @var array<string, true> tabulky s aspoň jedním providerem */
    private array $lockTables = [];

    /**
     * @param list<array{table: string, class: string}> $lockProviders
     */
    public function __construct(array $registrations = [], array $lockProviders = [])
    {
        foreach ($registrations as $registration) {
            $this->registrations[$registration['table']] = $registration;
        }
        foreach ($lockProviders as $reg) {
            $this->lockProviders[] = ['table' => $reg['table'], 'class' => $reg['class']];
            $this->lockTables[$reg['table']] = true;
        }
    }

    /** @return list<array{table: string, class: string}> */
    public function getLockProviders(): array
    {
        return $this->lockProviders;
    }

    public function hasLockProviders(string $tableId): bool
    {
        return isset($this->lockTables[$tableId]);
    }

    /**
     * Sloupec typu polymorfní registrace (`typeColumn`), nebo `null` —
     * registrace `{table, class}` a neregistrovaná tabulka typ nemají.
     */
    public function typeColumn(string $tableId): ?string
    {
        $column = $this->registrations[$tableId]['typeColumn'] ?? null;
        return is_string($column) && $column !== '' ? $column : null;
    }

    /**
     * Název třídy dokumentu pro `$data` bez instancování — jediné místo
     * výběru třídy (čte ho `getDocument()` i kontrola typu v
     * `TableGateway::saveDocument()`, #200 D3).
     *
     * @return class-string<Document>
     */
    public function documentClass(string $tableId, array $data = []): string
    {
        $reg = $this->registrations[$tableId] ?? null;
        if ($reg === null) {
            return DefaultDocument::class;
        }

        if (isset($reg['typeColumn'])) {
            $typeValue = $data[$reg['typeColumn']] ?? '';
            $className = is_string($typeValue) || is_int($typeValue)
                ? ($reg['classes'][$typeValue] ?? null)
                : null;
            return ($className ?? $reg['defaultClass'] ?? null) ?: DefaultDocument::class;
        }

        return ($reg['class'] ?? null) ?: DefaultDocument::class;
    }

    public function getDocument(string $tableId, array $data = []): Document
    {
        $className = $this->documentClass($tableId, $data);
        return new $className();
    }
}
