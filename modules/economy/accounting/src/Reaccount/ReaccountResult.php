<?php

declare(strict_types=1);

namespace Shipard\Module\Economy\Accounting\Reaccount;

/**
 * Výsledek hromadného přeúčtování (#197 U23): počty a čísla dokladů po
 * skupinách. Na pravidlo se ukládají jen počty ({@see self::counts()}).
 */
final class ReaccountResult
{
    /** @var list<string> doklady, které by `dryRun` přeúčtoval */
    public array $plannedDocs = [];
    /** @var list<string> */
    public array $reaccountedDocs = [];
    /** @var list<string> */
    public array $errorDocs = [];
    /** @var list<string> */
    public array $lockedDocs = [];
    /** @var list<string> */
    public array $failedDocs = [];

    public function __construct(
        public readonly int $candidates,
        public readonly bool $dryRun = false,
    ) {
    }

    public function reaccounted(): int
    {
        return count($this->reaccountedDocs) + count($this->errorDocs);
    }

    public function accountingErrors(): int
    {
        return count($this->errorDocs);
    }

    public function skippedLocked(): int
    {
        return count($this->lockedDocs);
    }

    public function failed(): int
    {
        return count($this->failedDocs);
    }

    /** @return array{candidates: int, reaccounted: int, accountingErrors: int, skippedLocked: int, failed: int} */
    public function counts(): array
    {
        return [
            'candidates'       => $this->candidates,
            'reaccounted'      => $this->reaccounted(),
            'accountingErrors' => $this->accountingErrors(),
            'skippedLocked'    => $this->skippedLocked(),
            'failed'           => $this->failed(),
        ];
    }
}
