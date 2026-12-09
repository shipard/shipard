<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Economy\Accounting;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Config\ConfigRuntime;
use Shipard\Module\Economy\Accounting\AccountingEngine;
use Shipard\Module\Economy\Accounting\AccountingRuleSet;
use Shipard\Module\Economy\Accounting\AccountMaskResolver;

/**
 * Pravidla účtování v enginu (#197 D2, D5, D6, U12–U15, U26): krok
 * s kategorií nad řádky a hlavičkou vybere pravidlo syntetiky první masky,
 * bez pravidla maska; výchozí pravidlo jen u holé syntetiky; neplatný účet
 * pravidla = chybový řádek bez návratu k masce; krok `accountSrc` pravidla
 * nepoužívá; sloučení řádků s různými pravidly.
 * Engine je final — privátní metody reflexí (konvence projektu).
 */
class AccountingEngineRulesTest extends TestCase
{
    private const HEAD = [
        'doc_type'          => 'invno',
        'doc_kind'          => 11,
        'doc_currency'      => 'czk',
        'partner'           => 7,
        'payment_reference' => '20260042',
        'specific_symbol'   => null,
        'constant_symbol'   => null,
        'due_date'          => '2026-07-10',
        'accounting_date'   => '2026-06-15',
        'doc_text'          => 'Faktura',
        'total_amount_dom'  => 1210.0,
        'total_amount'      => 1210.0,
    ];

    /**
     * Předpis: tržby 602 (řetěz masek), pohledávky 311, zálohy přijaté jako
     * standardní předpis (bez DPH holá 324, s DPH řetěz 3249 → 324), přesný
     * účet 261100.
     */
    private const RULES = [
        'accounts' => [
            ['cat' => 'revenue', 'accountMask' => ['602', '6']],
            ['cat' => 'receivables', 'accountMask' => '311'],
            ['cat' => 'advances.received', 'accountMask' => '324', 'query' => ['vat_amount' => 0]],
            ['cat' => 'advances.received', 'accountMask' => ['3249', '324']],
            ['cat' => 'cash.transit', 'accountMask' => '261100'],
        ],
    ];

    /** @param list<array<string, mixed>> $rules řádky pravidel (s aliasy cílového účtu) */
    private function engine(array $rules): AccountingEngine
    {
        $db = $this->createMock(\Dibi\Connection::class);
        // Maska → první analytika: doplnění nulami (602 → 602000, 3249 → 324900);
        // jiné dotazy (účet položky podle id) → 602000.
        $db->method('fetch')->willReturnCallback(static fn (string $sql, mixed $arg = null): \Dibi\Row => new \Dibi\Row([
            'id' => 1, 'number' => is_string($arg) ? str_pad($arg, 6, '0') : '602000', 'docState' => 40,
        ]));
        $db->method('fetchAll')->willReturn([]);
        $config = $this->createMock(ConfigRuntime::class);
        $config->method('cfgItem')->willReturn(null);

        $engine = new AccountingEngine($db, $config);
        (new \ReflectionProperty(AccountingEngine::class, 'rulesCache'))->setValue($engine, self::RULES);
        // maskResolver vzniká až v accountDocument.
        (new \ReflectionProperty(AccountingEngine::class, 'maskResolver'))->setValue($engine, new AccountMaskResolver($db));
        (new \ReflectionProperty(AccountingEngine::class, 'ruleSet'))
            ->setValue($engine, AccountingRuleSet::fromRows($rules, AccountingRuleMatcherTest::CONDITIONS));
        (new \ReflectionProperty(AccountingEngine::class, 'items'))
            ->setValue($engine, [42 => ['id' => 42, 'item_kind' => 5]]);
        return $engine;
    }

    /** @return array<string, mixed> */
    private static function rule(int $id, string $synthetic, int $account, string $number, array $conditions = [], array $extra = []): array
    {
        return array_merge([
            'id' => $id, 'synthetic' => $synthetic, 'account' => $account, 'docState' => 40,
            '_account_number' => $number, '_account_state' => 40,
            '_account_valid_from' => null, '_account_valid_to' => null,
        ], $conditions, $extra);
    }

