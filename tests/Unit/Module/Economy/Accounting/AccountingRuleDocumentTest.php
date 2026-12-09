<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Economy\Accounting;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Config\ConfigCompiler;
use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Document\ValidationError;
use Shipard\Core\Document\ValidationResult;
use Shipard\Module\Economy\Accounting\AccountingRuleDocument;
use Shipard\Module\Economy\Accounting\RuleReferenceCheck;
use Shipard\Tests\Fixtures\Core\Config\ConfigRuntimeFactory;

/**
 * Pravidlo účtování (#197 D4, D9, U9, U14): syntetika, cílový účet, hodnoty
 * podmínek, platnost a duplicita.
 */
class AccountingRuleDocumentTest extends TestCase
{
    public const CONDITIONS = [
        'itemKind' => ['ruleColumn' => 'item_kind', 'source' => 'item.item_kind', 'priority' => 60, 'table' => 'economy_items_kinds', 'name' => 'Druh položky'],
        'docKind'  => ['ruleColumn' => 'doc_kind', 'source' => 'head.doc_kind', 'priority' => 40, 'table' => 'docs_core_kinds', 'name' => 'Druh dokladu'],
        'currency' => ['ruleColumn' => 'currency', 'source' => 'head.doc_currency', 'priority' => 10, 'cfgItem' => 'world.base.currencies', 'labelField' => 'alpha3', 'name' => 'Měna'],
    ];

    /** Účty rozvrhu: číslo → řádek. */
    public const ACCOUNTS = [
        '602'    => ['id' => 1, 'number' => '602', 'account_level' => 3, 'account_kind' => 3, 'docState' => 40],
        '602006' => ['id' => 2, 'number' => '602006', 'account_level' => 4, 'account_kind' => 3, 'docState' => 40],
        '311'    => ['id' => 3, 'number' => '311', 'account_level' => 3, 'account_kind' => 0, 'docState' => 40],
        '315300' => ['id' => 4, 'number' => '315300', 'account_level' => 4, 'account_kind' => 0, 'docState' => 40],
        '6020'   => ['id' => 5, 'number' => '6020', 'account_level' => 4, 'account_kind' => 3, 'docState' => 70],
        '60'     => ['id' => 6, 'number' => '60', 'account_level' => 2, 'account_kind' => 3, 'docState' => 40],
        '604'    => ['id' => 7, 'number' => '604', 'account_level' => 3, 'account_kind' => 3, 'docState' => 90],
    ];

    /**
     * @param list<array<string, mixed>> $living živá pravidla téže syntetiky
     * @param list<int> $missingRecords id záznamů tabulek podmínek, které neexistují
     */
    private function doc(array $living = [], array $missingRecords = [], ?array $current = null): AccountingRuleDocument
    {
        $doc = new class ($living, $current, self::referenceCheck($missingRecords)) extends AccountingRuleDocument {
            public function __construct(
                private readonly array $living,
                private readonly ?array $current,
                private readonly RuleReferenceCheck $check,
            ) {
            }

            protected function loadCurrent(int $id): ?array
            {
                return $this->current;
            }

            protected function referenceCheck(): RuleReferenceCheck
            {
                return $this->check;
            }

            protected function livingRules(string $synthetic, int $exceptId): array
            {
                return array_values(array_filter(
                    $this->living,
                    static fn (array $r): bool => $r['synthetic'] === $synthetic && (int) $r['id'] !== $exceptId,
                ));
            }
        };
        $doc->setConfig(self::config());
        return $doc;
    }

