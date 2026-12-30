<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Imports\Core\Maps;

use PHPUnit\Framework\TestCase;
use Shipard\Module\Imports\Core\Maps\EntryTabs;
use Shipard\Module\Imports\Core\Maps\PendingEntries;

/**
 * Záložky seznamu Položky map (#225 D10): každá položka právě v jedné —
 * predikát i podmínka dotazu ze stejného pravidla.
 */
final class EntryTabsTest extends TestCase
{
    /**
     * @return array<string, mixed>
     */
    private static function row(string $state, ?string $action, int $need = 2, int $present = 1, bool $inputMissing = false): array
    {
        return ['present' => $present, 'need' => $need, 'state' => $state, 'action' => $action, PendingEntries::INPUT_MISSING => $inputMissing ? 1 : 0];
    }

    public function testEveryEntryBelongsToOneTab(): void
    {
        $cases = [
            // Bez rozhodnutí: s návrhem × bez návrhu, podle potřeby.
            [self::row('proposed', 'map'), true, false, EntryTabs::PROPOSED],
            [self::row('proposed', 'create'), true, false, EntryTabs::PROPOSED],
            [self::row('proposed', 'skip'), true, false, EntryTabs::PROPOSED],
            [self::row('proposed', 'map', need: 1), true, false, EntryTabs::PROPOSED],
            [self::row('unmapped', null), true, false, EntryTabs::TO_CHOOSE],
            [self::row('unmapped', null, need: 1), true, false, EntryTabs::TO_CHOOSE],
            [self::row('proposed', 'map', need: 0), true, false, EntryTabs::OTHER],
            [self::row('unmapped', null, need: 0), true, false, EntryTabs::OTHER],
            // Platné rozhodnutí je rozhodnutí i bez potřeby.
            [self::row('approved', 'map'), true, false, EntryTabs::CHOSEN],
            [self::row('approved', 'create'), true, false, EntryTabs::CHOSEN],
            [self::row('approved', 'map', need: 0), true, false, EntryTabs::CHOSEN],
            [self::row('approved', 'skip'), true, false, EntryTabs::SKIPPED],
            [self::row('approved', 'skip', need: 0), true, false, EntryTabs::SKIPPED],
            // Schválené „založit“, které neplatí, se vybírá znovu.
            [self::row('approved', 'create'), false, false, EntryTabs::TO_CHOOSE],
            [self::row('approved', 'create', inputMissing: true), true, false, EntryTabs::TO_CHOOSE],
            [self::row('approved', 'create', need: 0), false, false, EntryTabs::OTHER],
            // Co ve snímku není, je mezi ostatními — i s rozhodnutím.
            [self::row('approved', 'map', present: 0), true, false, EntryTabs::OTHER],
            [self::row('unmapped', null, present: 0), true, false, EntryTabs::OTHER],
            // Konflikt říká plán převodu a má přednost.
            [self::row('approved', 'create'), true, true, EntryTabs::CONFLICTS],
        ];
        foreach ($cases as $i => [$row, $allowsCreate, $conflict, $expected]) {
            $this->assertSame($expected, EntryTabs::of($row, $allowsCreate, $conflict), "případ {$i}");
        }
    }

    public function testOrderStartsWithWhatNeedsAttention(): void
    {
        $this->assertSame(['conflicts', 'proposed', 'toChoose', 'chosen', 'skipped', 'other'], EntryTabs::ORDER);
    }

    public function testConditionOfConflictsUsesOnlyTheGivenIds(): void
    {
        $this->assertSame(['(1 = 0)', []], EntryTabs::condition(EntryTabs::CONFLICTS, 'e', [], []));
        $this->assertSame(['(e.`id` IN %in)', [[7, 9]]], EntryTabs::condition(EntryTabs::CONFLICTS, 'e', [7, '9'], []));
        // Ostatní záložky konflikty vynechávají — položka je jen v jedné.
        foreach (array_slice(EntryTabs::ORDER, 1) as $tab) {
            [$sql, $params] = EntryTabs::condition($tab, 'e', [7], []);
            $this->assertStringStartsWith('(e.`id` NOT IN %in AND ', $sql, $tab);
            $this->assertSame([7], $params[0], $tab);
            // Počet zástupných znaků odpovídá parametrům.
            $this->assertSame(preg_match_all('/%(in|i|s)\b/', $sql), count($params), $tab);
        }
    }

    public function testUnknownTabIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        EntryTabs::condition('unknown', 'e', [], []);
    }

    public function testCountsSqlHasOneColumnPerTab(): void
    {
        [$sql, $params] = EntryTabs::countsSql('e', [], [3], [5 => ['currency']]);
        foreach (EntryTabs::ORDER as $tab) {
            $this->assertStringContainsString(' AS `' . $tab . '`', $sql);
        }
        $this->assertSame(count(EntryTabs::ORDER), substr_count($sql, 'COALESCE(SUM(CASE WHEN'));
        $this->assertSame(preg_match_all('/%(in|i|s)\b/', $sql), count($params));
    }

    /** Výraz se záložkou položky (#225 D24) — tytéž podmínky v pořadí záložek. */
    public function testTabSqlIsACaseOverTheConditionsOfTheTabs(): void
    {
        [$sql, $params] = EntryTabs::tabSql('e', [7], [3], [5 => ['currency']]);

        $this->assertStringStartsWith('CASE WHEN (e.`id` IN %in) THEN %s WHEN ', $sql);
        $this->assertStringEndsWith(' ELSE %s END', $sql);
        $this->assertSame(count(EntryTabs::ORDER), substr_count($sql, ' THEN %s'));
        $this->assertSame(preg_match_all('/%(in|i|s)\b/', $sql), count($params));

        // Každá větev nese podmínku své záložky a hned za ní její id.
        $expected = [];
        foreach (EntryTabs::ORDER as $tab) {
            [$condition, $args] = EntryTabs::condition($tab, 'e', [7], [3], [5 => ['currency']]);
            $this->assertStringContainsString('WHEN ' . $condition . ' THEN %s', $sql, $tab);
            $expected = [...$expected, ...$args, $tab];
        }
        $this->assertSame([...$expected, EntryTabs::OTHER], $params);
    }
}
