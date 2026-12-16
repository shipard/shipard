<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Hosting\Core\DsUsers;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Database\TableDefinition;
use Shipard\Core\Document\ValidationError;
use Shipard\Core\Module\ModuleLoader;
use Shipard\Core\Utils\JsoncParser;
use Shipard\Module\Hosting\Core\DsUsers\DsUserLinkDocument;
use Shipard\Module\Hosting\Core\DsUsersViewer;
use Shipard\Tests\Fixtures\Module\Hosting\InMemoryHostingServerDb;

/**
 * Vazby portálu se ručně nezakládají ani nemění (#44 D13): generické CRUD
 * zavírá `systemManaged`, cestu formuláře dokument a viewer nic nenabízí.
 */
class DsUserLinkDocumentTest extends TestCase
{
    private const MODULE_PATH = '/modules/hosting/core';

    public function testDocumentRefusesEverySave(): void
    {
        $doc = new DsUserLinkDocument();

        foreach ([
            ['user' => 1, 'data_source' => 2, 'role' => 'admin'],
            ['id' => 5, 'role' => 'member'],
            ['id' => 5, 'docState' => 80],
        ] as $data) {
            $result = $doc->validate($data);

            $this->assertFalse($result->isValid());
            $error = $result->getErrors()[0];
            $this->assertSame(ValidationError::FIELD_FORM, $error->column);
            $this->assertSame('system_managed', $error->code);
        }
    }

    public function testDocumentRefusesDelete(): void
    {
        $this->expectException(\LogicException::class);

        (new DsUserLinkDocument())->beforeDelete(['id' => 5]);
    }

    public function testTableIsSystemManagedAndCarriesLeaveColumns(): void
    {
        $def = TableDefinition::fromArray(JsoncParser::parseFile(
            dirname(__DIR__, 6) . self::MODULE_PATH . '/tables/hosting_core_ds_users.jsonc',
        ));

        $this->assertTrue($def->systemManaged, 'generické CRUD nesmí vazbu založit ani smazat');
        $this->assertTrue($def->adminOnly);

        $columns = [];
        foreach ($def->columns as $column) {
            $columns[$column->id] = $column;
        }
        foreach (['leave_requested_at', 'leave_error'] as $id) {
            $this->assertArrayHasKey($id, $columns);
            $this->assertTrue($columns[$id]->nullable);
            $this->assertTrue($columns[$id]->system, "{$id} zapisuje jen portál a agent");
        }
    }

    public function testDataSourcesCarryTheSnapshotStamp(): void
    {
        $def = TableDefinition::fromArray(JsoncParser::parseFile(
            dirname(__DIR__, 6) . self::MODULE_PATH . '/tables/hosting_core_data_sources.jsonc',
        ));

        foreach ($def->columns as $column) {
            if ($column->id === 'users_synced_at') {
                $this->assertSame('datetime', $column->type);
                $this->assertTrue($column->nullable);
                $this->assertTrue($column->system);
                return;
            }
        }
        $this->fail('hosting_core_data_sources nemá sloupec users_synced_at');
    }

    public function testModuleRegistersTheDocumentAndNoForm(): void
    {
        $module = ModuleLoader::loadModule(dirname(__DIR__, 6) . self::MODULE_PATH);

        $documents = array_column($module->documentClasses, 'class', 'table');
        $this->assertSame(DsUserLinkDocument::class, $documents['hosting_core_ds_users'] ?? null);

        // Bez registrovaného formuláře by vazbu otevřel automatický formulář —
        // jeho uložení zastaví dokument, viewer ho ani nenabízí.
        $this->assertNotContains('hosting_core_ds_users', array_column($module->forms, 'table'));
    }

    public function testViewerOffersNoToolbarActions(): void
    {
        $viewer = new DsUsersViewer(InMemoryHostingServerDb::create(), 'hosting_core_ds_users');

        $this->assertSame([], $viewer->getToolbarActions(null));
        $this->assertSame([], $viewer->getToolbarActions(['id' => 1]));
    }
}
