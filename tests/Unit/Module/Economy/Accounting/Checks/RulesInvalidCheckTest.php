<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Economy\Accounting\Checks;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Module\Economy\Accounting\Checks\RulesInvalidCheck;
use Shipard\Module\Economy\Accounting\RuleReferenceCheck;
use Shipard\Tests\Unit\Module\Economy\Accounting\AccountingRuleDocumentTest;

/**
 * Neplatné pravidlo účtování (#197 D9, U22): táž kontrola odkazů jako při
 * uložení pravidla ({@see RuleReferenceCheck}) a cíl, který k dnešku
 * neplatí, zatímco pravidlo platí dál.
 */
class RulesInvalidCheckTest extends TestCase
{
    /**
     * @param list<array<string, mixed>> $rules
     * @param array<string, array<string, mixed>> $accounts
     * @param list<int> $missingRecords
     */
    private function check(array $rules, array $accounts = AccountingRuleDocumentTest::ACCOUNTS, array $missingRecords = []): RulesInvalidCheck
    {
        return new class (
            $this->createMock(DataSourceConnection::class),
            AccountingRuleDocumentTest::config(),
            'cs',
            $rules,
            AccountingRuleDocumentTest::referenceCheck($missingRecords, $accounts),
        ) extends RulesInvalidCheck {
            public function __construct($db, $config, $language, private array $rules, private RuleReferenceCheck $check)
            {
                parent::__construct($db, $config, $language);
            }

            protected function today(): string
            {
                return '2026-12-09';
            }

            protected function referenceCheck(): RuleReferenceCheck
            {
                return $this->check;
            }

            protected function loadLivingRules(): array
            {
                return $this->rules;
            }

            protected function sentences(array $rules): array
            {
                $out = [];
                foreach ($rules as $rule) {
                    $out[(int) $rule['id']] = 'Rule ' . $rule['id'];
                }
                return $out;
            }
        };
    }

    /** @return array<string, mixed> */
    private static function rule(int $id, array $overrides = []): array
    {
        return array_merge(['id' => $id, 'synthetic' => '602', 'account' => 2, 'item_kind' => 5, 'valid_from' => null, 'valid_to' => null, 'docState' => 40], $overrides);
    }

    public function testValidRulesHaveNoFinding(): void
    {
        $this->assertSame([], $this->check([self::rule(1), self::rule(2, ['synthetic' => '311', 'account' => 4, 'item_kind' => null])])->run());
    }

    public function testInvalidReferencesAreReportedPerRule(): void
    {
        $findings = $this->check([
            self::rule(1),
            self::rule(2, ['account' => 5]),        // 6020 v archivu
            self::rule(3, ['synthetic' => '604']),  // syntetika v koši
            self::rule(4, ['item_kind' => 77]),     // druh položky neexistuje
            self::rule(5, ['account' => 4]),        // jiná povaha
        ], missingRecords: [77])->run();

        $this->assertSame(['2', '3', '4', '5'], array_map(static fn ($f) => $f->findingKey, $findings));
        $this->assertSame(
            ['account_invalid', 'synthetic_not_found', 'condition_value_invalid', 'account_kind_mismatch'],
            array_map(static fn ($f) => $f->context['code'], $findings),
        );
        $this->assertSame('warning', $findings[0]->severity);
        $this->assertSame('Neplatné pravidlo účtování pro 602', $findings[0]->title);
        $this->assertStringStartsWith('Rule 2. Cílový účet není aktivní analytický účet', $findings[0]->message);
        $this->assertStringContainsString('„Druh položky“', $findings[2]->message);
        $this->assertSame(492, $findings[0]->subjectTableId);
        $this->assertSame(
            ['table' => 'economy_accounting_rules', 'mode' => 'edit', 'id' => 2],
            $findings[0]->actions[0]['target'],
        );
    }

    public function testExpiredTargetWhileRuleStillValid(): void
    {
        $accounts = AccountingRuleDocumentTest::ACCOUNTS;
        $accounts['602006']['valid_to'] = '2026-06-30';

        $findings = $this->check([
            self::rule(1),
            self::rule(2, ['valid_to' => '2026-12-31']),
            self::rule(3, ['valid_to' => '2026-06-30']),   // pravidlo skončilo spolu s cílem
            self::rule(4, ['valid_to' => '2026-12-09']),   // pravidlo platí ještě dnes
        ], $accounts)->run();

        $this->assertSame(['1', '2', '4'], array_map(static fn ($f) => $f->findingKey, $findings));
        $this->assertSame('target_expired', $findings[0]->context['code']);
        $this->assertStringContainsString('Platnost cílového účtu skončila', $findings[0]->message);
    }
}
