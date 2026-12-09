<?php

declare(strict_types=1);

namespace Shipard\Module\Economy\Accounting\Reaccount;

use Shipard\Core\Database\DataSourceConnection;
use Shipard\Module\Economy\Accounting\AccountingRuleDocument;

/**
 * Poslední přeúčtování pravidla (#197 U24) ve sloupcích `reaccount_*`.
 * Zápis jde přímým UPDATE, ne přes dokument — stopa běhu není změna
 * pravidla (validace, kontrola duplicity ani U19 se jí netýkají).
 *
 * Stav: začátek bez konce = běží nebo nedokončeno (podle zámku), konec
 * s výsledkem `{error: …}` = nespuštěno / odmítnuto.
 */
class RuleReaccountLog
{
    public const string ERROR_NOT_STARTED = 'notStarted';
    public const string ERROR_BUSY = 'busy';
    public const string ERROR_FAILED = 'failed';

    public const string STATE_RUNNING = 'running';
    public const string STATE_UNFINISHED = 'unfinished';
    public const string STATE_DONE = 'done';

    public function __construct(private readonly DataSourceConnection $db)
    {
    }

    /**
     * Stav posledního přeúčtování pravidla; `null` = pravidlo se nepřeúčtovalo.
     * Začátek bez konce je „běží“, jen když zámek přeúčtování někdo drží —
     * jinak proces skončil bez zápisu konce (pád) a je „nedokončeno“.
     *
     * @param array<string, mixed> $rule řádek pravidla
     * @return self::STATE_*|self::ERROR_*|null
     */
    public static function state(array $rule, bool $lockHeld): ?string
    {
        if (self::blank($rule['reaccount_started_at'] ?? null)) {
            return null;
        }
        if (self::blank($rule['reaccount_finished_at'] ?? null)) {
            return $lockHeld ? self::STATE_RUNNING : self::STATE_UNFINISHED;
        }
        $error = self::result($rule)['error'] ?? null;
        return in_array($error, [self::ERROR_NOT_STARTED, self::ERROR_BUSY, self::ERROR_FAILED], true)
            ? $error
            : self::STATE_DONE;
    }

    /**
     * Uložený výsledek běhu (`reaccount_result`); nečitelný = prázdný.
     *
     * @param array<string, mixed> $rule
     * @return array<string, mixed>
     */
    public static function result(array $rule): array
    {
        $value = $rule['reaccount_result'] ?? null;
        if (is_string($value) && $value !== '') {
            $value = json_decode($value, true);
        }
        return is_array($value) ? $value : [];
    }

    private static function blank(mixed $value): bool
    {
        return $value === null || $value === '';
    }

    public function start(int $ruleId): void
    {
        $this->write($ruleId, [
            'reaccount_started_at'  => $this->now(),
            'reaccount_finished_at' => null,
            'reaccount_result'      => null,
        ]);
    }

    /** @param array<string, mixed> $result počty, nebo `{error: …}` */
    public function finish(int $ruleId, array $result): void
    {
        $this->write($ruleId, [
            'reaccount_finished_at' => $this->now(),
            'reaccount_result'      => json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);
    }

    /** Proces na pozadí nevznikl. */
    public function notStarted(int $ruleId): void
    {
        $this->finish($ruleId, ['error' => self::ERROR_NOT_STARTED]);
    }

    /** @param array<string, mixed> $values */
    protected function write(int $ruleId, array $values): void
    {
        $this->db->updateWhere(AccountingRuleDocument::TABLE, $values, '`id` = %i', $ruleId);
    }

    protected function now(): string
    {
        return (new \DateTimeImmutable())->format('Y-m-d H:i:s');
    }
}
