<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Economy\Accounting\Checks;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Config\ConfigCompiler;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Module\Economy\Accounting\Checks\RulesDefaultMissingCheck;
use Shipard\Tests\Fixtures\Core\Config\ConfigRuntimeFactory;

/**
 * Chybí výchozí pravidlo účtování (#197 D5, U22, U25): syntetika, kterou
 * předpis používá jako holou masku, s víc aktivními analytikami (bez těch,
 * které vybírá delší maska téže syntetiky, a bez analytik účetních
 * položek) a bez pravidla bez podmínek; syntetika mimo rozvrh, s jedinou
 * analytikou, s výchozím pravidlem, jen s delší maskou, přesným účtem nebo
 * holou maskou jen v řetězu nález nemá.
 */
class RulesDefaultMissingCheckTest extends TestCase
{
    /** Výřez standardního předpisu: zálohy 314 / 3149, přesný účet 261100, řetěz 6040 → 604. */
    private const RULES = [
        'accounts'  => [
            ['cat' => 'revenue', 'accountMask' => '602', 'query' => ['operation' => 'sale.services']],
            ['cat' => 'revenue', 'accountMask' => ['6040', '604']],
            ['cat' => 'costs', 'accountMask' => '518'],
            ['cat' => 'advances.given', 'accountMask' => '314', 'query' => ['vat_amount' => 0]],
            ['cat' => 'advances.given', 'accountMask' => ['3149', '314']],
            ['cat' => 'receivables', 'accountMask' => '311'],
            ['cat' => 'cash.transit', 'accountMask' => '261100'],
            ['cat' => 'bank', 'accountMask' => '221'],
            ['cat' => 'odd', 'accountMask' => '???'],
        ],
        'documents' => [
            ['docType' => 'invno', 'accounting' => [
                ['cat' => 'revenue', 'src' => 'rows'],
                ['cat' => 'receivables', 'partnerSrc' => 'balance', 'src' => 'head'],
                ['cat' => 'vat', 'src' => 'vat'],
            ]],
            ['docType' => 'invni', 'accounting' => [
                ['cat' => 'costs', 'src' => 'rows'],
                ['cat' => 'advances.given', 'src' => 'rows'],
            ]],
            ['docType' => 'cash', 'accounting' => [['cat' => 'cash.transit', 'src' => 'head']]],
            ['docType' => 'bank', 'accounting' => [['cat' => 'bank', 'accountSrc' => 'row', 'src' => 'head'], ['cat' => 'odd', 'src' => 'rows']]],
        ],
    ];

    /**
     * @param list<string> $chart aktivní analytiky rozvrhu
     * @param list<string> $withDefault syntetiky s výchozím pravidlem
     * @param list<string> $existing syntetiky v rozvrhu
     * @param list<string> $onItems analytiky, které jsou účtem živé účetní položky
     */
    private function check(array $chart, array $withDefault = [], array $existing = ['261', '311', '314', '518', '602', '604'], string $language = 'cs', array $onItems = []): RulesDefaultMissingCheck
    {
        $config = ConfigRuntimeFactory::fromItems([ConfigCompiler::ACCOUNTING_RULE_CONDITIONS_ITEM => [
            'item' => ['ruleColumn' => 'item'],
            'docKind' => ['ruleColumn' => 'doc_kind'],
        ]]);
        return new class ($this->createMock(DataSourceConnection::class), $config, $language, $chart, $withDefault, $existing, $onItems) extends RulesDefaultMissingCheck {
            /** @var list<array{string, list<string>, string}> */
            public array $defaultQueries = [];

            /** @var array<string, list<string>> syntetika → vyloučené předpony */
            public array $excluded = [];

            public function __construct($db, $config, $language, private array $chart, private array $withDefault, private array $existing, private array $onItems)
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

            protected function countActiveAnalytics(string $synthetic, array $excluded, string $today): array
            {
                $this->excluded[$synthetic] = $excluded;
                $active = array_filter($this->chart, static function (string $number) use ($synthetic, $excluded): bool {
                    if (!str_starts_with($number, $synthetic)) {
                        return false;
                    }
                    foreach ($excluded as $prefix) {
                        if (str_starts_with($number, $prefix)) {
                            return false;
                        }
                    }
                    return true;
                });
                $onItems = count(array_intersect($active, $this->onItems));
                return ['free' => count($active) - $onItems, 'onItems' => $onItems];
            }

            protected function hasDefaultRule(string $synthetic, array $columns, string $today): bool
            {
                $this->defaultQueries[] = [$synthetic, $columns, $today];
                return in_array($synthetic, $this->withDefault, true);
            }

            protected function currentAccount(string $mask, string $today): ?string
            {
                return $mask === '518' ? null : $mask . '001';
            }
        };
    }

