<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Base\Persons;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Module\Base\Persons\PersonsViewer;

class PersonsViewerTest extends TestCase
{
    public function testToolbarOnEmptySelectionIncludesImportFromRegistry(): void
    {
        $db = $this->createMock(DataSourceConnection::class);
        $viewer = new PersonsViewer($db, 'base_persons_persons');

        $actions = $viewer->getToolbarActions(null);

        $ids = array_column($actions, 'id');
        $this->assertContains('create', $ids);
        $this->assertContains('import_from_registry', $ids);

        $registryAction = $actions[array_search('import_from_registry', $ids, true)];
        $this->assertSame('From registry', $registryAction['label'], 'falls back to English label without compiled config');
        $this->assertSame('secondary', $registryAction['variant']);
        $this->assertSame('cloud-download', $registryAction['icon'] ?? null);
    }

    /** Lišta nese akce seznamu a výběrem řádku se nemění (#213 D196, D197). */
    public function testToolbarIsTheSameWithAndWithoutSelectedRow(): void
    {
        $db = $this->createMock(DataSourceConnection::class);
        $viewer = new PersonsViewer($db, 'base_persons_persons');

        $list = $viewer->getToolbarActions(null);
        $selected = $viewer->getToolbarActions(['id' => 42, 'full_name' => 'Acme']);

        $this->assertSame(['create', 'edit', 'import_from_registry'], array_column($list, 'id'));
        $this->assertSame($list, $selected, 'registry import is a list-level action — a selected row must not hide it');
    }
}
