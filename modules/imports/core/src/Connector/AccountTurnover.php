<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Connector;

/**
 * Obrat jednoho účtu zdroje v intervalu dat (#185 D43, task U1) — podklad
 * převodního můstku účtů. `key` je klíč položky mapy účtů
 * ({@see AccountTurnoverSource::accountsMapId()}), tedy totéž, co konektor
 * dává jako {@see SourceValue::$key} hodnotám té mapy.
 */
final readonly class AccountTurnover
{
    /**
     * @param string $key klíč účtu ve zdroji = klíč položky mapy účtů
     * @param float $debit obrat strany Má dáti
     * @param float $credit obrat strany Dal
     * @param int $count počet řádků deníku, ze kterých obrat vznikl
     */
    public function __construct(
        public string $key,
        public float $debit,
        public float $credit,
        public int $count = 0,
    ) {
        if ($key === '' || mb_strlen($key) > SourceValue::KEY_MAX_LENGTH) {
            throw new \InvalidArgumentException('Account turnover key must have 1–' . SourceValue::KEY_MAX_LENGTH . ' characters');
        }
        if ($count < 0) {
            throw new \InvalidArgumentException("Account turnover '{$key}': count must not be negative");
        }
    }
}