    /**
     * Kontrola odkazů nad účty {@see ACCOUNTS} — sdílí ji test upozornění.
     *
     * @param list<int> $missingRecords id záznamů tabulek podmínek, které neexistují
     * @param array<string, array<string, mixed>> $accounts
     */
    public static function referenceCheck(array $missingRecords = [], array $accounts = self::ACCOUNTS): RuleReferenceCheck
    {
        return new class ($missingRecords, $accounts, self::config()) extends RuleReferenceCheck {
            public function __construct(
                private readonly array $missingRecords,
                private readonly array $accounts,
                ConfigRuntime $config,
            ) {
                parent::__construct(null, $config);
            }

            protected function loadAccountByNumber(string $number): ?array
            {
                return $this->accounts[$number] ?? null;
            }

            protected function loadAccount(int $id): ?array
            {
                foreach ($this->accounts as $account) {
                    if ($account['id'] === $id) {
                        return $account;
                    }
                }
                return null;
            }

            protected function recordExists(string $table, int $id): bool
            {
                return !in_array($id, $this->missingRecords, true);
            }
        };
    }

    public static function config(): ConfigRuntime
    {
        return ConfigRuntimeFactory::fromItems([
            ConfigCompiler::ACCOUNTING_RULE_CONDITIONS_ITEM => self::CONDITIONS,
            'world.base.currencies' => ['czk' => ['alpha3' => 'CZK', 'name' => 'Koruna'], 'eur' => ['alpha3' => 'EUR', 'name' => 'Euro']],
        ]);
    }

    /** @return array<string, string> sloupec → kód chyby */
    private static function errors(ValidationResult $result): array
    {
        $out = [];
        foreach ($result->toArray() as $error) {
            $out[(string) $error['column']] = (string) $error['code'];
        }
        return $out;
    }

    /** @return array<string, mixed> */
    private static function rule(array $overrides = []): array
    {
        return array_merge(['synthetic' => '602', 'account' => 2, 'item_kind' => 5], $overrides);
    }

    public function testValidRule(): void
    {
        $data = self::rule(['currency' => 'eur', 'valid_from' => '2026-01-01', 'valid_to' => '2026-12-31']);
        $this->assertSame([], self::errors($this->doc()->validate($data)));
    }

    public function testRuleTargetMaySitUnderOtherSyntheticOfTheSameKind(): void
    {
        $data = ['synthetic' => '311', 'account' => 4, 'doc_kind' => 11];
        $this->assertSame([], self::errors($this->doc()->validate($data)));
    }

    public function testSyntheticMustBeLevelThreeAccountOutsideTrash(): void
    {
        foreach (['', '60', '6020', '604', '999'] as $synthetic) {
            $data = self::rule(['synthetic' => $synthetic]);
            $expected = $synthetic === '' ? 'required' : 'synthetic_not_found';
            $this->assertSame($expected, self::errors($this->doc()->validate($data))['synthetic'] ?? null, "'{$synthetic}'");
        }
    }

    public function testTargetMustBeLivingAnalyticAccount(): void
    {
        $missing = self::rule(['account' => null]);
        $this->assertSame('required', self::errors($this->doc()->validate($missing))['account']);

        foreach ([1, 5, 99] as $accountId) {
            $data = self::rule(['account' => $accountId]);
            $this->assertSame('account_invalid', self::errors($this->doc()->validate($data))['account'], "#{$accountId}");
        }
    }

    public function testTargetMustHaveKindOfSynthetic(): void
    {
        $data = self::rule(['account' => 4]);
        $this->assertSame('account_kind_mismatch', self::errors($this->doc()->validate($data))['account']);
    }

    public function testConditionValuesMustExist(): void
    {
        $data = self::rule(['item_kind' => 5, 'currency' => 'xyz']);
        $this->assertSame(
            ['item_kind' => 'condition_value_invalid', 'currency' => 'condition_value_invalid'],
            self::errors($this->doc(missingRecords: [5])->validate($data)),
        );
    }

    public function testValidityMustNotBeReversed(): void
    {
        $data = self::rule(['valid_from' => '2026-06-01', 'valid_to' => '2026-05-31']);
        $this->assertSame(['valid_to' => 'invalid_range'], self::errors($this->doc()->validate($data)));
    }

