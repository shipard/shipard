<?php

declare(strict_types=1);

namespace Shipard\Module\Economy\Accounting;

use Shipard\Core\Config\ConfigRuntime;

/**
 * Kontrola odkazů pravidla účtování (#197 D9, U22) — jediné místo, které
 * říká, že syntetika, cílový účet a hodnoty podmínek pravidla existují.
 * Volá ji validace pravidla ({@see AccountingRuleDocument}) i upozornění
 * Neplatné pravidlo ({@see Checks\RulesInvalidCheck}).
 *
 * - syntetika existuje v rozvrhu jako účet úrovně 3 mimo koš
 *   (`synthetic_not_found`),
 * - cíl je analytický účet (úroveň 4) v živém stavu (`account_invalid`) se
 *   stejnou povahou účtu jako syntetika (`account_kind_mismatch`); syntetika
 *   cíle se shodovat nemusí (311 → 315300),
 * - hodnoty podmínek existují — záznam tabulky mimo koš, klíč cfgItemu
 *   (`condition_value_invalid`).
 *
 * Že cíl k dnešku neplatí, zatímco pravidlo platí dál
 * ({@see self::targetExpired()}), hlásí jen upozornění — uložení pravidla
 * to neodmítá.
 */
class RuleReferenceCheck
{
    private const int STATE_DELETED = 90;

    private const int LEVEL_SYNTHETIC = 3;

    private const int LEVEL_ANALYTIC = 4;

    public function __construct(
        private readonly ?\Dibi\Connection $db,
        private readonly ?ConfigRuntime $config,
    ) {}

    /**
     * Problémy odkazů pravidla v pořadí syntetika, účet, podmínky. Pravidlo
     * má prázdné hodnoty jako null a syntetiku bez mezer.
     *
     * @param array<string, mixed> $rule
     * @param array<string, array<string, mixed>> $conditions cfgItem `economy.accounting.ruleConditions`
     * @return list<RuleProblem>
     */
    public function problems(array $rule, array $conditions): array
    {
        $problems = [];
        $synthetic = $this->checkSynthetic($rule, $problems);
        $this->checkAccount($rule, $synthetic, $problems);
        $this->checkConditions($rule, $conditions, $problems);
        return $problems;
    }

    /**
     * Cílový účet k `$today` neplatí (konec platnosti účtu je před dneškem),
     * zatímco pravidlo platí dál (bez konce nebo s koncem od dneška).
     *
     * @param array<string, mixed> $rule
     */
    public function targetExpired(array $rule, string $today): bool
    {
        $ruleTo = self::date($rule['valid_to'] ?? null);
        if ($ruleTo !== null && $ruleTo < $today) {
            return false;
        }
        $accountId = (int) ($rule['account'] ?? 0);
        $account = $accountId > 0 ? $this->loadAccount($accountId) : null;
        $accountTo = self::date($account['valid_to'] ?? null);
        return $accountTo !== null && $accountTo < $today;
    }

    /**
     * @param array<string, mixed> $rule
     * @param list<RuleProblem> $problems
     * @return ?array<string, mixed> řádek syntetiky, null = chyba
     */
    private function checkSynthetic(array $rule, array &$problems): ?array
    {
        $synthetic = trim((string) ($rule['synthetic'] ?? ''));
        if ($synthetic === '') {
            $problems[] = new RuleProblem(RuleProblem::REQUIRED, 'synthetic', 'Syntetický účet je povinný');
            return null;
        }
        $account = $this->loadAccountByNumber($synthetic);
        if ($account === null
            || (int) ($account['account_level'] ?? 0) !== self::LEVEL_SYNTHETIC
            || (int) ($account['docState'] ?? 0) === self::STATE_DELETED
        ) {
            $problems[] = new RuleProblem(
                RuleProblem::SYNTHETIC_NOT_FOUND,
                'synthetic',
                "Syntetický účet {$synthetic} v účtovém rozvrhu není",
            );
            return null;
        }
        return $account;
    }

