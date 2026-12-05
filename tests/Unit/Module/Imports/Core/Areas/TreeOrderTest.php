<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Imports\Core\Areas;

use PHPUnit\Framework\TestCase;
use Shipard\Module\Imports\Core\Areas\AreaDiff;
use Shipard\Module\Imports\Core\Areas\AreaDiffGroup;
use Shipard\Module\Imports\Core\Areas\AreaDiffItem;
use Shipard\Module\Imports\Core\Areas\PendingReference;
use Shipard\Module\Imports\Core\Areas\TreeOrder;
use Shipard\Module\Imports\Core\Connector\ValueReference;

/**
 * Pořadí zápisu oblasti se stromem (#185 D123): nadřazený řádek před
 * podřízeným, sourozenci v přirozeném pořadí klíče, archivace od listů.
 */
final class TreeOrderTest extends TestCase
{
    private static function pending(string $key): PendingReference
    {
        return new PendingReference(ValueReference::parse(['map' => 'places', 'key' => $key]), $key, $key, 'places', 'places');
    }

    private static function item(AreaDiffGroup $group, string $key, int|PendingReference|null $parent = null, ?int $id = null): AreaDiffItem
    {
        return new AreaDiffItem($group, $key, $key, targetId: $id, key: $key, treeParent: $parent);
    }

    /**
     * @param list<AreaDiffItem> $items
     * @return list<string>
     */
    private static function keys(array $items): array
    {
        return array_map(static fn (AreaDiffItem $item): string => $item->sourceKey, $items);
    }

    public function testParentsAreWrittenBeforeChildrenAndSiblingsInTheNaturalOrderOfKeys(): void
    {
        $create = AreaDiffGroup::Create;
        $diff = new AreaDiff([
            self::item($create, '10.1', self::pending('10')),
            self::item($create, '10'),
            self::item($create, '9.10', self::pending('9')),
            self::item($create, '9.2', self::pending('9')),
            self::item($create, '9'),
            self::item($create, '9.2.1', self::pending('9.2')),
            // Co se nezapisuje, do pořadí nepatří.
            self::item(AreaDiffGroup::Unchanged, 'same', id: 90),
            self::item(AreaDiffGroup::Unresolved, 'open'),
            self::item(AreaDiffGroup::Archive, 'gone', id: 91),
        ]);

        // `9` před `10`, `9.2` před `9.10`; podřízený až za nadřazeným.
        $this->assertSame(['9', '9.2', '9.2.1', '9.10', '10', '10.1'], self::keys(TreeOrder::write($diff)));
    }

    public function testPhasesGoRestoreCreateUpdateUnlessTheParentComesLater(): void
    {
        $diff = new AreaDiff([
            self::item(AreaDiffGroup::Update, 'renamed', id: 1),
            self::item(AreaDiffGroup::Update, 'movedUnderNew', self::pending('new'), 2),
            self::item(AreaDiffGroup::Create, 'new'),
            self::item(AreaDiffGroup::Create, 'underRestored', 5),
            self::item(AreaDiffGroup::Create, 'underDeferred', 6),
            self::item(AreaDiffGroup::Restore, 'restored', id: 5),
            self::item(AreaDiffGroup::Restore, 'underRestored2', 5, 7),
            // Obnovovaný řádek pod právě zakládaným jde až za něj — a jeho podřízený za ním.
            self::item(AreaDiffGroup::Restore, 'deferred', self::pending('new'), 6),
        ]);

        $this->assertSame(
            ['restored', 'underRestored2', 'new', 'deferred', 'underDeferred', 'underRestored', 'movedUnderNew', 'renamed'],
            self::keys(TreeOrder::write($diff)),
        );
    }

    public function testParentBeingUpdatedGoesBeforeItsChild(): void
    {
        $diff = new AreaDiff([
            self::item(AreaDiffGroup::Update, 'a-child', 2, 1),
            self::item(AreaDiffGroup::Update, 'z-parent', id: 2),
            // Nadřazený řádek mimo zapisované položky pořadí neovlivní.
            self::item(AreaDiffGroup::Update, 'b-other', 99, 3),
        ]);

        $this->assertSame(['b-other', 'z-parent', 'a-child'], self::keys(TreeOrder::write($diff)));
    }

    public function testCycleAmongExistingRowsIsStillWritten(): void
    {
        // Řádky, které v cíli jsou, si navzájem dělají nadřazený — odmítne to až dokument.
        $diff = new AreaDiff([
            self::item(AreaDiffGroup::Update, 'b', 1, 2),
            self::item(AreaDiffGroup::Update, 'a', 2, 1),
            self::item(AreaDiffGroup::Update, 'self', 3, 3),
            self::item(AreaDiffGroup::Create, 'new'),
        ]);

        $this->assertSame(['new', 'self', 'a', 'b'], self::keys(TreeOrder::write($diff)));
    }

    public function testArchiveGoesFromTheLeaves(): void
    {
        $archive = AreaDiffGroup::Archive;
        $diff = new AreaDiff([
            self::item($archive, 'building', id: 1),
            self::item($archive, 'floor', 1, 2),
            self::item($archive, 'room10', 2, 3),
            self::item($archive, 'room9', 2, 4),
            // Nadřazený řádek se nearchivuje — položka je mezi archivovanými kořen.
            self::item($archive, 'alone', 99, 5),
            self::item(AreaDiffGroup::Create, 'new'),
        ]);

        $this->assertSame(['room9', 'room10', 'floor', 'alone', 'building'], self::keys(TreeOrder::archive($diff)));
        $this->assertSame([], TreeOrder::archive(new AreaDiff([])));
        $this->assertSame([], TreeOrder::write(new AreaDiff([])));
    }

    public function testArchiveSurvivesACycleInTheData(): void
    {
        $archive = AreaDiffGroup::Archive;
        $diff = new AreaDiff([self::item($archive, 'a', 2, 1), self::item($archive, 'b', 1, 2)]);

        $this->assertCount(2, TreeOrder::archive($diff));
    }
}