    public function testEmptyConditionValuesAreNull(): void
    {
        $data = self::rule(['item_kind' => '', 'doc_kind' => 0, 'currency' => '', 'valid_from' => '']);
        $this->doc()->validate($data);
        $this->assertNull($data['item_kind']);
        $this->assertNull($data['doc_kind']);
        $this->assertNull($data['currency']);
        $this->assertNull($data['valid_from']);
    }

    public function testSameConditionsWithOverlappingValidityIsDuplicate(): void
    {
        $other = ['id' => 7, 'synthetic' => '602', 'account' => 2, 'item_kind' => 5, 'doc_kind' => null,
                  'currency' => null, 'valid_from' => '2026-01-01', 'valid_to' => null];

        $data = self::rule(['valid_to' => '2026-03-01']);
        $result = $this->doc([$other])->validate($data);
        $this->assertSame([ValidationError::FIELD_FORM => 'duplicate_rule'], self::errors($result));
        $this->assertStringContainsString('druh položky = #5', $result->toArray()[0]['message']);
    }

    public function testDifferentConditionOrDisjointValidityIsNoDuplicate(): void
    {
        $other = ['id' => 7, 'synthetic' => '602', 'account' => 2, 'item_kind' => 5, 'doc_kind' => null,
                  'currency' => null, 'valid_from' => '2026-01-01', 'valid_to' => null];

        // Jiná hodnota podmínky, podmínka navíc, platnost těsně před.
        foreach ([
            self::rule(['item_kind' => 6]),
            self::rule(['currency' => 'eur']),
            self::rule(['valid_to' => '2025-12-31']),
        ] as $data) {
            $this->assertSame([], self::errors($this->doc([$other])->validate($data)));
        }
    }

    public function testDuplicateIsNotCheckedForArchivedRuleNorAgainstItself(): void
    {
        $other = ['id' => 7, 'synthetic' => '602', 'account' => 2, 'item_kind' => 5, 'doc_kind' => null,
                  'currency' => null, 'valid_from' => null, 'valid_to' => null];

        $archive = self::rule(['docState' => 70]);
        $this->assertSame([], self::errors($this->doc([$other])->validate($archive)));

        $self = self::rule(['id' => 7]);
        $this->assertSame([], self::errors($this->doc([$other], current: $other)->validate($self)));
    }

    public function testRestoreFromArchiveChecksDuplicateAgainstStoredValues(): void
    {
        $stored = ['id' => 8, 'synthetic' => '602', 'account' => 2, 'item_kind' => 5, 'doc_kind' => null,
                   'currency' => null, 'valid_from' => null, 'valid_to' => null, 'docState' => 70];
        $other = ['id' => 7] + $stored;
        $other['docState'] = 40;

        $data = ['id' => 8, 'docState' => 40];
        $this->assertSame(
            [ValidationError::FIELD_FORM => 'duplicate_rule'],
            self::errors($this->doc([$other], current: $stored)->validate($data)),
        );
    }

    /**
     * Uložené pravidlo s archivovaným cílem (účet 6020) a druhem položky 5.
     *
     * @return array<string, mixed>
     */
    private static function stored(int $state, array $overrides = []): array
    {
        return array_merge([
            'id' => 8, 'synthetic' => '602', 'account' => 5, 'item' => null, 'item_kind' => 5,
            'operation' => null, 'doc_kind' => null, 'partner' => null, 'doc_type' => null,
            'currency' => null, 'valid_from' => new \DateTimeImmutable('2026-01-01'), 'valid_to' => null,
            'note' => 'Tržby', 'source_kind' => null, 'source_ref' => null,
            'docState' => $state, 'docStateMain' => 3,
        ], $overrides);
    }

    /**
     * Přechod přes dokument: celý uložený záznam s novým stavem
     * (FormController::applyStateTransitionViaDocument).
     *
     * @return array<string, mixed>
     */
    private static function transition(array $stored, int $newState): array
    {
        $data = $stored;
        $data['docState'] = $newState;
        $data['valid_from'] = $stored['valid_from'] instanceof \DateTimeInterface
            ? $stored['valid_from']->format('Y-m-d')
            : $stored['valid_from'];
        return $data;
    }

