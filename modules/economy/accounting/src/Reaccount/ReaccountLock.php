<?php

declare(strict_types=1);

namespace Shipard\Module\Economy\Accounting\Reaccount;

use Shipard\Core\Database\DataSourceConnection;

/**
 * Jeden hromadný běh přeúčtování na zdroj dat (#197 U23): pojmenovaný zámek
 * databáze (vzor `DocumentApplier`). Zámek drží spojení, ne proces — pád
 * procesu ho uvolní sám. `isRunning()` se ptá z jiného spojení (detail
 * pravidla, dostupnost akce).
 */
class ReaccountLock
{
    public const string NAME = '.accounting-reaccount';

    private bool $held = false;

    public function __construct(private readonly DataSourceConnection $db)
    {
    }

    /** Vezme zámek bez čekání; false = běh už probíhá. */
    public function acquire(): bool
    {
        $this->held = $this->getLock();
        return $this->held;
    }

    public function release(): void
    {
        if ($this->held) {
            $this->releaseLock();
            $this->held = false;
        }
    }

    /** Drží zámek někdo (i tento proces)? */
    public function isRunning(): bool
    {
        return !$this->isFree();
    }

    protected function getLock(): bool
    {
        return (int) $this->db->fetchSingle('SELECT GET_LOCK(CONCAT(DATABASE(), %s), 0)', self::NAME) === 1;
    }

    protected function releaseLock(): void
    {
        try {
            $this->db->fetchSingle('SELECT RELEASE_LOCK(CONCAT(DATABASE(), %s))', self::NAME);
        } catch (\Throwable) {
            // Spojení spadlo — zámek zanikl s ním.
        }
    }

    protected function isFree(): bool
    {
        return (int) $this->db->fetchSingle('SELECT IS_FREE_LOCK(CONCAT(DATABASE(), %s))', self::NAME) === 1;
    }
}
