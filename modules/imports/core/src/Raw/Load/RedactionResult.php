<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Raw\Load;

use Shipard\Module\Imports\Core\Raw\TableColumns;

/** Výsledek vymazání sloupců s tajemstvím v načtené databázi (#185 D39). */
final readonly class RedactionResult
{
    /**
     * @param array<string, array<string, int>> $redacted tabulka → sloupec → počet vymazaných řádků
     * @param array<string, list<string>> $secretLike tabulka → podezřelé sloupce, které vymazané nejsou
     */
    public function __construct(
        public array $redacted,
        public array $secretLike,
    ) {
    }

    public function columns(): int
    {
        return TableColumns::count($this->redacted);
    }

    public function tables(): int
    {
        return count($this->redacted);
    }

    public function rows(): int
    {
        return array_sum(array_map('array_sum', $this->redacted));
    }
}
