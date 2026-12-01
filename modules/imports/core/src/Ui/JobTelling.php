<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Ui;

use Shipard\Module\Imports\Core\Jobs\JobLog;

/**
 * Co detail zdroje převodu potřebuje, aby úlohy popsal slovy (#185 D61):
 * evidence úloh (odvozený stav, hodiny), jména uživatelů a časy snímků —
 * načtené jednou pro Přehled i tab Úlohy.
 */
final readonly class JobTelling
{
    /**
     * @param array<int, string> $users id uživatele → jméno
     * @param array<int, mixed> $snapshotTimes id snímku → čas snímku
     */
    public function __construct(
        public JobLog $jobs,
        public array $users,
        public array $snapshotTimes,
    ) {
    }
}
