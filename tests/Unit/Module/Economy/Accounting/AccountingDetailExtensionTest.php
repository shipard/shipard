<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Economy\Accounting;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Accounting\RuleDescription;
use Shipard\Core\Config\ConfigCompiler;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Module\ModuleExtensionContext;
use Shipard\Core\Viewer\Detail\DetailContent;
use Shipard\Module\Economy\Accounting\AccountingDetailExtension;
use Shipard\Tests\Fixtures\Core\Config\ConfigRuntimeFactory;

/**
 * Záložka Účtování na kartě položky, druhu položky a druhu dokladu
 * (#197 D8, U20): pravidla záznamu (věta jako odkaz, platnost, stav,
 * archivovaná tlumeně, pořadí syntetika a věta), u položky i pravidla
 * jejího druhu, účetní položka jen nápověda, prázdný stav a Přidat pravidlo
 * s předvyplněnou podmínkou — u druhu dokladu i se syntetikou saldokonta.
 */
class AccountingDetailExtensionTest extends TestCase
{
    private const RULES = [
        'accounts'  => [
            ['cat' => 'receivables', 'accountMask' => '311'],
            ['cat' => 'payables', 'accountMask' => '321'],
        ],
        'documents' => [
            ['docType' => 'invno', 'accounting' => [
                ['cat' => 'revenue', 'src' => 'rows'],
                ['cat' => 'receivables', 'partnerSrc' => 'balance', 'src' => 'head'],
            ]],
            ['docType' => 'invni', 'accounting' => [
                ['cat' => 'payables', 'partnerSrc' => 'balance', 'src' => 'head'],
            ]],
            ['docType' => 'cmnbkp', 'accounting' => [['accountSrc' => 'row', 'src' => 'rows']]],
        ],
    ];

    /**
     * @param array<string, list<array<string, mixed>>> $rulesByCondition "<sloupec>:<id>" → pravidla
     */
    private function extension(array $rulesByCondition = []): AccountingDetailExtension
    {
        return new class($rulesByCondition, self::RULES) extends AccountingDetailExtension {
            /** @var list<string> */
            public array $reads = [];

            /**
             * @param array<string, list<array<string, mixed>>> $rulesByCondition
             * @param array<string, mixed> $resolved
             */
            public function __construct(private readonly array $rulesByCondition, private readonly array $resolved)
            {
            }

            protected function loadRules(string $column, int $id, ModuleExtensionContext $context): array
            {
                $this->reads[] = "{$column}:{$id}";
                return $this->rulesByCondition["{$column}:{$id}"] ?? [];
            }

            protected function loadItemKindName(int $kindId, ModuleExtensionContext $context): ?string
            {
                return $kindId === 5 ? 'Ubytování' : null;
            }

            protected function sentences(array $rules, RuleDescription $description, ModuleExtensionContext $context): array
            {
                $out = [];
                foreach ($rules as $rule) {
                    $this->assertValidityStripped($rule);
                    $out[(int) $rule['id']] = 'Instead of ' . $rule['synthetic'] . ' → ' . $rule['_target'];
                }
                return $out;
            }

            /** @param array<string, mixed> $rule */
            private function assertValidityStripped(array $rule): void
            {
                if ($rule['valid_from'] !== null || $rule['valid_to'] !== null) {
                    throw new \LogicException('věta nemá nést platnost');
                }
            }

            protected function resolvedRules(ModuleExtensionContext $context): ?array
            {
                return $this->resolved;
            }
        };
    }

    private function context(string $table): ModuleExtensionContext
    {
        return new ModuleExtensionContext(
            $table,
            $this->createMock(DataSourceConnection::class),
            ConfigRuntimeFactory::fromItems([
                ConfigCompiler::ACCOUNTING_RULE_CONDITIONS_ITEM => [],
                'core.system.docStatesArchive' => [
                    '40' => ['stateName' => 'Active'],
                    '70' => ['stateName' => 'Archived'],
                ],
            ]),
            null,
            'en',
        );
    }

    /** @return array<string, mixed> */
    private static function rule(int $id, string $synthetic, string $target, int $state = 40, ?string $from = null): array
    {
        return [
            'id' => $id, 'synthetic' => $synthetic, '_target' => $target, 'docState' => $state,
            'valid_from' => $from, 'valid_to' => null,
        ];
    }

    /**
     * @param array<string, mixed> $content
     * @return list<array<string, mixed>>
     */
    private static function blocksOf(array $content): array
    {
        return $content['type'] === 'composite' ? $content['blocks'] : [$content];
    }

