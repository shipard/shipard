<?php

declare(strict_types=1);

namespace Shipard\Module\Economy\Accbal\Checks;

use Shipard\Core\Accounting\RuleDescription;
use Shipard\Core\Alerts\AlertCheck;
use Shipard\Core\Alerts\AlertFinding;

/**
 * Pravidlo účtování mimo saldokonto (#197 D5, U22) — živé pravidlo, jehož
 * syntetiku saldokonto sleduje, ale cílový účet do žádného saldokonta
 * nepatří: pohledávky a závazky na něm by se nepárovaly. Jeden nález na
 * pravidlo (`findingKey` = id).
 *
 * Účet saldokonta (`account_number`) je prefix jako v `LedgerGenerator`:
 * syntetiku pokrývá, když je prefix začátkem syntetiky nebo syntetika
 * začátkem prefixu (`311` × `31`, `311` × `3112`); cíl pokrývá, když cíl
 * prefixem začíná. Platí živé účty saldokonta s živou skupinou, platné
 * k dnešku.
 */
class RulesOutsideBalanceCheck extends AlertCheck
{
    /** Stable tableId of economy_accounting_rules. */
    private const SUBJECT_TABLE_ID = 492;

    /** Živé stavy pravidel i účtů saldokonta. */
    private const LIVING_STATES = [10, 40, 80];

    public function run(): array
    {
        $prefixes = $this->balancePrefixes($this->today());
        if ($prefixes === []) {
            return [];
        }
        $outside = [];
        foreach ($this->loadLivingRules() as $rule) {
            $number = (string) ($rule['_account_number'] ?? '');
            if ($number !== ''
                && self::syntheticCovered($prefixes, (string) $rule['synthetic'])
                && !self::accountCovered($prefixes, $number)
            ) {
                $outside[] = $rule;
            }
        }
        if ($outside === []) {
            return [];
        }

        $sentences = $this->sentences($outside);
        $cs = $this->language === 'cs';
        $findings = [];
        foreach ($outside as $rule) {
            $id = (int) $rule['id'];
            $synthetic = (string) $rule['synthetic'];
            $number = (string) $rule['_account_number'];
            $sentence = $sentences[$id] ?? '';
            $findings[] = new AlertFinding(
                findingKey: (string) $id,
                title: $cs
                    ? sprintf('Pravidlo účtování pro %s vede mimo saldokonto', $synthetic)
                    : sprintf('Accounting rule for %s leads outside receivables and payables tracking', $synthetic),
                message: ($sentence !== '' ? $sentence . '. ' : '') . ($cs
                    ? sprintf('Syntetický účet %s se sleduje v saldokontu, cílový účet %s ale do žádného saldokonta nepatří '
                        . '— pohledávky a závazky na něm se nebudou párovat.', $synthetic, $number)
                    : sprintf('Synthetic account %s is tracked in receivables and payables, but target account %s is not '
                        . '— balances on it will not be matched.', $synthetic, $number)),
                severity: 'warning',
                subjectTableId: self::SUBJECT_TABLE_ID,
                subjectRowId: $id,
                actions: [[
                    'id'      => 'open_rule',
                    'label'   => $cs ? 'Otevřít pravidlo' : 'Open rule',
                    'kind'    => 'open_form',
                    'variant' => 'primary',
                    'primary' => true,
                    'target'  => ['table' => 'economy_accounting_rules', 'mode' => 'edit', 'id' => $id],
                ]],
                context: ['synthetic' => $synthetic, 'account' => $number],
            );
        }
        return $findings;
    }

    /** @param list<string> $prefixes */
    public static function syntheticCovered(array $prefixes, string $synthetic): bool
    {
        foreach ($prefixes as $prefix) {
            if (str_starts_with($synthetic, $prefix) || str_starts_with($prefix, $synthetic)) {
                return true;
            }
        }
        return false;
    }

    /** @param list<string> $prefixes */
    public static function accountCovered(array $prefixes, string $number): bool
    {
        foreach ($prefixes as $prefix) {
            if (str_starts_with($number, $prefix)) {
                return true;
            }
        }
        return false;
    }

    // ── Čtení (přepsatelné v testech) ───────────────────────────────────────

    protected function today(): string
    {
        return date('Y-m-d');
    }

    /**
     * Prefixy živých účtů saldokonta platných k datu.
     *
     * @return list<string>
     */
    protected function balancePrefixes(string $date): array
    {
        $prefixes = [];
        foreach ($this->db->fetchAll(
            'SELECT a.[account_number]
             FROM [economy_accbal_balance_accounts] a
             JOIN [economy_accbal_balances] b ON b.[id] = a.[balance]
             WHERE a.[docState] IN %in AND b.[docState] IN %in
               AND (a.[valid_from] IS NULL OR a.[valid_from] <= %s) AND (a.[valid_to] IS NULL OR a.[valid_to] >= %s)
               AND (b.[valid_from] IS NULL OR b.[valid_from] <= %s) AND (b.[valid_to] IS NULL OR b.[valid_to] >= %s)',
            self::LIVING_STATES,
            self::LIVING_STATES,
            $date,
            $date,
            $date,
            $date,
        ) as $row) {
            $prefix = trim((string) ($row['account_number'] ?? ''));
            if ($prefix !== '') {
                $prefixes[] = $prefix;
            }
        }
        return array_values(array_unique($prefixes));
    }

    /**
     * Živá pravidla s číslem cílového účtu (`_account_number`).
     *
     * @return list<array<string, mixed>>
     */
    protected function loadLivingRules(): array
    {
        return $this->db->fetchAll(
            'SELECT r.*, a.[number] AS _account_number
             FROM [economy_accounting_rules] r
             LEFT JOIN [economy_accounting_accounts] a ON a.[id] = r.[account]
             WHERE r.[docState] IN %in
             ORDER BY r.[synthetic], r.[id]',
            self::LIVING_STATES,
        );
    }

    /**
     * @param list<array<string, mixed>> $rules
     * @return array<int, string>
     */
    protected function sentences(array $rules): array
    {
        return RuleDescription::fromConfig($this->config, $this->language)
            ->describeAll($rules, $this->db->getDibiConnection());
    }
}
