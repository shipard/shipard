<?php

declare(strict_types=1);

namespace Shipard\Module\Economy\Accounting;

/**
 * Výběr pravidla účtování pro řádek deníku (#197 D4, D6, U11) — čistá
 * funkce bez databáze.
 *
 * Pravidlo **odpovídá**, když je v živém stavu, platí k účetnímu datu
 * a každá jeho vyplněná podmínka se rovná hodnotě zdroje (volné porovnání
 * jako {@see RuleQuery} — DB vrací řetězce). Podmínka, kterou řádek deníku
 * splnit nemůže (podmínka řádku u řádku z hlavičky, U12), neodpovídá nikdy.
 * Podmínka, kterou pravidlo nemá vyplněnou, platí pro libovolnou hodnotu.
 *
 * Z odpovídajících vyhrává nejkonkrétnější: porovnají se sestupně seřazené
 * priority vyplněných podmínek lexikograficky — vyšší priorita vyhrává, při
 * shodě rozhoduje další, při shodném začátku vyhrává delší seznam. Pravidlo
 * bez podmínek (výchozí účet syntetiky, D5) tak prohraje s každým jiným.
 *
 * Pravidlo bez podmínek se uplatní jen tam, kde by engine jinak vzal první
 * analytiku holé syntetiky (U26): první maska řetězu je přímo syntetika.
 * U delší masky (3149) a přesného účtu (261100) ho volající vypne
 * parametrem `$defaultApplies` — pravidla s podmínkami platí dál.
 * Shodu seznamů vylučuje validace (D4); kdyby přesto nastala, rozhodne nižší
 * id, ať je výsledek stálý.
 */
final class AccountingRuleMatcher
{
    /**
     * @param array<string, array<string, mixed>> $conditions cfgItem
     *        `economy.accounting.ruleConditions` (klíč id; `ruleColumn`,
     *        `source`, `priority`)
     */
    public function __construct(
        private readonly array $conditions,
    ) {}

    /**
     * @param list<array<string, mixed>> $rules pravidla jedné syntetiky
     * @param bool $defaultApplies false = pravidlo bez podmínek se nevybere
     *        (první maska řetězu není holá syntetika, U26)
     * @return array<string, mixed>|null vítězné pravidlo
     */
    public function select(
        array $rules,
        AccountingRuleContext $context,
        string $accountingDate,
        bool $defaultApplies = true,
    ): ?array {
        $best = null;
        $bestKey = null;
        foreach ($rules as $rule) {
            $key = $this->matchKey($rule, $context, $accountingDate);
            if ($key === null || ($key === [] && !$defaultApplies)) {
                continue;
            }
            if ($best === null || self::compare($key, $bestKey) > 0
                || (self::compare($key, $bestKey) === 0 && (int) $rule['id'] < (int) $best['id'])
            ) {
                $best = $rule;
                $bestKey = $key;
            }
        }
        return $best;
    }

    /**
     * Seznam priorit vyplněných podmínek sestupně, null = pravidlo neodpovídá.
     *
     * @param array<string, mixed> $rule
     * @return list<int>|null
     */
    public function matchKey(array $rule, AccountingRuleContext $context, string $accountingDate): ?array
    {
        if (!in_array((int) ($rule['docState'] ?? 0), AccountingRuleDocument::LIVING_STATES, true)) {
            return null;
        }
        if (!self::validAt($rule['valid_from'] ?? null, $rule['valid_to'] ?? null, $accountingDate)) {
            return null;
        }
        $priorities = [];
        foreach ($this->conditions as $condition) {
            $expected = $rule[(string) $condition['ruleColumn']] ?? null;
            if ($expected === null || $expected === '') {
                continue;
            }
            $actual = $context->value((string) $condition['source']);
            if (!$actual['applicable'] || $actual['value'] === null || $actual['value'] === ''
                || $actual['value'] != $expected
            ) {
                return null;
            }
            $priorities[] = (int) $condition['priority'];
        }
        rsort($priorities);
        return $priorities;
    }

    /** Interval platnosti (null = bez omezení) obsahuje datum `Y-m-d`. */
    public static function validAt(mixed $from, mixed $to, string $date): bool
    {
        $from = self::date($from);
        $to = self::date($to);
        return ($from === null || $from <= $date) && ($to === null || $to >= $date);
    }

    /**
     * @param list<int> $a
     * @param list<int>|null $b
     */
    private static function compare(array $a, ?array $b): int
    {
        if ($b === null) {
            return 1;
        }
        $count = min(count($a), count($b));
        for ($i = 0; $i < $count; $i++) {
            if ($a[$i] !== $b[$i]) {
                return $a[$i] <=> $b[$i];
            }
        }
        return count($a) <=> count($b);
    }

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
}
