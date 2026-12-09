<?php

declare(strict_types=1);

namespace Shipard\Core\Accounting;

use Shipard\Core\Config\ConfigCompiler;
use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Database\RecordPattern;
use Shipard\Core\I18n\CatalogText;
use Shipard\Core\I18n\DisplayDate;

/**
 * Věta pravidla účtování (#197 U16) — jediné místo, kde se pravidlo
 * popisuje slovy: „Místo 602 → 602006 Ubytování, když druh položky =
 * Ubytování a měna = EUR“, pravidlo bez podmínek „Výchozí účet pro 602 →
 * 602099“, platnost jako přípona. Čte ji viewer a formulář pravidel,
 * detail řádku deníku i záložka Zaúčtování dokladu.
 *
 * Žije v jádře, protože Zaúčtování skládá `docs.core`, na kterém účetnictví
 * závisí — ne naopak. Podmínky a jejich pořadí bere z cfgItemu
 * `economy.accounting.ruleConditions` (U10), texty z katalogu
 * `economy.accounting.viewerDetailLabels` (sekce `texts`).
 *
 * {@see self::compose()} je čistá funkce nad popisky z {@see RuleLabels};
 * {@see self::describeAll()} popisky dohledá dávkou (jeden dotaz na tabulku).
 */
final class RuleDescription
{
    public const string TEXTS_ITEM = 'economy.accounting.viewerDetailLabels';

    public const string RULES_TABLE = 'economy_accounting_rules';

    public const string ACCOUNTS_TABLE = 'economy_accounting_accounts';

    /**
     * @param array<string, array<string, mixed>> $conditions cfgItem podmínek (klíč id, pořadí = přednost)
     * @param mixed $texts sekce `texts` katalogu; cokoli jiného než pole = anglicky
     * @param \Closure(string): mixed $cfgItem čtení cfgItemu nabídky hodnot podmínky
     */
    public function __construct(
        private readonly array $conditions,
        private readonly mixed $texts,
        private readonly string $language,
        private readonly \Closure $cfgItem,
    ) {}

    public static function fromConfig(?ConfigRuntime $config, string $language): self
    {
        $conditions = $config?->cfgItem(ConfigCompiler::ACCOUNTING_RULE_CONDITIONS_ITEM);
        $catalog = $config?->cfgItem(self::TEXTS_ITEM);
        return new self(
            is_array($conditions) ? $conditions : [],
            is_array($catalog) ? ($catalog['texts'] ?? null) : null,
            $language,
            static fn (string $id): mixed => $config?->cfgItem($id),
        );
    }

    /**
     * Podmínky pravidel v pořadí přednosti (U11) — klíč id podmínky.
     *
     * @return array<string, array<string, mixed>>
     */
    public function conditions(): array
    {
        return $this->conditions;
    }

    /**
     * Věty pravidel s popisky dohledanými jedním dotazem na tabulku.
     *
     * @param list<array<string, mixed>> $rules řádky `economy_accounting_rules`
     * @return array<int, string> id pravidla → věta
     */
    public function describeAll(array $rules, \Dibi\Connection $db): array
    {
        $labels = $this->loadLabels($rules, $db);
        $out = [];
        foreach ($rules as $rule) {
            $out[(int) ($rule['id'] ?? 0)] = $this->compose($rule, $labels);
        }
        return $out;
    }

