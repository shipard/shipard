<?php
declare(strict_types=1);

namespace Shipard\Tests\Unit\Core\Viewer;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Viewer\ViewerTabs;

/**
 * Záložky vieweru s počty (#225 D10): tvar počtů pro odpověď, výběr první
 * neprázdné záložky a práce s filtrem aktivní záložky.
 */
class ViewerTabsTest extends TestCase
{
    private const array TABS = [
        ['id' => 'conflicts', 'label' => 'Conflicts', 'hideEmpty' => true],
        ['id' => 'proposed', 'label' => 'Proposed'],
        ['id' => 'toChoose', 'label' => 'To choose'],
        ['id' => 'other', 'label' => 'Others'],
    ];

    public function testUnknownPlacementFallsBackToBottom(): void
    {
        $this->assertSame('top', ViewerTabs::placement(ViewerTabs::PLACEMENT_TOP));
        $this->assertSame('bottom', ViewerTabs::placement(ViewerTabs::PLACEMENT_BOTTOM));
        $this->assertSame('bottom', ViewerTabs::placement('left'));
    }

    public function testCountsAreAListInTabOrder(): void
    {
        $counts = ViewerTabs::counts(self::TABS, ['other' => 4, 'proposed' => '2991', 'conflicts' => 0, 'ghost' => 9]);

        $this->assertSame([
            ['id' => 'conflicts', 'count' => 0],
            ['id' => 'proposed', 'count' => 2991],
            ['id' => 'other', 'count' => 4],
        ], $counts, 'pořadí záložek, záložka bez počtu chybí, cizí počet se zahodí');
    }

    public function testCountsKeepIntegerIdsAndDropNonNumbers(): void
    {
        $tabs = [['id' => 0, 'label' => 'A'], ['id' => 1, 'label' => 'B'], ['id' => 2, 'label' => 'C']];

        $this->assertSame(
            [['id' => 0, 'count' => 5], ['id' => 2, 'count' => 0]],
            ViewerTabs::counts($tabs, [0 => 5, 1 => 'many', 2 => -3]),
            'seznam, ne mapa — id 0, 1, 2 by se v JSON změnila v pole; záporný počet je nula',
        );
    }

    public function testFirstNonEmptyGoesFromTheLeft(): void
    {
        $this->assertSame('proposed', ViewerTabs::firstNonEmpty(self::TABS, ['conflicts' => 0, 'proposed' => 3, 'toChoose' => 8]));
        $this->assertSame('conflicts', ViewerTabs::firstNonEmpty(self::TABS, ['conflicts' => 1, 'proposed' => 3]));
        $this->assertSame('other', ViewerTabs::firstNonEmpty(self::TABS, ['other' => 2]));
    }

    public function testAllEmptyOpensTheFirstTabThatIsShownEmpty(): void
    {
        $this->assertSame('proposed', ViewerTabs::firstNonEmpty(self::TABS, []), 'Konflikty se prázdné neukazují');
        $this->assertSame(
            'conflicts',
            ViewerTabs::firstNonEmpty([['id' => 'conflicts', 'label' => 'C', 'hideEmpty' => true]], []),
            'jiná záložka není',
        );
        $this->assertNull(ViewerTabs::firstNonEmpty([], ['x' => 1]));
    }

    public function testTabFilterIsRecognisedReplacedAndRemoved(): void
    {
        $filters = [['id' => 'map', 'value' => '7'], ['id' => 'bottomTab', 'value' => 'other']];

        $this->assertTrue(ViewerTabs::requested($filters));
        $this->assertFalse(ViewerTabs::requested([['id' => 'map', 'value' => '7']]));
        $this->assertFalse(ViewerTabs::requested([['id' => 'bottomTab', 'value' => '']]), 'prázdná hodnota záložku neurčuje');
        $this->assertFalse(ViewerTabs::requested([['id' => 'bottomTab', 'value' => ['a']]]));

        $this->assertSame([['id' => 'map', 'value' => '7']], ViewerTabs::withoutTab($filters));
        $this->assertSame(
            [['id' => 'map', 'value' => '7'], ['id' => 'bottomTab', 'value' => 'proposed']],
            ViewerTabs::withTab($filters, 'proposed'),
        );
    }
}
