<?php

declare(strict_types=1);

namespace Shipard\Module\Economy\Accounting;

use Shipard\Core\Accounting\RuleDescription;
use Shipard\Core\Accounting\RuleLabels;
use Shipard\Core\Config\ConfigCompiler;
use Shipard\Core\Document\Document;
use Shipard\Core\Document\ValidationError;
use Shipard\Core\Document\ValidationResult;

/**
 * Pravidlo účtování (#197 D1, D4, D9, U9, U14) — upřesní účet, na který
 * vede maska předpisu: „místo syntetiky 602 účtuj na 602006, když …“.
 *
 * Validace:
 * - syntetika existuje v rozvrhu jako účet úrovně 3 (`synthetic_not_found`),
 * - cíl je analytický účet (úroveň 4) v živém stavu (`account_invalid`) se
 *   stejnou povahou účtu jako syntetika (`account_kind_mismatch`); syntetika
 *   cíle se shodovat nemusí (311 → 315300),
 * - hodnoty podmínek existují — záznam tabulky mimo koš, klíč cfgItemu
 *   (`condition_value_invalid`); podmínky říká cfgItem
 *   `economy.accounting.ruleConditions` (U10),
 * - `valid_from` ≤ `valid_to`,
 * - jiné živé pravidlo téže syntetiky se stejnými hodnotami všech podmínek
 *   (i prázdných) a překrývající se platností = `duplicate_rule` (D4) —
 *   ruční pořadí pravidel není.
 *
 * Kdy validace běží (U19): nové pravidlo, uložení dat (i spolu se změnou
 * stavu) a návrat z archivu nebo koše do živého stavu validují celé
 * pravidlo — obnova tak projde i kontrolou duplicity proti uloženým
 * hodnotám. Ostatní přechody stavu (mezi živými stavy, do archivu, do koše)
 * se nevalidují: pravidlo s archivovaným cílem nebo vyřazenou hodnotou
 * podmínky jde otevřít k opravě, archivovat i smazat.
 *
 * Že řádek deníku z hlavičky nesplní podmínku řádku, se nekontroluje (U12).
 */
class AccountingRuleDocument extends Document
{
    public const string TABLE = 'economy_accounting_rules';

    /** Stavy, ve kterých pravidlo platí (U9): Koncept, V pořádku, V opravě. */
    public const array LIVING_STATES = [10, 40, 80];

    private const int STATE_DELETED = 90;

    private const int LEVEL_SYNTHETIC = 3;

    private const int LEVEL_ANALYTIC = 4;

    public function validate(array &$data): ValidationResult
    {
        $result = new ValidationResult();

        // Uložení může být částečné (změna stavu) — co payload nenese, drží
        // uložený řádek.
        $id = (int) ($data['id'] ?? 0);
        $current = $id > 0 ? $this->loadCurrent($id) : null;

        $conditions = $this->conditions();
        $this->normalizeEmpty($data, $conditions);
        $effective = array_merge($current ?? [], $data);

        if ($current !== null && !$this->needsValidation($effective, $current, $conditions)) {
            return $result;
        }

        $synthetic = $this->validateSynthetic($effective, $result);
        $this->validateAccount($effective, $synthetic, $result);
        $this->validateConditions($effective, $conditions, $result);

        $from = self::date($effective['valid_from'] ?? null);
        $to = self::date($effective['valid_to'] ?? null);
        if ($from !== null && $to !== null && $from > $to) {
            $result->addError('valid_to', 'Platnost do je dřív než platnost od', 'invalid_range');
        }

        $state = (int) ($effective['docState'] ?? 10);
        if ($result->isValid() && in_array($state, self::LIVING_STATES, true)) {
            $duplicate = $this->findDuplicate($effective, $conditions, $id);
            if ($duplicate !== null) {
                $result->addError(
                    ValidationError::FIELD_FORM,
                    'Stejné pravidlo už existuje: ' . $this->describe($duplicate),
                    'duplicate_rule',
                );
            }
        }

        return $result;
    }

    /**
     * Uložení existujícího pravidla se validuje (U19), když mění data
     * pravidla, nebo vrací pravidlo z archivu či koše do živého stavu. Jiný
     * přechod stavu (mezi živými stavy, do archivu, do koše) se nevaliduje —
     * pravidlo s archivovaným cílem nebo vyřazenou hodnotou podmínky tak jde
     * opravit, archivovat i smazat.
     *
     * Přechod se pozná podle hodnot, ne podle tvaru payloadu: přechod přes
     * dokument předá celý uložený záznam, volání z kódu může změnit stav
     * i data najednou.
     *
     * @param array<string, mixed> $effective
     * @param array<string, mixed> $current
     * @param array<string, array<string, mixed>> $conditions
     */
    private function needsValidation(array $effective, array $current, array $conditions): bool
    {
        $oldState = (int) ($current['docState'] ?? 10);
        $newState = (int) ($effective['docState'] ?? 10);
        if ($oldState === $newState) {
            return true;
        }
        if (!in_array($oldState, self::LIVING_STATES, true) && in_array($newState, self::LIVING_STATES, true)) {
            return true;
        }
        return !$this->sameRuleValues($effective, $current, $conditions);
    }