    /**
     * Věty pravidel podle id — řádek deníku nese jen id pravidla
     * (`account_rule`). Pravidlo, které už neexistuje, ve výsledku chybí.
     *
     * @param list<int|string|null> $ruleIds
     * @return array<int, string> id pravidla → věta
     */
    public function describeIds(array $ruleIds, \Dibi\Connection $db): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ruleIds), static fn (int $id): bool => $id > 0)));
        if ($ids === []) {
            return [];
        }
        $rules = array_map(
            static fn ($row): array => $row->toArray(),
            $db->fetchAll('SELECT * FROM %n WHERE [id] IN %in', self::RULES_TABLE, $ids),
        );
        return $this->describeAll($rules, $db);
    }

    /** @param array<string, mixed> $rule */
    public function describe(array $rule, \Dibi\Connection $db): string
    {
        return $this->compose($rule, $this->loadLabels([$rule], $db));
    }

    /**
     * Věta pravidla nad hotovými popisky — bez databáze.
     *
     * @param array<string, mixed> $rule
     */
    public function compose(array $rule, RuleLabels $labels): string
    {
        $synthetic = trim((string) ($rule['synthetic'] ?? ''));
        $accountId = (int) ($rule['account'] ?? 0);
        $account = $accountId > 0
            ? ($labels->accounts[$accountId] ?? '#' . $accountId)
            : $this->text('ruleNoAccount', '(no account)');

        $parts = [];
        foreach ($this->conditions as $id => $condition) {
            $value = $rule[(string) $condition['ruleColumn']] ?? null;
            if ($value === null || $value === '' || (isset($condition['table']) && (int) $value === 0)) {
                continue;
            }
            $label = $labels->values[$id][(string) $value] ?? (isset($condition['table']) ? '#' . $value : (string) $value);
            $parts[] = self::lowerFirst((string) ($condition['name'] ?? $id)) . ' = ' . $label;
        }

        $sentence = $parts === []
            ? $this->text('ruleDefault', 'Default account for {synthetic} → {account}', [
                'synthetic' => $synthetic,
                'account'   => $account,
            ])
            : $this->text('ruleSentence', 'Instead of {synthetic} → {account}, when {conditions}', [
                'synthetic'  => $synthetic,
                'account'    => $account,
                'conditions' => implode($this->text('ruleConditionAnd', ' and '), $parts),
            ]);

        $validity = $this->validity($rule['valid_from'] ?? null, $rule['valid_to'] ?? null);
        return $validity === null ? $sentence : $sentence . ' (' . $validity . ')';
    }

    /**
     * Platnost pravidla slovy, null = bez omezení.
     */
    public function validity(mixed $from, mixed $to): ?string
    {
        $fromText = DisplayDate::date($from, $this->language);
        $toText = DisplayDate::date($to, $this->language);
        return match (true) {
            $fromText !== null && $toText !== null => $this->text('ruleValidFromTo', 'valid {from} – {to}', ['from' => $fromText, 'to' => $toText]),
            $fromText !== null => $this->text('ruleValidFrom', 'valid from {from}', ['from' => $fromText]),
            $toText !== null   => $this->text('ruleValidTo', 'valid until {to}', ['to' => $toText]),
            default            => null,
        };
    }

    /**
     * Popisky účtů a hodnot podmínek pro dávku pravidel.
     *
     * @param list<array<string, mixed>> $rules
     */
    public function loadLabels(array $rules, \Dibi\Connection $db): RuleLabels
    {
        $accounts = [];
        $accountIds = [];
        foreach ($rules as $rule) {
            $id = (int) ($rule['account'] ?? 0);
            if ($id > 0) {
                $accountIds[$id] = true;
            }
        }
        if ($accountIds !== []) {
            foreach ($db->fetchAll(
                'SELECT [id], [number], [name] FROM %n WHERE [id] IN %in',
                self::ACCOUNTS_TABLE,
                array_keys($accountIds),
            ) as $row) {
                $accounts[(int) $row['id']] = trim($row['number'] . ' ' . $row['name']);
            }
        }

        $values = [];
        foreach ($this->conditions as $id => $condition) {
            $column = (string) $condition['ruleColumn'];
            $used = [];
            foreach ($rules as $rule) {
                $value = $rule[$column] ?? null;
                if ($value !== null && $value !== '') {
                    $used[(string) $value] = true;
                }
            }
            if ($used === []) {
                continue;
            }
            $values[$id] = isset($condition['table'])
                ? $this->tableLabels($condition, array_keys($used), $db)
                : $this->cfgItemLabels($condition, array_keys($used));
        }

        return new RuleLabels($accounts, $values);
    }

    /**
     * @param array<string, mixed> $condition
     * @param list<string|int> $values
     * @return array<string, string>
     */
    private function tableLabels(array $condition, array $values, \Dibi\Connection $db): array
    {
        $ids = array_values(array_filter(array_map('intval', $values), static fn (int $id): bool => $id > 0));
        if ($ids === []) {
            return [];
        }
        $pattern = isset($condition['displayPattern']) && is_string($condition['displayPattern'])
            ? new RecordPattern($condition['displayPattern'])
            : null;
        $columns = array_values(array_unique(['id', ...($pattern?->columns() ?? [])]));
        $labels = [];
        foreach ($db->fetchAll(
            'SELECT %n FROM %n WHERE [id] IN %in',
            $columns,
            (string) $condition['table'],
            $ids,
        ) as $row) {
            $record = [];
            foreach ($columns as $column) {
                $record[$column] = $row[$column] ?? null;
            }
            $labels[(string) $row['id']] = $pattern?->render($record, '', $this->language) ?? '#' . $row['id'];
        }
        return $labels;
    }

    /**
     * @param array<string, mixed> $condition
     * @param list<string|int> $values
     * @return array<string, string>
     */
    private function cfgItemLabels(array $condition, array $values): array
    {
        $items = ($this->cfgItem)((string) $condition['cfgItem']);
        $field = (string) ($condition['labelField'] ?? 'name');
        $labels = [];
        foreach ($values as $value) {
            $entry = is_array($items) ? ($items[(string) $value] ?? null) : null;
            $label = is_array($entry) ? ($entry[$field] ?? $entry['name'] ?? null) : null;
            $labels[(string) $value] = is_string($label) && $label !== '' ? $label : (string) $value;
        }
        return $labels;
    }

    /** @param array<string, scalar> $params */
    private function text(string $key, string $fallback, array $params = []): string
    {
        return CatalogText::resolve($this->texts, $key, $fallback, $params);
    }

    private static function lowerFirst(string $text): string
    {
        return mb_strtolower(mb_substr($text, 0, 1)) . mb_substr($text, 1);
    }
}