    /** @param list<\Shipard\Core\Alerts\AlertFinding> $findings */
    private static function keys(array $findings): array
    {
        return array_map(static fn ($f) => $f->findingKey, $findings);
    }

    public function testBareMaskWithSeveralAnalyticsAndNoDefaultRule(): void
    {
        $check = $this->check(
            ['311000', '311100', '518000', '518100', '518200', '602000', '602100'],
            withDefault: ['311'],
        );
        $findings = $check->run();

        $this->assertSame(['518', '602'], self::keys($findings));
        $finding = $findings[1];
        $this->assertSame('info', $finding->severity);
        $this->assertSame('Syntetický účet 602 nemá výchozí pravidlo účtování', $finding->title);
        $this->assertStringContainsString('má víc aktivních analytik (2)', $finding->message);
        $this->assertStringContainsString('Maska 602 dnes vede na 602001', $finding->message);
        $this->assertStringNotContainsString('dnes vede', $findings[0]->message);
        $this->assertStringContainsString('(3)', $findings[0]->message);
        $this->assertSame(412, $finding->subjectTableId);
        $this->assertSame(602, $finding->subjectRowId);
        $this->assertSame('602', $finding->context['mask']);
        $this->assertSame(
            ['table' => 'economy_accounting_rules', 'mode' => 'create', 'preset' => ['synthetic' => '602']],
            $finding->actions[0]['target'],
        );
        $this->assertSame(['311', ['item', 'doc_kind'], '2026-12-09'], $check->defaultQueries[0]);
    }

    public function testAnalyticsOfLongerMaskAreNotCounted(): void
    {
        $check = $this->check(['314100', '314900']);
        $this->assertSame([], $check->run());
        $this->assertSame(['3149'], $check->excluded['314']);

        $findings = $this->check(['314100', '314200', '314900'])->run();
        $this->assertSame(['314'], self::keys($findings));
        $this->assertStringContainsString('(2)', $findings[0]->message);
        $this->assertStringContainsString('Maska 314 dnes vede na 314001', $findings[0]->message);
    }

    public function testExactAccountAndChainFallbackAreNotReported(): void
    {
        $check = $this->check(['261100', '261200', '261300', '604000', '604001', '604100']);
        $this->assertSame([], $check->run());
        $this->assertArrayNotHasKey('261', $check->excluded, 'přesný účet se ani nepočítá');
        $this->assertArrayNotHasKey('604', $check->excluded, 'holá maska jen v řetězu');
    }

    public function testAnalyticsOfAccountingItemsAreNotCounted(): void
    {
        // 518 jen přes účetní položky (jako ukázková sada) — nic.
        $all518 = ['518100', '518201', '518202', '518205'];
        $this->assertSame([], $this->check($all518, onItems: $all518)->run());
        $this->assertSame([], $this->check($all518, onItems: ['518201', '518202', '518205'])->run(), 'zbývá jedna');

        // Dvě analytiky bez položky → nález; text řekne, kolik se vynechalo.
        $findings = $this->check($all518, onItems: ['518201', '518205'])->run();
        $this->assertSame(['518'], self::keys($findings));
        $this->assertStringContainsString('má víc aktivních analytik (2)', $findings[0]->message);
        $this->assertStringContainsString('Analytiky účetních položek (2) se nepočítají', $findings[0]->message);
        $this->assertSame(2, $findings[0]->context['itemAnalytics']);

        $this->assertStringNotContainsString('účetních položek', $this->check(['602000', '602100'])->run()[0]->message);
    }

    public function testDefaultRuleRemovesFinding(): void
    {
        $this->assertSame([], $this->check(['518000', '518100'], withDefault: ['518'])->run());
    }

    public function testSyntheticMissingFromChartIsSkipped(): void
    {
        $this->assertSame([], $this->check(['602000', '602100'], existing: ['311'])->run());
    }

    public function testEnglishTexts(): void
    {
        $finding = $this->check(['602000', '602100'], language: 'en')->run()[0];
        $this->assertSame('Synthetic account 602 has no default accounting rule', $finding->title);
        $this->assertStringContainsString('Mask 602 now leads to 602001', $finding->message);
        $this->assertSame('Add default rule', $finding->actions[0]['label']);
    }
}
