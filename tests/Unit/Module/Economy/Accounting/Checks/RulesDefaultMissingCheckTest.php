<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Economy\Accounting\Checks;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Config\ConfigCompiler;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Module\Economy\Accounting\AccountingRules;
use Shipard\Module\Economy\Accounting\Checks\RulesDefaultMissingCheck;
use Shipard\Tests\Fixtures\Core\Config\ConfigRuntimeFactory;

/**
 * Chybí výchozí pravidlo účtování (#197 D5, U22): syntetika z předpisu
 * s víc aktivními analytikami bez pravidla bez podmínek; syntetika mimo
 * rozvrh, s jedinou analytikou nebo s výchozím pravidlem nález nemá.
 */
class RulesDefaultMissingCheckTest extends TestCase
{
    private const RULES = [
        'accounts'  => [
            ['cat' => 'revenue', 'accountMask' => '602', 'query' => ['operation' => 'sale.services']],
            ['cat' => 'revenue', 'accountMask' => ['6040', '604']],
            ['cat' => 'costs', 'accountMask' => '504'],
            ['cat' => 'receivables', 'accountMask' => '311'],
            ['cat' => 'bank', 'accountMask' => '221'],
            ['cat' => 'odd', 'accountMask' => '???'],
        ],
        'documents' => [
            ['docType' => 'invno', 'accounting' => [
                ['cat' => 'revenue', 'src' => 'rows'],
                ['cat' => 'receivables', 'partnerSrc' => 'balance', 'src' => 'head'],
                ['cat' => 'vat', 'src' => 'vat'],
            ]],
            ['docType' => 'invni', 'accounting' => [['cat' => 'costs', 'src' => 'rows']]],
            ['docType' => 'bank', 'accounting' => [['cat' => 'bank', 'accountSrc' => 'row', 'src' => 'head'], ['cat' => 'odd', 'src' => 'rows']]],
        ],
    ];

    public function testRuleSyntheticsFromRowsAndHeadStepsWithCategory(): void
    {
        $this->assertSame(
            ['311' => '311', '504' => '504', '602' => '602', '604' => '6040'],
            AccountingRules::ruleSynthetics(self::RULES),
        );
        $this->assertSame([], AccountingRules::ruleSynthetics(null));
    }

    /**
     * @param array<string, int> $analytics syntetika → počet aktivních analytik
     * @param list<string> $withDefault syntetiky s výchozím pravidlem
     * @param list<string> $existing syntetiky v rozvrhu
     */
    private function check(array $analytics, array $withDefault = [], array $existing = ['311', '504', '602', '604'], string $language = 'cs'): RulesDefaultMissingCheck
    {
        $config = ConfigRuntimeFactory::fromItems([ConfigCompiler::ACCOUNTING_RULE_CONDITIONS_ITEM => [
            'item' => ['ruleColumn' => 'item'],
            'docKind' => ['ruleColumn' => 'doc_kind'],
        ]]);
        return new class ($this->createMock(DataSourceConnection::class), $config, $language, $analytics, $withDefault, $existing) extends RulesDefaultMissingCheck {
            /** @var list<array{string, list<string>, string}> */
            public array $defaultQueries = [];

            public function __construct($db, $config, $language, private array $analytics, private array $withDefault, private array $existing)
            {
                parent::__construct($db, $config, $language);
            }

            protected function today(): string
            {
                return '2026-12-09';
            }

            protected function resolvedRules(): ?array
            {
                return (new \ReflectionClassConstant(RulesDefaultMissingCheckTest::class, 'RULES'))->getValue();
            }

            protected function loadSynthetics(array $numbers): array
            {
                $out = [];
                foreach ($numbers as $number) {
                    if (in_array($number, $this->existing, true)) {
                        $out[$number] = (int) $number;
                    }
                }
                return $out;
            }

            protected function countActiveAnalytics(string $synthetic, string $today): int
            {
                return $this->analytics[$synthetic] ?? 0;
            }

            protected function hasDefaultRule(string $synthetic, array $columns, string $today): bool
            {
                $this->defaultQueries[] = [$synthetic, $columns, $today];
                return in_array($synthetic, $this->withDefault, true);
            }

            protected function currentAccount(string $mask, string $today): ?string
            {
                return $mask === '6040' ? null : $mask . '001';
            }
        };
    }

    public function testSyntheticWithSeveralAnalyticsAndNoDefaultRule(): void
    {
        $check = $this->check(['602' => 3, '604' => 2, '504' => 1, '311' => 4], withDefault: ['311']);
        $findings = $check->run();

        $this->assertSame(['602', '604'], array_map(static fn ($f) => $f->findingKey, $findings));
        $this->assertSame('info', $findings[0]->severity);
        $this->assertSame('Syntetický účet 602 nemá výchozí pravidlo účtování', $findings[0]->title);
        $this->assertStringContainsString('má víc aktivních analytik (3)', $findings[0]->message);
        $this->assertStringContainsString('dnes účtují na 602001', $findings[0]->message);
        $this->assertStringNotContainsString('dnes účtují', $findings[1]->message);
        $this->assertSame(412, $findings[0]->subjectTableId);
        $this->assertSame(602, $findings[0]->subjectRowId);
        $this->assertSame(
            ['table' => 'economy_accounting_rules', 'mode' => 'create', 'preset' => ['synthetic' => '602']],
            $findings[0]->actions[0]['target'],
        );
        $this->assertSame(['311', ['item', 'doc_kind'], '2026-12-09'], $check->defaultQueries[0]);
    }

    public function testSyntheticMissingFromChartIsSkipped(): void
    {
        $this->assertSame([], $this->check(['602' => 3], existing: ['311'])->run());
    }

    public function testEnglishTexts(): void
    {
        $finding = $this->check(['602' => 2], language: 'en')->run()[0];
        $this->assertSame('Synthetic account 602 has no default accounting rule', $finding->title);
        $this->assertSame('Add default rule', $finding->actions[0]['label']);
    }
}
