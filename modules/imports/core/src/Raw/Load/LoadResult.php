<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Raw\Load;

use Shipard\Module\Imports\Core\Raw\AttState;
use Shipard\Module\Imports\Core\Raw\SourceCode;

/** Výsledek úspěšného načtení snímku. */
final readonly class LoadResult
{
    /**
     * @param array<string, int> $tableRows tabulka → počet řádků
     * @param list<string> $warnings co se nepovedlo uklidit po přepnutí
     * @param RedactionResult $redaction vymazané sloupce s tajemstvím a podezřelé sloupce (D39)
     */
    public function __construct(
        public SourceCode $source,
        public int $snapshotId,
        public string $databaseName,
        public array $tableRows,
        public int $databaseBytes,
        public AttState $attState,
        public int $attFiles,
        public int $attBytes,
        public ?int $replacedSnapshotId,
        public array $warnings,
        public RedactionResult $redaction,
    ) {
    }

    public function rowsTotal(): int
    {
        return array_sum($this->tableRows);
    }
}
