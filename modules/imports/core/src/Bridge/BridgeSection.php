<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Bridge;

use Shipard\Core\Reports\ReportMessageSeverity;
use Shipard\Core\Reports\ReportRow;

/**
 * Část převodního můstku za jeden zdroj převodu (#185 D43): řádky a zprávy
 * kontrol. Zpráva nese index řádku **uvnitř části** (nebo `null`) —
 * `rowRef` výsledku z něj skládá builder, který zná posun části.
 */
final readonly class BridgeSection
{
    /**
     * @param list<ReportRow> $rows
     * @param list<array{severity: ReportMessageSeverity, code: string, text: string, row: ?int}> $notes
     */
    public function __construct(
        public array $rows,
        public array $notes,
    ) {
    }
}