    /**
     * Syntetika, účet, hodnoty podmínek a platnost se shodují s uloženými —
     * po normalizaci prázdných hodnot, data jako 'Y-m-d'.
     *
     * @param array<string, mixed> $effective
     * @param array<string, mixed> $current
     * @param array<string, array<string, mixed>> $conditions
     */
    private function sameRuleValues(array $effective, array $current, array $conditions): bool
    {
        $this->normalizeEmpty($current, $conditions);
        if (trim((string) ($effective['synthetic'] ?? '')) !== (string) ($current['synthetic'] ?? '')) {
            return false;
        }
        $columns = ['account'];
        foreach ($conditions as $condition) {
            $columns[] = (string) $condition['ruleColumn'];
        }
        foreach ($columns as $column) {
            if (self::conditionValue($effective[$column] ?? null) !== self::conditionValue($current[$column] ?? null)) {
                return false;
            }
        }
        foreach (['valid_from', 'valid_to'] as $column) {
            if (self::date($effective[$column] ?? null) !== self::date($current[$column] ?? null)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Prázdný řetězec a nula v podmínkách a platnosti = NULL — „libovolná
     * hodnota“ má jediný tvar, aby kontrola duplicity porovnávala shodně.
     *
     * @param array<string, mixed> $data
     * @param array<string, array<string, mixed>> $conditions
     */
    private function normalizeEmpty(array &$data, array $conditions): void
    {
        $columns = ['account', 'valid_from', 'valid_to', 'note'];
        foreach ($conditions as $condition) {
            $columns[] = (string) $condition['ruleColumn'];
        }
        foreach ($columns as $column) {
            if (!array_key_exists($column, $data)) {
                continue;
            }
            $value = $data[$column];
            if (is_string($value)) {
                $value = trim($value);
                $data[$column] = $value;
            }
            if ($value === '' || ($value === 0 && $column !== 'note') || ($value === '0' && $column !== 'note')) {
                $data[$column] = null;
            }
        }
        if (array_key_exists('synthetic', $data)) {
            $data['synthetic'] = trim((string) ($data['synthetic'] ?? ''));
        }
    }

    /**
     * @param array<string, mixed> $rule
     * @return ?array<string, mixed> řádek syntetiky, null = chyba
     */
    private function validateSynthetic(array $rule, ValidationResult $result): ?array
    {
        $synthetic = (string) ($rule['synthetic'] ?? '');
        if ($synthetic === '') {
            $result->addError('synthetic', 'Syntetický účet je povinný', 'required');
            return null;
        }
        $account = $this->loadAccountByNumber($synthetic);
        if ($account === null
            || (int) ($account['account_level'] ?? 0) !== self::LEVEL_SYNTHETIC
            || (int) ($account['docState'] ?? 0) === self::STATE_DELETED
        ) {
            $result->addError(
                'synthetic',
                "Syntetický účet {$synthetic} v účtovém rozvrhu není",
                'synthetic_not_found',
            );
            return null;
        }
        return $account;
    }

    /**
     * @param array<string, mixed> $rule
     * @param ?array<string, mixed> $synthetic
     */
    private function validateAccount(array $rule, ?array $synthetic, ValidationResult $result): void
    {
        $accountId = (int) ($rule['account'] ?? 0);
        if ($accountId === 0) {
            $result->addError('account', 'Účet je povinný', 'required');
            return;
        }
        $account = $this->loadAccount($accountId);
        if ($account === null
            || (int) ($account['account_level'] ?? 0) !== self::LEVEL_ANALYTIC
            || !in_array((int) ($account['docState'] ?? 0), self::LIVING_STATES, true)
        ) {
            $result->addError('account', 'Účet musí být aktivní analytický účet rozvrhu', 'account_invalid');
            return;
        }
        if ($synthetic !== null && self::kind($account) !== self::kind($synthetic)) {
            $result->addError(
                'account',
                sprintf(
                    'Účet %s má jinou povahu než syntetický účet %s',
                    (string) $account['number'],
                    (string) $synthetic['number'],
                ),
                'account_kind_mismatch',
            );
        }
    }

    /**
     * @param array<string, mixed> $rule
     * @param array<string, array<string, mixed>> $conditions
     */
    private function validateConditions(array $rule, array $conditions, ValidationResult $result): void
    {
        foreach ($conditions as $condition) {
            $column = (string) $condition['ruleColumn'];
            $value = $rule[$column] ?? null;
            if ($value === null) {
                continue;
            }
            $exists = isset($condition['table'])
                ? $this->recordExists((string) $condition['table'], (int) $value)
                : $this->cfgItemHasKey((string) $condition['cfgItem'], (string) $value);
            if (!$exists) {
                $result->addError($column, 'Neznámá hodnota podmínky', 'condition_value_invalid');
            }
        }
    }

    /**
     * Jiné živé pravidlo téže syntetiky se stejnými hodnotami všech podmínek
     * a překrývající se platností (D4).
     *
     * @param array<string, mixed> $rule
     * @param array<string, array<string, mixed>> $conditions
     * @return ?array<string, mixed>
     */
    private function findDuplicate(array $rule, array $conditions, int $ownId): ?array
    {
        foreach ($this->livingRules((string) $rule['synthetic'], $ownId) as $other) {
            $same = true;
            foreach ($conditions as $condition) {
                $column = (string) $condition['ruleColumn'];
                if (self::conditionValue($rule[$column] ?? null) !== self::conditionValue($other[$column] ?? null)) {
                    $same = false;
                    break;
                }
            }
            if ($same && self::overlaps(
                self::date($rule['valid_from'] ?? null),
                self::date($rule['valid_to'] ?? null),
                self::date($other['valid_from'] ?? null),
                self::date($other['valid_to'] ?? null),
            )) {
                return $other;
            }
        }
        return null;
    }

    /** Hodnota podmínky pro porovnání — prázdná = null, jinak řetězec. */
    private static function conditionValue(mixed $value): ?string
    {
        if ($value === null || $value === '' || $value === 0 || $value === '0') {
            return null;
        }
        return (string) $value;
    }

    /** Dva intervaly platnosti (null = bez omezení) mají společný den. */
    public static function overlaps(?string $fromA, ?string $toA, ?string $fromB, ?string $toB): bool
    {
        return ($fromA === null || $toB === null || $fromA <= $toB)
            && ($fromB === null || $toA === null || $fromB <= $toA);
    }

    /** Datum jako 'Y-m-d' — DB date, DateTime i řetězec z formuláře. */
    private static function date(mixed $value): ?string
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

    /** @return array<string, array<string, mixed>> */
    protected function conditions(): array
    {
        $conditions = $this->config?->cfgItem(ConfigCompiler::ACCOUNTING_RULE_CONDITIONS_ITEM);
        return is_array($conditions) ? $conditions : [];
    }

    protected function cfgItemHasKey(string $cfgItem, string $key): bool
    {
        $items = $this->config?->cfgItem($cfgItem);
        // Bez konfigurace (unit test bez seamu) se hodnota nehlídá.
        return !is_array($items) || is_array($items[$key] ?? null);
    }

    /** @return ?array<string, mixed> */
    protected function loadCurrent(int $id): ?array
    {
        if ($this->db === null) {
            return null;
        }
        $row = $this->db->fetch('SELECT * FROM %n WHERE [id] = %i', self::TABLE, $id);
        return $row !== null ? $row->toArray() : null;
    }

    /** @return ?array<string, mixed> */
    protected function loadAccountByNumber(string $number): ?array
    {
        if ($this->db === null) {
            return null;
        }
        $row = $this->db->fetch(
            'SELECT [id], [number], [account_level], [account_kind], [docState]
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
            'SELECT [id], [number], [account_level], [account_kind], [docState]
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

    /**
     * Živá pravidla téže syntetiky kromě ukládaného.
     *
     * @return list<array<string, mixed>>
     */
    protected function livingRules(string $synthetic, int $exceptId): array
    {
        if ($this->db === null) {
            return [];
        }
        return array_map(
            static fn ($row) => $row->toArray(),
            $this->db->fetchAll(
                'SELECT * FROM %n WHERE [synthetic] = %s AND [docState] IN %in AND [id] <> %i',
                self::TABLE,
                $synthetic,
                self::LIVING_STATES,
                $exceptId,
            ),
        );
    }

    /** @param array<string, mixed> $rule */
    protected function describe(array $rule): string
    {
        $description = RuleDescription::fromConfig($this->config, 'cs');
        return $this->db !== null
            ? $description->describe($rule, $this->db)
            : $description->compose($rule, new RuleLabels());
    }
}