    /**
     * @param array<string, mixed> $rule
     * @param ?array<string, mixed> $synthetic
     * @param list<RuleProblem> $problems
     */
    private function checkAccount(array $rule, ?array $synthetic, array &$problems): void
    {
        $accountId = (int) ($rule['account'] ?? 0);
        if ($accountId === 0) {
            $problems[] = new RuleProblem(RuleProblem::REQUIRED, 'account', 'Účet je povinný');
            return;
        }
        $account = $this->loadAccount($accountId);
        if ($account === null
            || (int) ($account['account_level'] ?? 0) !== self::LEVEL_ANALYTIC
            || !in_array((int) ($account['docState'] ?? 0), AccountingRuleDocument::LIVING_STATES, true)
        ) {
            $problems[] = new RuleProblem(
                RuleProblem::ACCOUNT_INVALID,
                'account',
                'Účet musí být aktivní analytický účet rozvrhu',
            );
            return;
        }
        if ($synthetic !== null && self::kind($account) !== self::kind($synthetic)) {
            $problems[] = new RuleProblem(
                RuleProblem::ACCOUNT_KIND_MISMATCH,
                'account',
                sprintf(
                    'Účet %s má jinou povahu než syntetický účet %s',
                    (string) $account['number'],
                    (string) $synthetic['number'],
                ),
            );
        }
    }

    /**
     * @param array<string, mixed> $rule
     * @param array<string, array<string, mixed>> $conditions
     * @param list<RuleProblem> $problems
     */
    private function checkConditions(array $rule, array $conditions, array &$problems): void
    {
        foreach ($conditions as $condition) {
            $column = (string) $condition['ruleColumn'];
            $value = $rule[$column] ?? null;
            if ($value === null || $value === '' || $value === 0 || $value === '0') {
                continue;
            }
            $exists = isset($condition['table'])
                ? $this->recordExists((string) $condition['table'], (int) $value)
                : $this->cfgItemHasKey((string) $condition['cfgItem'], (string) $value);
            if (!$exists) {
                $problems[] = new RuleProblem(RuleProblem::CONDITION_VALUE_INVALID, $column, 'Neznámá hodnota podmínky');
            }
        }
    }

    /** Datum jako 'Y-m-d' — DB date, DateTime i řetězec z formuláře. */
    public static function date(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d');
        }
        return substr((string) $value, 0, 10);
    }

    /** @param array<string, mixed> $account */
    private static function kind(array $account): ?int
    {
        $kind = $account['account_kind'] ?? null;
        return $kind === null || $kind === '' ? null : (int) $kind;
    }

    // ── Konfigurace a DB přístup (přepsatelné v testech) ────────────────────

    protected function cfgItemHasKey(string $cfgItem, string $key): bool
    {
        $items = $this->config?->cfgItem($cfgItem);
        // Bez konfigurace (unit test bez seamu) se hodnota nehlídá.
        return !is_array($items) || is_array($items[$key] ?? null);
    }

    /** @return ?array<string, mixed> */
    protected function loadAccountByNumber(string $number): ?array
    {
        if ($this->db === null) {
            return null;
        }
        $row = $this->db->fetch(
            'SELECT [id], [number], [account_level], [account_kind], [docState], [valid_from], [valid_to]
             FROM [economy_accounting_accounts] WHERE [number] = %s',
            $number,
        );
        return $row !== null ? $row->toArray() : null;
    }

    /** @return ?array<string, mixed> */
    protected function loadAccount(int $id): ?array
    {
        if ($this->db === null) {
            return null;
        }
        $row = $this->db->fetch(
            'SELECT [id], [number], [account_level], [account_kind], [docState], [valid_from], [valid_to]
             FROM [economy_accounting_accounts] WHERE [id] = %i',
            $id,
        );
        return $row !== null ? $row->toArray() : null;
    }

    /** Záznam tabulky podmínky existuje a není v koši. */
    protected function recordExists(string $table, int $id): bool
    {
        if ($this->db === null) {
            return true;
        }
        $row = $this->db->fetch('SELECT * FROM %n WHERE [id] = %i', $table, $id);
        if ($row === null) {
            return false;
        }
        $state = $row['docState'] ?? null;
        return $state === null || (int) $state !== self::STATE_DELETED;
    }
}
