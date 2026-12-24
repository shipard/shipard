<?php

declare(strict_types=1);

namespace Shipard\Module\Economy\Pos\Sale;

use Dibi\Connection;
use Shipard\Core\Database\NestedTransaction;
use Shipard\Module\Core\Exchange\Common\ApplyResult;
use Shipard\Module\Core\Exchange\Document\DocumentApplier;

/**
 * Doklady úhrady nad zdrojem dat: prodejka vzniká **pokynem výměnného
 * formátu** přes {@see DocumentApplier} — stejné uložení jako u každého
 * dokladu, včetně zaúčtování a evidence tržeb přes dispečera událostí.
 */
final class ApplierSaleDocuments implements SaleDocuments
{
    public function __construct(
        private readonly Connection $db,
        private readonly DocumentApplier $applier,
    ) {}

    public function lock(array $instruction): bool
    {
        return $this->applier->lockSource($instruction);
    }

    public function unlock(array $instruction): void
    {
        $this->applier->unlockSource($instruction);
    }

    public function transaction(\Closure $work): mixed
    {
        return NestedTransaction::run($this->db, $work);
    }

    public function apply(array $instruction): ApplyResult
    {
        return $this->applier->apply($instruction);
    }

    public function head(int $docId): ?array
    {
        $row = $this->db->fetch('SELECT [doc_number], [total_amount] FROM [docs_core_heads] WHERE [id] = %i', $docId);
        if ($row === null) {
            return null;
        }
        $number = trim((string) ($row['doc_number'] ?? ''));

        return ['number' => $number !== '' ? $number : null, 'total' => round((float) $row['total_amount'], 2)];
    }
}
