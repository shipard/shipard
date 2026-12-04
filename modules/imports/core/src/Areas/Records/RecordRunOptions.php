<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas\Records;

use Shipard\Module\Imports\Core\Connector\RecordFilter;

/**
 * Jak má běh převodu záznamů proběhnout ({@see RecordConverter::run()}).
 */
final readonly class RecordRunOptions
{
    /**
     * @param bool $check Zkontrolovat (D118): tentýž běh bez zápisu do cíle
     * @param RecordFilter $filter zúžení běhu; prázdný filtr = úplný běh
     */
    public function __construct(
        public bool $check = false,
        public RecordFilter $filter = new RecordFilter(),
    ) {
    }
}
