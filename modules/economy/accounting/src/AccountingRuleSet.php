<?php

declare(strict_types=1);

namespace Shipard\Module\Economy\Accounting;

use Shipard\Core\Config\ConfigCompiler;
use Shipard\Core\Config\ConfigRuntime;

/**
 * Pravidla účtování pro jeden běh enginu (#197 U9, U14) — živá pravidla
 * (Koncept, V pořádku, V opravě) načtená jedním dotazem i s cílovým účtem,
 * rozdělená podle syntetiky, a podmínky z cfgItemu
 * `economy.accounting.ruleConditions`. Výběr dělá {@see AccountingRuleMatcher}.
 *
 * Cílový účet nese pravidlo v aliasech `_account_number`, `_account_state`,
 * `_account_valid_from`, `_account_valid_to` (LEFT JOIN — smazaný řádek
 * účtu dá prázdné číslo); platnost účtu k datu posuzuje engine.
 */
final class AccountingRuleSet
{
    /**
     * @param array<string, list<array<string, mixed>>> $bySynthetic
     * @param array<string, array<string, mixed>> $conditions
     */
    private function __construct(
        private readonly array $bySynthetic,
        private readonly array $conditions,
    ) {}

    public static function empty(): self
    {
        return new self([], []);
    }

    /**
     * @param list<array<string, mixed>> $rules řádky pravidel (s aliasy cílového účtu)
     * @param array<string, array<string, mixed>> $conditions cfgItem podmínek
     */
    public static function fromRows(array $rules, array $conditions): self
    {
        $bySynthetic = [];
        foreach ($rules as $rule) {
            $bySynthetic[(string) $rule['synthetic']][] = $rule;
        }
        return new self($bySynthetic, $conditions);
    }

    public static function load(\Dibi\Connection $db, ?ConfigRuntime $config): self
    {
        $conditions = $config?->cfgItem(ConfigCompiler::ACCOUNTING_RULE_CONDITIONS_ITEM);
        $conditions = is_array($conditions) ? $conditions : [];
        if ($conditions === []) {
            // Konfigurace bez podmínek (zdroj dat před ds-upgrade) — pravidla
            // by nešla vyhodnotit, engine účtuje maskou.
            return self::empty();
        }
        $rows = $db->fetchAll(
            'SELECT r.*, a.[number] AS [_account_number], a.[docState] AS [_account_state],
                    a.[valid_from] AS [_account_valid_from], a.[valid_to] AS [_account_valid_to]
             FROM %n r
             LEFT JOIN [economy_accounting_accounts] a ON a.[id] = r.[account]
             WHERE r.[docState] IN %in
             ORDER BY r.[id]',
            AccountingRuleDocument::TABLE,
            AccountingRuleDocument::LIVING_STATES,
        );
        return self::fromRows(array_map(static fn ($row) => $row->toArray(), $rows), $conditions);
    }

    public function isEmpty(): bool
    {
        return $this->bySynthetic === [];
    }

    /**
     * Nejkonkrétnější platné pravidlo syntetiky pro řádek deníku, null =
     * žádné (účtuje se maskou). `$defaultApplies` = false vyřadí pravidlo
     * bez podmínek (U26, {@see AccountingRuleMatcher}).
     *
     * @return array<string, mixed>|null
     */
    public function select(
        string $synthetic,
        AccountingRuleContext $context,
        string $accountingDate,
        bool $defaultApplies = true,
    ): ?array {
        $rules = $this->bySynthetic[$synthetic] ?? [];
        if ($rules === []) {
            return null;
        }
        return (new AccountingRuleMatcher($this->conditions))
            ->select($rules, $context, $accountingDate, $defaultApplies);
    }

    /**
     * Sloupce položky, které čtou podmínky se zdrojem `item.` — engine je
     * načte jednou za běh, jen když nějaké pravidlo takovou podmínku má.
     *
     * @return list<string>
     */
    public function itemColumns(): array
    {
        $columns = [];
        foreach ($this->conditions as $condition) {
            $source = (string) ($condition['source'] ?? '');
            if (!str_starts_with($source, 'item.')) {
                continue;
            }
            $column = substr($source, 5);
            foreach ($this->bySynthetic as $rules) {
                foreach ($rules as $rule) {
                    $value = $rule[(string) $condition['ruleColumn']] ?? null;
                    if ($value !== null && $value !== '') {
                        $columns[$column] = true;
                        continue 3;
                    }
                }
            }
        }
        return array_keys($columns);
    }
}
