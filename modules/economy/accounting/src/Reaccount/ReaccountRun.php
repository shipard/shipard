<?php

declare(strict_types=1);

namespace Shipard\Module\Economy\Accounting\Reaccount;

use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Logging\ErrorLogger;

/**
 * Hromadné přeúčtování (#197 U23): pod zámkem zdroje dat projde kandidáty,
 * zamčený doklad přeskočí, ostatní přeúčtuje. Výjimka u jednoho dokladu se
 * zaloguje a běh pokračuje. `dryRun` jen sečte kandidáty a zamčené doklady,
 * nic nezapíše a zámek nebere.
 */
class ReaccountRun
{
    public function __construct(
        private readonly DataSourceConnection $db,
        private readonly ReaccountCandidates $candidates,
        private readonly Reaccounting $reaccounting,
        private readonly ReaccountLock $lock,
    ) {
    }

    /** @throws ReaccountBusy obsazený zámek — přeúčtování už běží */
    public function run(ReaccountFilter $filter, bool $dryRun = false): ReaccountResult
    {
        if (!$dryRun && !$this->lock->acquire()) {
            throw new ReaccountBusy('Přeúčtování už běží.');
        }
        try {
            $ids = $this->candidates->ids($filter);
            $result = new ReaccountResult(count($ids), $dryRun);
            foreach ($ids as $docId) {
                $head = $this->loadHead($docId);
                if ($head === null || (int) ($head['docState'] ?? 0) !== ReaccountCandidates::DOC_STATE_OK) {
                    continue; // změnil se mezi výběrem a přeúčtováním
                }
                $label = self::label($head);
                if ($this->reaccounting->lockReasons($head) !== []) {
                    $result->lockedDocs[] = $label;
                    continue;
                }
                if ($dryRun) {
                    $result->plannedDocs[] = $label;
                    continue;
                }
                try {
                    $outcome = $this->reaccounting->account($docId);
                } catch (\Throwable $e) {
                    ErrorLogger::logException($e, 'accounting-reaccount: document failed (doc ' . $docId . ')');
                    $result->failedDocs[] = $label;
                    continue;
                }
                if ((int) ($outcome['state'] ?? 0) === 2) {
                    $result->errorDocs[] = $label;
                } else {
                    $result->reaccountedDocs[] = $label;
                }
            }
            return $result;
        } finally {
            if (!$dryRun) {
                $this->lock->release();
            }
        }
    }

    /** @return array<string, mixed>|null */
    protected function loadHead(int $docId): ?array
    {
        return $this->db->fetchRow('SELECT * FROM `docs_core_heads` WHERE `id` = %i', $docId);
    }

    /** @param array<string, mixed> $head */
    private static function label(array $head): string
    {
        $number = trim((string) ($head['doc_number'] ?? ''));
        return $number !== '' ? $number : '#' . (int) ($head['id'] ?? 0);
    }
}