    public function testStateChangeOfRuleWithArchivedTargetPasses(): void
    {
        foreach ([[40, 80], [80, 40], [40, 70], [40, 90], [10, 40]] as [$from, $to]) {
            $stored = self::stored($from);
            $data = self::transition($stored, $to);
            $this->assertSame([], self::errors($this->doc(current: $stored)->validate($data)), "{$from} → {$to}");
        }
    }

    public function testStateChangeOfRuleWithDeletedConditionValuePasses(): void
    {
        foreach ([[40, 80], [40, 70]] as [$from, $to]) {
            $stored = self::stored($from, ['account' => 2]);
            $data = self::transition($stored, $to);
            $this->assertSame([], self::errors($this->doc(missingRecords: [5], current: $stored)->validate($data)), "{$from} → {$to}");
        }
    }

    public function testStateChangeFromCodeWithStateOnlyPasses(): void
    {
        $stored = self::stored(40);
        $data = ['id' => 8, 'docState' => 70];
        $this->assertSame([], self::errors($this->doc(current: $stored)->validate($data)));
    }

    public function testSavingDataValidatesWholeRule(): void
    {
        $stored = self::stored(80);

        $note = self::transition($stored, 80);
        $note['note'] = 'Tržby — služby';
        $this->assertSame(['account' => 'account_invalid'], self::errors($this->doc(current: $stored)->validate($note)));

        $fixed = self::transition($stored, 80);
        $fixed['account'] = 2;
        $this->assertSame([], self::errors($this->doc(current: $stored)->validate($fixed)));

        $condition = self::stored(80, ['account' => 2]);
        $data = self::transition($condition, 80);
        $this->assertSame(
            ['item_kind' => 'condition_value_invalid'],
            self::errors($this->doc(missingRecords: [5], current: $condition)->validate($data)),
        );
    }

    public function testStateChangeTogetherWithDataChangeValidatesWholeRule(): void
    {
        $stored = self::stored(80, ['account' => 2]);
        $data = self::transition($stored, 40);
        $data['valid_to'] = '2025-12-31';
        $this->assertSame(['valid_to' => 'invalid_range'], self::errors($this->doc(current: $stored)->validate($data)));

        $archived = self::stored(80);
        $data = self::transition($archived, 40);
        $data['item_kind'] = 6;
        $this->assertSame(['account' => 'account_invalid'], self::errors($this->doc(current: $archived)->validate($data)));
    }

    public function testRestoreFromArchiveOrTrashValidatesWholeRule(): void
    {
        foreach ([70, 90] as $from) {
            $stored = self::stored($from);
            $data = self::transition($stored, 80);
            $this->assertSame(['account' => 'account_invalid'], self::errors($this->doc(current: $stored)->validate($data)), "{$from} → 80");
        }

        $stored = self::stored(90, ['account' => 2]);
        $other = ['id' => 7] + $stored;
        $other['docState'] = 40;
        $data = self::transition($stored, 80);
        $this->assertSame(
            [ValidationError::FIELD_FORM => 'duplicate_rule'],
            self::errors($this->doc([$other], current: $stored)->validate($data)),
        );
    }

    public function testOverlaps(): void
    {
        $this->assertTrue(AccountingRuleDocument::overlaps(null, null, null, null));
        $this->assertTrue(AccountingRuleDocument::overlaps('2026-01-01', null, null, '2026-01-01'));
        $this->assertFalse(AccountingRuleDocument::overlaps('2026-01-02', null, null, '2026-01-01'));
        $this->assertFalse(AccountingRuleDocument::overlaps(null, '2025-12-31', '2026-01-01', null));
        $this->assertTrue(AccountingRuleDocument::overlaps('2026-03-01', '2026-03-31', '2026-01-01', '2026-12-31'));
    }
}
