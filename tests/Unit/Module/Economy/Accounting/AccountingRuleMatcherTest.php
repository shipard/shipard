<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Economy\Accounting;

use PHPUnit\Framework\TestCase;
use Shipard\Module\Economy\Accounting\AccountingRuleContext;
use Shipard\Module\Economy\Accounting\AccountingRuleMatcher;
use Shipard\Module\Economy\Accounting\AccountingRuleSet;

/**
 * Výběr pravidla účtování (#197 D4, D5, D6, U11, U12, U13): každá podmínka,
 * přednost, platnost, stavy a řádek z hlavičky proti podmínce řádku.
 */
class AccountingRuleMatcherTest extends TestCase
{
    /** Podmínky jádra v pořadí U11 (tvar cfgItemu). */
    public const CONDITIONS = [
        'item'      => ['ruleColumn' => 'item', 'source' => 'row.item', 'priority' => 70],
        'itemKind'  => ['ruleColumn' => 'item_kind', 'source' => 'item.item_kind', 'priority' => 60],
        'operation' => ['ruleColumn' => 'operation', 'source' => 'row.operation', 'priority' => 50],
        'docKind'   => ['ruleColumn' => 'doc_kind', 'source' => 'head.doc_kind', 'priority' => 40],
        'partner'   => ['ruleColumn' => 'partner', 'source' => 'line.partner', 'priority' => 30],
        'docType'   => ['ruleColumn' => 'doc_type', 'source' => 'head.doc_type', 'priority' => 20],
        'currency'  => ['ruleColumn' => 'currency', 'source' => 'head.doc_currency', 'priority' => 10],
    ];

    private const HEAD = ['doc_type' => 'invno', 'doc_kind' => '11', 'doc_currency' => 'czk'];

    private const ROW = ['id' => 1, 'item' => '42', 'operation' => 'sale.services'];

    private const ITEM = ['id' => 42, 'item_kind' => '5'];

    private static function rowContext(?int $partner = 33): AccountingRuleContext
    {
        return new AccountingRuleContext(self::ROW, self::HEAD, self::ITEM, $partner);
    }

    private static function headContext(?int $partner = 33): AccountingRuleContext
    {
        return new AccountingRuleContext(null, self::HEAD, null, $partner);
    }

    /** @return array<string, mixed> */
    private static function rule(int $id, array $conditions = [], array $extra = []): array
    {
        return array_merge(['id' => $id, 'synthetic' => '602', 'account' => 100 + $id, 'docState' => 40], $conditions, $extra);
    }

    private function select(array $rules, AccountingRuleContext $context, string $date = '2026-06-15'): ?int
    {
        $rule = (new AccountingRuleMatcher(self::CONDITIONS))->select($rules, $context, $date);
        return $rule === null ? null : (int) $rule['id'];
    }

    public function testEachConditionMatchesItsSource(): void
    {
        foreach ([
            'item'      => ['item' => 42],
            'itemKind'  => ['item_kind' => 5],
            'operation' => ['operation' => 'sale.services'],
            'docKind'   => ['doc_kind' => 11],
            'partner'   => ['partner' => 33],
            'docType'   => ['doc_type' => 'invno'],
            'currency'  => ['currency' => 'czk'],
        ] as $label => $conditions) {
            $this->assertSame(1, $this->select([self::rule(1, $conditions)], self::rowContext()), $label);
        }
    }

    public function testEachConditionRejectsOtherValue(): void
    {
        foreach ([
            'item'      => ['item' => 43],
            'itemKind'  => ['item_kind' => 6],
            'operation' => ['operation' => 'sale.goods'],
            'docKind'   => ['doc_kind' => 12],
            'partner'   => ['partner' => 34],
            'docType'   => ['doc_type' => 'invni'],
            'currency'  => ['currency' => 'eur'],
        ] as $label => $conditions) {
            $this->assertNull($this->select([self::rule(1, $conditions)], self::rowContext()), $label);
        }
    }

    public function testRuleWithoutConditionsMatchesAnyLine(): void
    {
        $this->assertSame(1, $this->select([self::rule(1)], self::rowContext()));
        $this->assertSame(1, $this->select([self::rule(1)], self::headContext(null)));
    }

    public function testRuleWithoutConditionsOnlyWhereDefaultApplies(): void
    {
        $matcher = new AccountingRuleMatcher(self::CONDITIONS);
        $default = self::rule(1);
        $conditional = self::rule(2, ['currency' => 'czk']);

        $this->assertNull($matcher->select([$default], self::rowContext(), '2026-06-15', defaultApplies: false));
        $this->assertSame(2, (int) $matcher->select([$default, $conditional], self::rowContext(), '2026-06-15', defaultApplies: false)['id']);
        $this->assertSame(1, (int) $matcher->select([$default], self::rowContext(), '2026-06-15')['id']);

        $set = AccountingRuleSet::fromRows([$default], self::CONDITIONS);
        $this->assertNull($set->select('602', self::rowContext(), '2026-06-15', defaultApplies: false));
    }

