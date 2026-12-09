<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Core\Accounting;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Accounting\RuleDescription;
use Shipard\Core\Accounting\RuleLabels;
use Shipard\Core\Config\ConfigCompiler;
use Shipard\Tests\Fixtures\Core\Config\ConfigRuntimeFactory;

/** Věta pravidla účtování (#197 U16). */
class RuleDescriptionTest extends TestCase
{
    private const CONDITIONS = [
        'itemKind' => ['ruleColumn' => 'item_kind', 'source' => 'item.item_kind', 'priority' => 60,
                       'table' => 'economy_items_kinds', 'displayPattern' => '{name}', 'name' => 'Druh položky'],
        'docKind'  => ['ruleColumn' => 'doc_kind', 'source' => 'head.doc_kind', 'priority' => 40,
                       'table' => 'docs_core_kinds', 'displayPattern' => '{name}', 'name' => 'Druh dokladu'],
        'currency' => ['ruleColumn' => 'currency', 'source' => 'head.doc_currency', 'priority' => 10,
                       'cfgItem' => 'world.base.currencies', 'labelField' => 'alpha3', 'name' => 'Měna'],
    ];

    private const TEXTS = [
        'ruleSentence'     => ['name' => 'Místo {synthetic} → {account}, když {conditions}'],
        'ruleDefault'      => ['name' => 'Výchozí účet pro {synthetic} → {account}'],
        'ruleConditionAnd' => ['name' => ' a '],
        'ruleNoAccount'    => ['name' => '(bez účtu)'],
        'ruleValidFromTo'  => ['name' => 'platí {from} – {to}'],
        'ruleValidFrom'    => ['name' => 'platí od {from}'],
        'ruleValidTo'      => ['name' => 'platí do {to}'],
    ];

    private function description(): RuleDescription
    {
        return RuleDescription::fromConfig(ConfigRuntimeFactory::fromItems([
            ConfigCompiler::ACCOUNTING_RULE_CONDITIONS_ITEM => self::CONDITIONS,
            RuleDescription::TEXTS_ITEM => ['texts' => self::TEXTS],
            'world.base.currencies' => ['eur' => ['alpha3' => 'EUR', 'name' => 'Euro']],
        ]), 'cs');
    }

    private static function labels(): RuleLabels
    {
        return new RuleLabels(
            [2 => '602006 Ubytování', 4 => '315300 Členské příspěvky'],
            ['itemKind' => ['5' => 'Ubytování'], 'currency' => ['eur' => 'EUR'], 'docKind' => ['11' => 'Členské příspěvky']],
        );
    }

    public function testSentenceListsConditionsInPrecedenceOrder(): void
    {
        $rule = ['synthetic' => '602', 'account' => 2, 'currency' => 'eur', 'item_kind' => 5];
        $this->assertSame(
            'Místo 602 → 602006 Ubytování, když druh položky = Ubytování a měna = EUR',
            $this->description()->compose($rule, self::labels()),
        );
    }

    public function testRuleWithoutConditionsIsDefaultAccount(): void
    {
        $rule = ['synthetic' => '311', 'account' => 4, 'item_kind' => null, 'doc_kind' => 0, 'currency' => ''];
        $this->assertSame('Výchozí účet pro 311 → 315300 Členské příspěvky', $this->description()->compose($rule, self::labels()));
    }

    public function testValiditySuffix(): void
    {
        $base = ['synthetic' => '311', 'account' => 4, 'doc_kind' => 11];
        $description = $this->description();
        $this->assertSame(
            'Místo 311 → 315300 Členské příspěvky, když druh dokladu = Členské příspěvky (platí 01.01.2026 – 31.12.2026)',
            $description->compose($base + ['valid_from' => '2026-01-01', 'valid_to' => new \DateTimeImmutable('2026-12-31')], self::labels()),
        );
        $this->assertStringEndsWith('(platí od 01.01.2026)', $description->compose($base + ['valid_from' => '2026-01-01'], self::labels()));
        $this->assertStringEndsWith('(platí do 31.12.2026)', $description->compose($base + ['valid_to' => '2026-12-31'], self::labels()));
    }

    public function testMissingLabelsFallBackToValueOrId(): void
    {
        $rule = ['synthetic' => '602', 'account' => 9, 'item_kind' => 77, 'currency' => 'usd'];
        $this->assertSame(
            'Místo 602 → #9, když druh položky = #77 a měna = usd',
            $this->description()->compose($rule, new RuleLabels()),
        );
        $this->assertSame(
            'Výchozí účet pro 602 → (bez účtu)',
            $this->description()->compose(['synthetic' => '602'], new RuleLabels()),
        );
    }

    public function testWithoutCatalogFallsBackToEnglish(): void
    {
        $description = RuleDescription::fromConfig(ConfigRuntimeFactory::fromItems([
            ConfigCompiler::ACCOUNTING_RULE_CONDITIONS_ITEM => self::CONDITIONS,
        ]), 'en');
        $this->assertSame(
            'Instead of 602 → 602006 Ubytování, when druh položky = Ubytování (valid from 2026-01-01)',
            $description->compose(['synthetic' => '602', 'account' => 2, 'item_kind' => 5, 'valid_from' => '2026-01-01'], self::labels()),
        );
    }

    public function testLoadLabelsQueriesAccountsAndConditionTablesOnce(): void
    {
        $queries = [];
        $db = $this->createMock(\Dibi\Connection::class);
        $db->method('fetchAll')->willReturnCallback(function (string $sql, mixed ...$args) use (&$queries): array {
            $queries[] = [$sql, $args];
            $table = str_contains($sql, '[number]') ? $args[0] : $args[1];
            return match ($table) {
                'economy_accounting_accounts' => [new \Dibi\Row(['id' => 2, 'number' => '602006', 'name' => 'Ubytování'])],
                'economy_items_kinds'         => [new \Dibi\Row(['id' => 5, 'name' => 'Ubytování']), new \Dibi\Row(['id' => 6, 'name' => 'Pronájem'])],
                default                       => [],
            };
        });

        $sentences = $this->description()->describeAll([
            ['id' => 1, 'synthetic' => '602', 'account' => 2, 'item_kind' => 5],
            ['id' => 2, 'synthetic' => '602', 'account' => 2, 'item_kind' => 6, 'currency' => 'eur'],
        ], $db);

        $this->assertSame([
            1 => 'Místo 602 → 602006 Ubytování, když druh položky = Ubytování',
            2 => 'Místo 602 → 602006 Ubytování, když druh položky = Pronájem a měna = EUR',
        ], $sentences);
        $this->assertCount(2, $queries, 'účty jedním dotazem, druhy položek jedním dotazem, měna z konfigurace');
        $this->assertSame([5, 6], $queries[1][1][2]);
    }
}
