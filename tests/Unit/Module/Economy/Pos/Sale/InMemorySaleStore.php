<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Economy\Pos\Sale;

use Shipard\Module\Economy\Pos\Sale\SaleState;
use Shipard\Module\Economy\Pos\Sale\SaleStore;
use Shipard\Module\Economy\Pos\Sale\StoredSale;

/**
 * Úložiště prodejů v paměti se stejnými podmínkami zápisu jako tabulka:
 * unikátní UUID, uložení jen nad danou revizí rozpracovaného prodeje.
 * `$beforeWrite` pustí „jiné okno“ mezi čtení a zápis.
 */
final class InMemorySaleStore extends SaleStore
{
    /**
     * Prodeje podle UUID; dokončený nese navíc `doc`, `docNumber`, `method`, `paid`, `completed`.
     *
     * @var array<string, array<string, mixed>>
     */
    public array $sales = [];

    /** Počet čtení se zámkem řádku (transakce úhrady). */
    public int $locked = 0;

    /** Příští dokončení prodeje selže — jako by řádek mezitím někdo změnil. */
    public bool $failComplete = false;

    /** Počet skutečných zápisů (insert + update). */
    public int $writes = 0;

    /** @var (\Closure(self): void)|null jednorázově před příštím zápisem */
    public ?\Closure $beforeWrite = null;

    public function __construct()
    {
        parent::__construct(null);
    }

    /** @param list<array<string, mixed>> $rows */
    public function put(string $uuid, int $register, array $rows, int $revision = 1, string $state = SaleState::OPEN, string $updated = '2026-12-24 10:00:00'): void
    {
        $total = round(array_sum(array_column($rows, 'amount')), 2);
        $this->sales[$uuid] = [
            'register' => $register, 'state' => $state, 'rows' => $rows, 'revision' => $revision,
            'total' => $total, 'user' => null, 'updated' => $updated,
        ];
    }

    public function find(string $uuid): ?StoredSale
    {
        $sale = $this->sales[$uuid] ?? null;
        return $sale === null
            ? null
            : new StoredSale(
                $uuid,
                $sale['register'],
                $sale['state'],
                $sale['rows'],
                $sale['revision'],
                $sale['total'],
                $sale['doc'] ?? null,
                $sale['docNumber'] ?? null,
                $sale['method'] ?? null,
                $sale['paid'] ?? null,
                $sale['completed'] ?? null,
            );
    }

    public function findForUpdate(string $uuid): ?StoredSale
    {
        $this->interleave();
        $this->locked++;
        return $this->find($uuid);
    }

    public function complete(string $uuid, int $revision, int $docId, string $method, float $paidAmount, \DateTimeImmutable $now): bool
    {
        $sale = $this->sales[$uuid] ?? null;
        if ($this->failComplete || $sale === null || $sale['revision'] !== $revision || $sale['state'] !== SaleState::OPEN) {
            return false;
        }
        $this->writes++;
        $this->sales[$uuid] = [
            'state' => SaleState::DONE, 'doc' => $docId, 'docNumber' => 'PR-' . $docId, 'method' => $method,
            'paid' => $paidAmount, 'completed' => $now->format('Y-m-d H:i:s'), 'updated' => $now->format('Y-m-d H:i:s'),
        ] + $sale;
        return true;
    }

    /** Stav úložiště pro vrácení transakce v testu. */
    public function snapshot(): array
    {
        return $this->sales;
    }

    public function insert(string $uuid, int $register, ?int $userId, array $rows, float $total, \DateTimeImmutable $now): bool
    {
        $this->interleave();
        if (isset($this->sales[$uuid])) {
            return false;
        }
        $this->writes++;
        $this->sales[$uuid] = [
            'register' => $register, 'state' => SaleState::OPEN, 'rows' => $rows, 'revision' => 1,
            'total' => $total, 'user' => $userId, 'updated' => $now->format('Y-m-d H:i:s'),
        ];
        return true;
    }

    public function update(string $uuid, int $baseRevision, array $rows, float $total, \DateTimeImmutable $now): bool
    {
        $this->interleave();
        $sale = $this->sales[$uuid] ?? null;
        if ($sale === null || $sale['revision'] !== $baseRevision || $sale['state'] !== SaleState::OPEN) {
            return false;
        }
        $this->writes++;
        $this->sales[$uuid] = ['rows' => $rows, 'total' => $total, 'revision' => $baseRevision + 1, 'updated' => $now->format('Y-m-d H:i:s')] + $sale;
        return true;
    }

    public function delete(string $uuid): bool
    {
        $this->interleave();
        if (($this->sales[$uuid]['state'] ?? null) !== SaleState::OPEN) {
            return false;
        }
        unset($this->sales[$uuid]);
        return true;
    }

    public function prune(\DateTimeImmutable $olderThan): int
    {
        $limit = $olderThan->format('Y-m-d H:i:s');
        $before = count($this->sales);
        $this->sales = array_filter(
            $this->sales,
            static fn (array $sale): bool => $sale['state'] !== SaleState::OPEN || $sale['updated'] >= $limit,
        );
        return $before - count($this->sales);
    }

    private function interleave(): void
    {
        $hook = $this->beforeWrite;
        $this->beforeWrite = null;
        if ($hook !== null) {
            $hook($this);
        }
    }
}
