<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Economy\Accounting;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Config\ConfigCompiler;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Module\Economy\Accounting\AccountingRuleForm;
use Shipard\Tests\Fixtures\Core\Config\ConfigRuntimeFactory;

/** Formulář pravidla účtování (#197 U16): pole podmínek podle deklarací, věta pravidla. */
class AccountingRuleFormTest extends TestCase
{
    private const CONDITIONS = [
        'item'     => ['ruleColumn' => 'item', 'source' => 'row.item', 'priority' => 70,
                       'table' => 'economy_items', 'lookup' => true, 'displayPattern' => '{name}', 'name' => 'Položka'],
        'itemKind' => ['ruleColumn' => 'item_kind', 'source' => 'item.item_kind', 'priority' => 60,
                       'table' => 'economy_items_kinds', 'displayPattern' => '{name}', 'name' => 'Druh položky'],
        'currency' => ['ruleColumn' => 'currency', 'source' => 'head.doc_currency', 'priority' => 10,
                       'cfgItem' => 'world.base.currencies', 'labelField' => 'alpha3', 'name' => 'Měna'],
    ];

    /** @var list<string> */
    private array $queries = [];

    private function form(): AccountingRuleForm
    {
        $dibi = $this->createMock(\Dibi\Connection::class);
        $dibi->method('fetchAll')->willReturn([]);
        $db = $this->createMock(DataSourceConnection::class);
        $db->method('getDibiConnection')->willReturn($dibi);
        $db->method('fetchAll')->willReturnCallback(function (string $sql, mixed ...$args): array {
            $this->queries[] = $sql;
            if (str_starts_with($sql, 'SHOW COLUMNS')) {
                return [['Field' => 'docState']];
            }
            if (str_contains($sql, '`account_level` = 3')) {
                return [['number' => '311', 'name' => 'Odběratelé'], ['number' => '602', 'name' => 'Tržby z prodeje služeb']];
            }
            if (($args[0] ?? null) === 'economy_items_kinds') {
                return [['id' => 6, 'name' => 'Zboží'], ['id' => 5, 'name' => 'Ubytování']];
            }
            return [];
        });

        $form = new AccountingRuleForm('economy_accounting_rules');
        $form->setDb($db);
        $form->setConfig(ConfigRuntimeFactory::fromItems([
            ConfigCompiler::ACCOUNTING_RULE_CONDITIONS_ITEM => self::CONDITIONS,
            'world.base.currencies' => ['czk' => ['alpha3' => 'CZK', 'name' => 'Česká koruna'], 'eur' => ['alpha3' => 'EUR', 'name' => 'Euro']],
        ]));
        return $form;
    }

    /** @return list<array<string, mixed>> prvky formuláře v pořadí */
    private static function elements(array $definition): array
    {
        $out = [];
        $walk = static function (array $node) use (&$walk, &$out): void {
            if (isset($node['type']) && (isset($node['column']) || $node['type'] === 'content')) {
                $out[] = $node;
                return;
            }
            foreach ($node as $child) {
                if (is_array($child)) {
                    $walk($child);
                }
            }
        };
        $walk($definition);
        return $out;
    }

    /** @return array<string, mixed> */
    private static function element(array $definition, string $column): array
    {
        foreach (self::elements($definition) as $element) {
            if (($element['column'] ?? null) === $column) {
                return $element;
            }
        }
        self::fail("formulář nemá prvek {$column}");
    }

    public function testConditionFieldsFollowDeclarations(): void
    {
        $definition = $this->form()->buildFormDefinition([], true)->toArray();
        $columns = array_values(array_filter(array_map(static fn ($e) => $e['column'] ?? null, self::elements($definition))));
        $this->assertSame(['synthetic', 'account', 'item', 'item_kind', 'currency', 'valid_from', 'valid_to', 'note'], $columns);

        $this->assertSame('lookup', self::element($definition, 'item')['type']);
        $this->assertSame('Položka', self::element($definition, 'item')['label']);

        $kind = self::element($definition, 'item_kind');
        $this->assertSame('select', $kind['type']);
        $this->assertSame([['value' => '5', 'label' => 'Ubytování'], ['value' => '6', 'label' => 'Zboží']], $kind['options'], 'mimo koš, podle popisku');
        $this->assertEmpty($kind['required'] ?? false);

        $currency = self::element($definition, 'currency');
        $this->assertSame([['value' => 'czk', 'label' => 'CZK — Česká koruna'], ['value' => 'eur', 'label' => 'EUR — Euro']], $currency['options']);

        $synthetic = self::element($definition, 'synthetic');
        $this->assertSame('602', $synthetic['options'][1]['value']);
        $this->assertSame('602 — Tržby z prodeje služeb', $synthetic['options'][1]['label']);
        $this->assertSame('lookup', self::element($definition, 'account')['type']);

        $this->assertContains('SELECT * FROM %n WHERE [docState] <> %i ORDER BY [id]', $this->queries);
    }

    public function testSentenceAppearsOnceSyntheticIsChosen(): void
    {
        $form = $this->form();
        $notices = static fn (array $definition): array => array_values(array_filter(
            self::elements($definition),
            static fn ($e) => $e['type'] === 'content' && ($e['blocks'][0]['type'] ?? null) === 'notice',
        ));

        $this->assertSame([], $notices($form->buildFormDefinition([], true)->toArray()));

        $result = $form->recalculate('currency', ['synthetic' => '602', 'account' => 2, 'currency' => 'eur']);
        $notice = $notices($result->formDefinition->toArray());
        $this->assertCount(1, $notice);
        $this->assertSame('Instead of 602 → #2, when měna = EUR', $notice[0]['blocks'][0]['text']);
        $this->assertSame('eur', $result->data['currency']);
    }
}