    private function invoke(AccountingEngine $engine, string $method, mixed ...$args): mixed
    {
        return (new \ReflectionMethod(AccountingEngine::class, $method))->invoke($engine, ...$args);
    }

    /** @return list<string> */
    private function codes(AccountingEngine $engine): array
    {
        return array_column((new \ReflectionProperty(AccountingEngine::class, 'messages'))->getValue($engine), 'code');
    }

    /** @return list<array<string, mixed>> */
    private function rowLines(AccountingEngine $engine, array $step, array $rows): array
    {
        return $this->invoke($engine, 'buildRowLines', $step, self::HEAD, $rows);
    }

    private static function row(int $id, int $item, float $amount = 1000.0): array
    {
        return ['id' => $id, 'item' => $item, 'operation' => 'sale.services', 'description' => 'Služba',
                'vat_base_dom' => $amount, 'vat_base' => $amount];
    }

    private const REVENUE_STEP = ['src' => 'rows', 'cat' => 'revenue', 'side' => 1];

    public function testRuleOfSyntheticReplacesMask(): void
    {
        $engine = $this->engine([self::rule(5, '602', 20, '602006', ['item_kind' => 5])]);
        $lines = $this->rowLines($engine, self::REVENUE_STEP, [self::row(1, 42), self::row(2, 43)]);

        $this->assertSame('602006', $lines[0]['account_number']);
        $this->assertSame(20, $lines[0]['account']);
        $this->assertSame(5, $lines[0]['rule']);
        $this->assertSame('602000', $lines[1]['account_number'], 'položka jiného druhu → maska');
        $this->assertNull($lines[1]['rule'] ?? null);
        $this->assertSame([], $this->codes($engine));
    }

    public function testSyntheticIsFromFirstMaskEvenToOtherSynthetic(): void
    {
        // 6?? v řetězu nehraje roli; pravidlo 604 se na krok tržeb 602 neuplatní.
        $engine = $this->engine([self::rule(5, '604', 20, '604001')]);
        $this->assertSame('602000', $this->rowLines($engine, self::REVENUE_STEP, [self::row(1, 42)])[0]['account_number']);

        // Cíl smí ležet pod jinou syntetikou téže povahy (311 → 315300).
        $engine = $this->engine([self::rule(6, '311', 30, '315300', ['partner' => 7])]);
        $line = $this->invoke($engine, 'buildHeadLines', ['src' => 'head', 'cat' => 'receivables', 'col' => 'total', 'side' => 0], self::HEAD)[0];
        $this->assertSame('315300', $line['account_number']);
        $this->assertSame(6, $line['rule']);
    }

    public function testHeadLineIgnoresRowConditions(): void
    {
        $engine = $this->engine([
            self::rule(5, '311', 20, '311100', ['item' => 42]),
            self::rule(6, '311', 30, '315300', ['doc_kind' => 11]),
        ]);
        $line = $this->invoke($engine, 'buildHeadLines', ['src' => 'head', 'cat' => 'receivables', 'col' => 'total', 'side' => 0], self::HEAD)[0];
        $this->assertSame(6, $line['rule']);
    }

    public function testAccountSrcStepsDoNotUseRules(): void
    {
        $engine = $this->engine([self::rule(5, '602', 20, '602006')]);
        $line = $this->rowLines($engine, ['src' => 'rows', 'accountSrc' => 'item', 'side' => 1], [self::row(1, 42)]);
        $this->assertNull($line[0]['rule'] ?? null);
    }

    public function testInvalidRuleAccountIsErrorWithoutMaskFallback(): void
    {
        foreach ([
            'smazaný účet'   => ['_account_state' => 90],
            'chybí účet'     => ['_account_number' => null, '_account_state' => null],
            'platnost účtu'  => ['_account_valid_to' => '2026-05-31'],
        ] as $label => $extra) {
            $engine = $this->engine([self::rule(5, '602', 20, '602006', [], $extra)]);
            $line = $this->rowLines($engine, self::REVENUE_STEP, [self::row(1, 42)])[0];
            $this->assertTrue($line['is_error'], $label);
            $this->assertSame(5, $line['rule'], $label);
            $this->assertNull($line['account'], $label);
            $this->assertSame(['rule_account_invalid'], $this->codes($engine), $label);
        }

        // Archivní účet se dohledá (přeúčtování starých dokladů).
        $engine = $this->engine([self::rule(5, '602', 20, '602006', [], ['_account_state' => 70])]);
        $this->assertFalse($this->rowLines($engine, self::REVENUE_STEP, [self::row(1, 42)])[0]['is_error']);
    }

