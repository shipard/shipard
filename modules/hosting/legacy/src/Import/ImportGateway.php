<?php

declare(strict_types=1);

namespace Shipard\Module\Hosting\Legacy\Import;

use Shipard\Core\Document\TableGateway;

/**
 * Gateway bez vlastní transakce — import ukládá všechny řádky v jedné
 * transakci, kterou drží `LegacyImport::apply()`. Druhý `START TRANSACTION`
 * by v MariaDB vnější transakci potichu commitnul (stejný důvod jako
 * `TransactionlessTableGateway` v core.exchange, na kterém hosting nezávisí).
 */
class ImportGateway extends TableGateway
{
    protected function beginTransaction(): void {}

    protected function commitTransaction(): void {}

    protected function rollbackTransaction(): void {}

    protected function transactionsExternal(): bool
    {
        return true;
    }
}
