<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Imports\Core\Maps;

use PHPUnit\Framework\TestCase;
use Shipard\Module\Imports\Core\Areas\MergeWarning;
use Shipard\Module\Imports\Core\Maps\MergedGroup;
use Shipard\Module\Imports\Core\Maps\MergedTargets;

/**
 * Položky mapy mířící na jeden cíl (#225 D13): složení skupin, skupina
 * ponechaná sloučená a věta upozornění z plánu.
 */
class MergedTargetsTest extends TestCase
{
    /** @return array<string, mixed> */
    private static function entry(int $id, string $key, string $target): array
    {
        return ['id' => $id, 'source_key' => $key, 'target_ref' => $target];
    }

    public function testGroupsHaveTwoOrMoreEntriesAndTheBiggestComesFirst(): void
    {
        $rows = [
            self::entry(1, '602100', '@602100'),
            self::entry(2, '602200', '@602100'),
            self::entry(3, '602010', '@602100'),
            self::entry(4, '311100', '@311000'),
            self::entry(5, '311200', '@311000'),
            self::entry(6, '501100', '@501000'),
        ];
        $groups = MergedTargets::compose($rows, []);

        $this->assertSame(['@602100', '@311000'], array_map(static fn (MergedGroup $group): string => $group->targetRef, $groups));
        $this->assertSame([3, 2], array_map(static fn (MergedGroup $group): int => $group->count(), $groups));
        // Položky skupiny jdou podle klíče zdroje.
        $this->assertSame(['602010', '602100', '602200'], $groups[0]->sourceKeys());
        $this->assertTrue($groups[0]->has(2));
        $this->assertFalse($groups[0]->has(4));
        // Stejně velké skupiny řadí cíl.
        $this->assertSame(
            ['@311000', '@501000'],
            array_map(
                static fn (MergedGroup $group): string => $group->targetRef,
                MergedTargets::compose([...array_slice($rows, 3), self::entry(7, '501200', '@501000')], []),
            ),
        );
    }

    public function testAGroupLeftMergedComesBackOnlyWithANewEntry(): void
    {
        $rows = [
            self::entry(1, '602100', '@602100'),
            self::entry(2, '602200', '@602100'),
        ];
        $this->assertCount(1, MergedTargets::compose($rows, []));
        // Skupina, kterou někdo nechal sloučenou, se neukazuje — ani když z ní položka ubude.
        $kept = ['@602100' => ['602100', '602200', '602300']];
        $this->assertSame([], MergedTargets::compose($rows, $kept));
        // Přibude položka — upozornění je zpátky.
        $this->assertCount(1, MergedTargets::compose([...$rows, self::entry(3, '602400', '@602100')], $kept));
        // Ponechání jiného cíle se skupiny netýká.
        $this->assertCount(1, MergedTargets::compose($rows, ['@311000' => ['602100', '602200']]));
    }

    public function testKeptReadsTheColumnOfTheMap(): void
    {
        $this->assertSame([], MergedTargets::kept([]));
        $this->assertSame([], MergedTargets::kept(['merge_ok' => 'not json']));
        $this->assertSame(
            ['@602100' => ['602100', '602200']],
            MergedTargets::kept(['merge_ok' => '{"@602100": ["602100", "602200"], "@1": "x"}']),
        );
        // Sloupec už dekódovaný (řádek z úložiště).
        $this->assertSame(['@1' => ['7']], MergedTargets::kept(['merge_ok' => ['@1' => [7]]]));
    }

    public function testWarningOfThePlanGivesTheSentence(): void
    {
        $this->assertNull(MergeWarning::fromArray(null, 'accounts'));
        $this->assertNull(MergeWarning::fromArray(false, 'accounts'));
        $fallback = 'Entries that merge into {target}: {count}.';
        // Bez věty v plánu platí obecná věta doplňku.
        $this->assertSame('Entries that merge into 602100 Tržby: 14.', MergeWarning::fromArray(true, 'accounts')?->sentence(14, '602100 Tržby', 'cs', $fallback));

        $warning = MergeWarning::fromArray([
            'notice' => '{count, plural, one {# účet se sloučí} few {# účty se sloučí} other {# účtů se sloučí}} do {target}. V účetnictví je pak nerozlišíš.',
        ], 'accounts');
        $this->assertSame('14 účtů se sloučí do 602100 Tržby. V účetnictví je pak nerozlišíš.', $warning?->sentence(14, '602100 Tržby', 'cs', $fallback));
        $this->assertSame('2 účty se sloučí do 311000. V účetnictví je pak nerozlišíš.', $warning?->sentence(2, '311000', 'cs', $fallback));

        foreach ([
            "must be true or an object with 'notice'" => 'yes',
            'has unknown keys: label' => ['notice' => 'x', 'label' => 'y'],
            "needs a non-empty 'notice'" => ['notice' => ' '],
        ] as $message => $invalid) {
            try {
                MergeWarning::fromArray($invalid, 'accounts');
                $this->fail("warnMerge must be refused: {$message}");
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString("area 'accounts': 'warnMerge' {$message}", $e->getMessage());
            }
        }
    }
}
