<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Economy\Accounting\Reaccount;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shipard\Module\Economy\Accounting\Reaccount\ReaccountFilter;

/** Výběr hromadného přeúčtování (#197 U23): povinný filtr, platnost pravidla. */
class ReaccountFilterTest extends TestCase
{
    public function testAtLeastOneFilterIsRequired(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new ReaccountFilter();
    }

    /** @return iterable<string, array{0: array<string, mixed>}> */
    public static function invalidFilters(): iterable
    {
        yield 'date' => [['from' => '2026-13-01']];
        yield 'date format' => [['to' => '1. 1. 2026']];
        yield 'synthetic' => [['synthetic' => '60']];
        yield 'synthetic letters' => [['synthetic' => 'abc']];
        yield 'rule' => [['ruleId' => 0]];
        yield 'series' => [['series' => [0]]];
        yield 'doc type' => [['docTypes' => [' ']]];
    }

    /** @param array<string, mixed> $args */
    #[DataProvider('invalidFilters')]
    public function testInvalidValuesAreRejected(array $args): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new ReaccountFilter(...$args);
    }

    public function testSingleFilterIsEnough(): void
    {
        $this->assertSame('602', (new ReaccountFilter(synthetic: '602'))->synthetic);
        $this->assertSame(['invno'], (new ReaccountFilter(docTypes: ['invno']))->docTypes);
        $this->assertSame('2026-01-01', (new ReaccountFilter(from: '2026-01-01'))->from);
    }

    public function testRuleBringsSyntheticAndValidity(): void
    {
        $filter = ReaccountFilter::fromRule(['id' => 7, 'synthetic' => '602', 'valid_from' => '2026-01-01', 'valid_to' => null]);

        $this->assertSame(7, $filter->ruleId);
        $this->assertSame('602', $filter->synthetic);
        $this->assertSame('2026-01-01', $filter->from);
        $this->assertNull($filter->to);
        $this->assertFalse($filter->emptyPeriod());
    }

    public function testRuleValidityIntersectsWithPeriod(): void
    {
        $rule = ['id' => 7, 'synthetic' => '602', 'valid_from' => new \DateTimeImmutable('2026-03-01'), 'valid_to' => '2026-06-30'];

        $filter = ReaccountFilter::fromRule($rule, '2026-01-01', '2026-12-31', ['invni'], [4]);
        $this->assertSame('2026-03-01', $filter->from);
        $this->assertSame('2026-06-30', $filter->to);
        $this->assertSame(['invni'], $filter->docTypes);
        $this->assertSame([4], $filter->series);

        $narrow = ReaccountFilter::fromRule($rule, '2026-04-01', '2026-05-31');
        $this->assertSame('2026-04-01', $narrow->from);
        $this->assertSame('2026-05-31', $narrow->to);

        $outside = ReaccountFilter::fromRule($rule, '2026-07-01');
        $this->assertTrue($outside->emptyPeriod(), 'období mimo platnost pravidla nevybere nic');
    }
}