    public function testGroupedLinesKeepRuleOnlyWhenSame(): void
    {
        $engine = $this->engine([self::rule(5, '602', 20, '602006')]);
        $lines = $this->rowLines($engine, self::REVENUE_STEP, [self::row(1, 42), self::row(2, 43)]);
        $grouped = $this->invoke($engine, 'groupLines', $lines);
        $this->assertCount(1, $grouped);
        $this->assertSame(5, array_values($grouped)[0]['rule']);

        $engine = $this->engine([self::rule(5, '602', 1, '602000', ['item' => 42])]);
        $lines = $this->rowLines($engine, self::REVENUE_STEP, [self::row(1, 42), self::row(2, 43)]);
        $this->assertSame([5, null], [$lines[0]['rule'], $lines[1]['rule'] ?? null], 'týž účet — z pravidla a z masky');
        $grouped = $this->invoke($engine, 'groupLines', $lines);
        $this->assertCount(1, $grouped);
        $this->assertNull(array_values($grouped)[0]['rule']);
    }

    public function testDefaultRuleAppliesToBareSyntheticMask(): void
    {
        $engine = $this->engine([self::rule(5, '602', 20, '602099')]);
        $line = $this->rowLines($engine, self::REVENUE_STEP, [self::row(1, 42)])[0];
        $this->assertSame('602099', $line['account_number']);
        $this->assertSame(5, $line['rule']);
    }

    public function testDefaultRuleSkipsLongerMaskButConditionalRuleApplies(): void
    {
        $step = ['src' => 'rows', 'cat' => 'advances.received', 'side' => 0];
        $withVat = self::row(1, 42) + ['vat_amount' => 210.0];
        $withoutVat = self::row(2, 42) + ['vat_amount' => 0];

        // Výchozí pravidlo 324: záloha s DPH (maska 3249) zůstává na masce,
        // záloha bez DPH (holá 324) jde na cíl pravidla.
        $engine = $this->engine([self::rule(5, '324', 20, '324100')]);
        $lines = $this->rowLines($engine, $step, [$withVat, $withoutVat]);
        $this->assertSame('324900', $lines[0]['account_number']);
        $this->assertNull($lines[0]['rule'] ?? null);
        $this->assertSame('324100', $lines[1]['account_number']);
        $this->assertSame(5, $lines[1]['rule']);

        // Pravidlo 324 s podmínkou platí i pro masku 3249 (U12).
        $engine = $this->engine([self::rule(6, '324', 30, '324500', ['item' => 42])]);
        $lines = $this->rowLines($engine, $step, [$withVat, $withoutVat]);
        $this->assertSame(['324500', '324500'], array_column($lines, 'account_number'));
        $this->assertSame([6, 6], array_column($lines, 'rule'));
    }

    public function testDefaultRuleDoesNotOverrideExactAccount(): void
    {
        $engine = $this->engine([self::rule(5, '261', 20, '261900')]);
        $line = $this->invoke($engine, 'buildHeadLines', ['src' => 'head', 'cat' => 'cash.transit', 'col' => 'total', 'side' => 0], self::HEAD)[0];
        $this->assertSame('261100', $line['account_number']);
        $this->assertNull($line['rule'] ?? null);
    }

    public function testNoRulesKeepsMask(): void
    {
        $engine = $this->engine([]);
        $line = $this->rowLines($engine, self::REVENUE_STEP, [self::row(1, 42)])[0];
        $this->assertSame('602000', $line['account_number']);
        $this->assertNull($line['rule'] ?? null);
    }
}