    public function testItemKindShowsRulesSortedWithArchivedMuted(): void
    {
        $extension = $this->extension(['item_kind:5' => [
            self::rule(3, '602', '602009'),
            self::rule(1, '504', '504002', 70),
            self::rule(2, '602', '602001', 40, '2026-01-01'),
        ]]);
        $tabs = $extension->tabs('economy_items_kinds', ['id' => 5], $this->context('economy_items_kinds'));

        $this->assertCount(1, $tabs);
        $this->assertSame('accounting', $tabs[0]['id']);
        $this->assertSame('Accounting', $tabs[0]['label']);
        $this->assertSame([], DetailContent::unsharedTypes($tabs[0]['content']));

        [$table, $actions] = self::blocksOf($tabs[0]['content']);
        $this->assertSame('table', $table['type']);
        $this->assertSame(['rule', 'validity', 'state'], array_column($table['columns'], 'id'));
        $this->assertTrue($table['columns'][0]['link']);
        $this->assertSame(
            ['Instead of 504 → 504002', 'Instead of 602 → 602001', 'Instead of 602 → 602009'],
            array_column($table['rows'], 'rule'),
        );
        $this->assertSame('muted', $table['rows'][0]['_class']);
        $this->assertArrayNotHasKey('_class', $table['rows'][1]);
        $this->assertSame(['Archived', 'Active', 'Active'], array_column($table['rows'], 'state'));
        $this->assertSame('Always', $table['rows'][2]['validity']);
        $this->assertNotSame('Always', $table['rows'][1]['validity']);
        $this->assertSame(
            ['id' => 'economy.accounting.openRule', 'kind' => 'open_form',
             'target' => ['table' => 'economy_accounting_rules', 'mode' => 'edit', 'id' => 2]],
            $table['rows'][1]['_action'],
        );

        $this->assertSame('actions', $actions['type']);
        $this->assertSame(
            ['table' => 'economy_accounting_rules', 'mode' => 'create', 'preset' => ['item_kind' => 5]],
            $actions['items'][0]['target'],
        );
    }

    public function testItemShowsOwnRulesAndRulesOfItsKind(): void
    {
        $extension = $this->extension([
            'item:9' => [self::rule(4, '602', '602006')],
            'item_kind:5' => [self::rule(3, '602', '602009')],
        ]);
        $tabs = $extension->tabs('economy_items', ['id' => 9, 'item_type' => 0, 'item_kind' => 5], $this->context('economy_items'));

        $blocks = self::blocksOf($tabs[0]['content']);
        $this->assertSame(['table', 'heading', 'table', 'actions'], array_column($blocks, 'type'));
        $this->assertSame('Instead of 602 → 602006', $blocks[0]['rows'][0]['rule']);
        $this->assertSame('Rules of item kind Ubytování', $blocks[1]['text']);
        $this->assertSame('Instead of 602 → 602009', $blocks[2]['rows'][0]['rule']);
        $this->assertSame(['item' => 9], $blocks[3]['items'][0]['target']['preset']);
    }

    public function testItemWithoutRulesAndKindShowsEmptyState(): void
    {
        $extension = $this->extension();
        $tabs = $extension->tabs('economy_items', ['id' => 9, 'item_type' => 0, 'item_kind' => null], $this->context('economy_items'));

        $blocks = self::blocksOf($tabs[0]['content']);
        $this->assertSame(['empty', 'actions'], array_column($blocks, 'type'));
        $this->assertSame(['item:9'], $extension->reads);
    }

    public function testAccountingItemShowsHintOnly(): void
    {
        $extension = $this->extension(['item:9' => [self::rule(4, '602', '602006')]]);
        $tabs = $extension->tabs('economy_items', ['id' => 9, 'item_type' => 2, 'item_kind' => 5], $this->context('economy_items'));

        $this->assertSame('hint', $tabs[0]['content']['type']);
        $this->assertStringContainsString('accounting rules do not apply', $tabs[0]['content']['text']);
        $this->assertSame([], $extension->reads);
    }

    public function testDocKindPresetCarriesBalanceSynthetic(): void
    {
        $extension = $this->extension();
        $context = $this->context('docs_core_kinds');

        $presetOf = static function (array $tabs): array {
            $blocks = $tabs[0]['content']['blocks'];
            return end($blocks)['items'][0]['target']['preset'];
        };

        $this->assertSame(
            ['doc_kind' => 7, 'synthetic' => '311'],
            $presetOf($extension->tabs('docs_core_kinds', ['id' => 7, 'doc_type' => 'invno'], $context)),
        );
        $this->assertSame(
            ['doc_kind' => 8, 'synthetic' => '321'],
            $presetOf($extension->tabs('docs_core_kinds', ['id' => 8, 'doc_type' => 'invni'], $context)),
        );
        $this->assertSame(
            ['doc_kind' => 9],
            $presetOf($extension->tabs('docs_core_kinds', ['id' => 9, 'doc_type' => 'cmnbkp'], $context)),
        );
    }

    public function testOtherTableOrNewRecordHasNoTab(): void
    {
        $extension = $this->extension();
        $this->assertSame([], $extension->tabs('base_persons_persons', ['id' => 1], $this->context('base_persons_persons')));
        $this->assertSame([], $extension->tabs('economy_items_kinds', [], $this->context('economy_items_kinds')));
    }
}
