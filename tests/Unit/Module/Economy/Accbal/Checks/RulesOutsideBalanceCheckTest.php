<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Economy\Accbal\Checks;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Module\Economy\Accbal\Checks\RulesOutsideBalanceCheck;
use Shipard\Tests\Fixtures\Core\Config\ConfigRuntimeFactory;

/**
 * Pravidlo účtování mimo saldokonto (#197 D5, U22): syntetiku saldokonto
 * pokrývá (prefix je začátkem syntetiky nebo naopak), cíl ne (cíl začíná
 * prefixem jako v `LedgerGenerator`).
 */
class RulesOutsideBalanceCheckTest extends TestCase
{
    public function testCoverage(): void
    {
        $prefixes = ['31', '3215', '325'];
        $this->assertTrue(RulesOutsideBalanceCheck::syntheticCovered($prefixes, '311'));
        $this->assertTrue(RulesOutsideBalanceCheck::syntheticCovered($prefixes, '321'));
        $this->assertFalse(RulesOutsideBalanceCheck::syntheticCovered($prefixes, '602'));
        $this->assertTrue(RulesOutsideBalanceCheck::accountCovered($prefixes, '315300'));
        $this->assertFalse(RulesOutsideBalanceCheck::accountCovered($prefixes, '321100'));
        $this->assertTrue(RulesOutsideBalanceCheck::accountCovered($prefixes, '321500'));
    }

    /**
     * @param list<string> $prefixes
     * @param list<array<string, mixed>> $rules
     */
    private function check(array $prefixes, array $rules, string $language = 'cs'): RulesOutsideBalanceCheck
    {
        return new class ($this->createMock(DataSourceConnection::class), ConfigRuntimeFactory::fromItems([]), $language, $prefixes, $rules) extends RulesOutsideBalanceCheck {
            public ?string $date = null;

            public function __construct($db, $config, $language, private array $prefixes, private array $rules)
            {
                parent::__construct($db, $config, $language);
            }

            protected function today(): string
            {
                return '2026-12-09';
            }

            protected function balancePrefixes(string $date): array
            {
                $this->date = $date;
                return $this->prefixes;
            }

            protected function loadLivingRules(): array
            {
                return $this->rules;
            }

            protected function sentences(array $rules): array
            {
                return array_fill_keys(array_map(static fn (array $r): int => (int) $r['id'], $rules), 'Sentence');
            }
        };
    }

    public function testRuleLeadingOutsideBalanceIsReported(): void
    {
        $check = $this->check(['311', '321'], [
            ['id' => 1, 'synthetic' => '311', '_account_number' => '311200'],
            ['id' => 2, 'synthetic' => '311', '_account_number' => '315300'],
            ['id' => 3, 'synthetic' => '602', '_account_number' => '602006'],
            ['id' => 4, 'synthetic' => '321', '_account_number' => null],
        ]);
        $findings = $check->run();

        $this->assertSame('2026-12-09', $check->date);
        $this->assertCount(1, $findings);
        $this->assertSame('2', $findings[0]->findingKey);
        $this->assertSame('warning', $findings[0]->severity);
        $this->assertSame('Pravidlo účtování pro 311 vede mimo saldokonto', $findings[0]->title);
        $this->assertStringStartsWith('Sentence. Syntetický účet 311', $findings[0]->message);
        $this->assertStringContainsString('315300', $findings[0]->message);
        $this->assertSame(
            ['table' => 'economy_accounting_rules', 'mode' => 'edit', 'id' => 2],
            $findings[0]->actions[0]['target'],
        );
    }

    public function testNoBalancesNoFinding(): void
    {
        $this->assertSame([], $this->check([], [['id' => 2, 'synthetic' => '311', '_account_number' => '315300']])->run());
    }
}