    public function testHeadLineNeverMatchesRowCondition(): void
    {
        foreach ([['item' => 42], ['item_kind' => 5], ['operation' => 'sale.services']] as $conditions) {
            $this->assertNull($this->select([self::rule(1, $conditions)], self::headContext()));
        }
        $this->assertSame(1, $this->select([self::rule(1, ['doc_kind' => 11, 'partner' => 33])], self::headContext()));
    }

    public function testRowWithoutItemDoesNotMatchItemKind(): void
    {
        $context = new AccountingRuleContext(['id' => 1, 'item' => null, 'operation' => 'sale.services'], self::HEAD, null, 33);
        $this->assertNull($this->select([self::rule(1, ['item_kind' => 5])], $context));
    }

    public function testLinePartnerIsThePersonOfTheJournalLine(): void
    {
        $this->assertNull($this->select([self::rule(1, ['partner' => 33])], self::headContext(null)));
        $this->assertSame(1, $this->select([self::rule(1, ['partner' => 33])], self::headContext(33)));
    }

    public function testMostSpecificRuleWinsInPrecedenceOrder(): void
    {
        $default = self::rule(1);
        $currency = self::rule(2, ['currency' => 'czk']);
        $docTypeAndCurrency = self::rule(3, ['doc_type' => 'invno', 'currency' => 'czk']);
        $partner = self::rule(4, ['partner' => 33]);
        $docKind = self::rule(5, ['doc_kind' => 11]);
        $operation = self::rule(6, ['operation' => 'sale.services']);
        $itemKind = self::rule(7, ['item_kind' => 5]);
        $itemKindAndCurrency = self::rule(8, ['item_kind' => 5, 'currency' => 'czk']);
        $item = self::rule(9, ['item' => 42]);

        $chain = [$default, $currency, $docTypeAndCurrency, $partner, $docKind, $operation, $itemKind, $itemKindAndCurrency, $item];
        // Každé další pravidlo v řetězu přebije všechna předchozí — nezávisle na pořadí v seznamu.
        for ($i = 1; $i <= count($chain); $i++) {
            $subset = array_slice($chain, 0, $i);
            $expected = (int) $subset[$i - 1]['id'];
            $this->assertSame($expected, $this->select($subset, self::rowContext()), "do #{$expected}");
            $this->assertSame($expected, $this->select(array_reverse($subset), self::rowContext()), "obráceně do #{$expected}");
        }
    }

    public function testHigherConditionBeatsMoreLowerConditions(): void
    {
        // Druh dokladu (40) přebije osobu + typ dokladu + měnu (30, 20, 10).
        $rules = [
            self::rule(1, ['partner' => 33, 'doc_type' => 'invno', 'currency' => 'czk']),
            self::rule(2, ['doc_kind' => 11]),
        ];
        $this->assertSame(2, $this->select($rules, self::rowContext()));
    }

    public function testValidityByAccountingDate(): void
    {
        $rule = self::rule(1, [], ['valid_from' => '2026-01-01', 'valid_to' => '2026-06-30']);
        $this->assertSame(1, $this->select([$rule], self::rowContext(), '2026-01-01'));
        $this->assertSame(1, $this->select([$rule], self::rowContext(), '2026-06-30'));
        $this->assertNull($this->select([$rule], self::rowContext(), '2025-12-31'));
        $this->assertNull($this->select([$rule], self::rowContext(), '2026-07-01'));

        // Neplatné specifické pravidlo nepřebije platné obecné.
        $rules = [self::rule(1), self::rule(2, ['item_kind' => 5], ['valid_to' => new \DateTimeImmutable('2026-03-31')])];
        $this->assertSame(1, $this->select($rules, self::rowContext(), '2026-06-15'));
        $this->assertSame(2, $this->select($rules, self::rowContext(), '2026-03-31'));
    }

    public function testOnlyLivingStatesApply(): void
    {
        foreach ([10 => 1, 40 => 1, 80 => 1, 70 => null, 90 => null] as $state => $expected) {
            $this->assertSame($expected, $this->select([self::rule(1, [], ['docState' => $state])], self::rowContext()), "stav {$state}");
        }
    }

    public function testTieIsResolvedByLowerId(): void
    {
        $this->assertSame(3, $this->select([self::rule(5, ['currency' => 'czk']), self::rule(3, ['currency' => 'czk'])], self::rowContext()));
    }

    public function testRuleSetSelectsBySyntheticAndListsItemColumns(): void
    {
        $set = AccountingRuleSet::fromRows([
            self::rule(1, ['item_kind' => 5]),
            self::rule(2, [], ['synthetic' => '311']),
        ], self::CONDITIONS);

        $this->assertSame(1, (int) $set->select('602', self::rowContext(), '2026-06-15')['id']);
        $this->assertSame(2, (int) $set->select('311', self::headContext(), '2026-06-15')['id']);
        $this->assertNull($set->select('604', self::rowContext(), '2026-06-15'));
        $this->assertSame(['item_kind'], $set->itemColumns());

        $this->assertSame([], AccountingRuleSet::fromRows([self::rule(1, ['doc_kind' => 11])], self::CONDITIONS)->itemColumns());
        $this->assertTrue(AccountingRuleSet::empty()->isEmpty());
    }
}
