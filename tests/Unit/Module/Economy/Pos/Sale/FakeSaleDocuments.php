<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Economy\Pos\Sale;

use Shipard\Module\Core\Exchange\Common\ApplyResult;
use Shipard\Module\Economy\Pos\Sale\SaleDocuments;

/**
 * Doklady úhrady v paměti: pokyn „uloží“ jako prodejku s částkou z jeho
 * kontrolního součtu a transakce při výjimce vrátí prodejky i úložiště
 * prodejů — jako databáze.
 */
final class FakeSaleDocuments implements SaleDocuments
{
    /** @var list<array<string, mixed>> pokyny, které došly k uložení */
    public array $applied = [];

    /** @var array<int, array{number: ?string, total: float}> uložené prodejky */
    public array $docs = [];

    /** Zámek drží jiné volání. */
    public bool $busy = false;

    /** @var (\Closure(): void)|null jednorázově při čekání na zámek — „jiné volání“ mezi kontrolou a transakcí */
    public ?\Closure $whileWaiting = null;

    public int $locks = 0;
    public int $unlocks = 0;
    public int $rollbacks = 0;

    /** Výsledek příštích uložení místo úspěchu. */
    public ?ApplyResult $refusal = null;

    /** Částka, na kterou prodejka „vyjde“, místo kontrolního součtu pokynu. */
    public ?float $computedTotal = null;

    private int $nextId = 501;

    public function __construct(private readonly InMemorySaleStore $store) {}

    public function lock(array $instruction): bool
    {
        if ($this->busy) {
            return false;
        }
        $hook = $this->whileWaiting;
        $this->whileWaiting = null;
        if ($hook !== null) {
            $hook();
        }
        $this->locks++;
        return true;
    }

    public function unlock(array $instruction): void
    {
        $this->unlocks++;
    }

    public function transaction(\Closure $work): mixed
    {
        $sales = $this->store->sales;
        $docs = $this->docs;
        try {
            return $work();
        } catch (\Throwable $e) {
            $this->store->sales = $sales;
            $this->docs = $docs;
            $this->rollbacks++;
            throw $e;
        }
    }

    public function apply(array $instruction): ApplyResult
    {
        $this->applied[] = $instruction;
        if ($this->refusal !== null) {
            return $this->refusal;
        }
        $id = $this->nextId++;
        $this->docs[$id] = [
            'number' => 'PR-' . $id,
            'total'  => $this->computedTotal ?? (float) $instruction['totals']['totalAmount'],
        ];
        return ApplyResult::ok($instruction + ['savedDocId' => $id], $id);
    }

    public function head(int $docId): ?array
    {
        return $this->docs[$docId] ?? null;
    }
}
