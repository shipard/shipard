<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Economy\Pos\Device;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Database\ExtensionDefinition;
use Shipard\Core\Database\TableDefinition;
use Shipard\Core\Database\TableMerger;
use Shipard\Core\Form\ModuleFormTabs;
use Shipard\Core\Module\ModuleExtensionContext;
use Shipard\Core\Utils\JsoncParser;
use Shipard\Module\Economy\Pos\Device\DeviceRegisterFormTab;
use Shipard\Module\Economy\Pos\Device\DeviceSettings;
use Shipard\Tests\Unit\Module\Economy\Pos\PosTestSupport;

/**
 * Záložka Kasa ve formuláři zařízení (#222 U22): select kas nad sloupcem
 * z rozšíření doplňku, který projde pravidly záložky z modulu.
 */
class DeviceRegisterFormTabTest extends TestCase
{
    use PosTestSupport;

    private const ROOT = __DIR__ . '/../../../../../../modules';

    private function deviceDefinition(): TableDefinition
    {
        $table = TableDefinition::fromArray(JsoncParser::parseFile(self::ROOT . '/core/devices/tables/core_devices_devices.jsonc'));
        foreach (['economy/codebooks', 'economy/pos'] as $module) {
            $table = TableMerger::merge($table, ExtensionDefinition::fromArray(
                JsoncParser::parseFile(self::ROOT . '/' . $module . '/extensions/core_devices_devices.jsonc'),
            ));
        }
        return $table;
    }

    /** @param list<array<string, mixed>> $registers */
    private function tab(array $registers): DeviceRegisterFormTab
    {
        $tab = new class extends DeviceRegisterFormTab {
            /** @var list<array<string, mixed>> */
            public array $registers = [];
            public ?int $selected = null;

            protected function loadRegisters(ModuleExtensionContext $context, int $selected): array
            {
                $this->selected = $selected;
                return $this->registers;
            }
        };
        $tab->registers = $registers;
        return $tab;
    }

    private function context(?DataSourceConnection $db = null): ModuleExtensionContext
    {
        return new ModuleExtensionContext(
            DeviceSettings::TABLE,
            $db ?? $this->createMock(DataSourceConnection::class),
            $this->posConfig(),
            null,
            'cs',
            $this->deviceDefinition(),
        );
    }

    public function testExtensionColumnIsEditableByTheTab(): void
    {
        $columns = [];
        foreach ($this->deviceDefinition()->columns as $candidate) {
            $columns[$candidate->id] = $candidate;
        }
        $column = $columns[DeviceSettings::REGISTER_COLUMN] ?? null;

        $this->assertNotNull($column, 'sloupec přidává extension doplňku');
        $this->assertFalse($column->system, 'systémový sloupec by záložka z modulu editovat nesměla');
        $this->assertTrue($column->nullable);
        $this->assertSame('economy_pos_registers', $column->reference);
        $this->assertArrayHasKey(DeviceSettings::CASH_DESK_COLUMN, $columns, 'pokladnu zařízení přidávají číselníky');
    }

    public function testOffersRegistersWithTheirCashDesk(): void
    {
        $tab = $this->tab([
            ['id' => 1, 'name' => 'Bar', 'docState' => 40, 'cash_desk_name' => 'Hlavní'],
            ['id' => 2, 'name' => 'Terasa', 'docState' => 80, 'cash_desk_name' => 'Letní'],
            ['id' => 3, 'name' => 'Nová', 'docState' => 10, 'cash_desk_name' => 'Hlavní'],
            ['id' => 5, 'name' => 'Stará', 'docState' => 70, 'cash_desk_name' => null],
        ]);

        $built = $tab->build(['id' => 9, 'pos_register' => 5], false, $this->context());

        $this->assertNotNull($built);
        $this->assertSame(5, $tab->selected, 'vybraná kasa zůstává v nabídce i v archivu');
        $this->assertSame('Kasa', $built->label);
        $select = $built->sections[0]->columns[0]->elements[0];
        $this->assertSame('select', $select->type);
        $this->assertSame(DeviceSettings::REGISTER_COLUMN, $select->column);
        $this->assertFalse($select->required, 'prázdné pole = obsluha vybírá');
        $this->assertSame(
            [
                ['value' => 1, 'label' => 'Bar — Hlavní'],
                ['value' => 2, 'label' => 'Terasa — Letní'],
                ['value' => 3, 'label' => 'Nová — Hlavní (teď se na ní neprodává)'],
                ['value' => 5, 'label' => 'Stará (teď se na ní neprodává)'],
            ],
            $select->options,
        );
        $this->assertStringContainsString('jinou vybrat nejde', (string) $select->hint);
    }

    public function testTabPassesTheRulesOfModuleFormTabs(): void
    {
        $tab = $this->tab([['id' => 1, 'name' => 'Bar', 'docState' => 40, 'cash_desk_name' => 'Hlavní']]);
        $context = $this->context();
        $built = $tab->build([], false, $context);
        $this->assertNotNull($built);

        // Kontrola, kterou záložce z modulu dělá sběr — výjimka = záložka
        // by se ve formuláři tiše neukázala.
        $check = new \ReflectionMethod(ModuleFormTabs::class, 'check');
        $check->invoke(null, $built, $context);
        $this->addToAssertionCount(1);
    }

    public function testWithoutRegistersThereIsNoTab(): void
    {
        $this->assertNull($this->tab([])->build([], false, $this->context()));
    }

    public function testLoadsRegistersOutsideArchiveAndTrashPlusTheSelectedOne(): void
    {
        $captured = [];
        $db = $this->createMock(DataSourceConnection::class);
        $db->expects($this->once())->method('fetchAll')->willReturnCallback(
            static function (mixed ...$args) use (&$captured): array {
                $captured = $args;
                return [];
            },
        );

        $this->assertNull((new DeviceRegisterFormTab())->build(['pos_register' => '7'], false, $this->context($db)));
        $this->assertStringContainsString('r.[docState] IN %in OR r.[id] = %i', $captured[0]);
        $this->assertSame(['economy_pos_registers', [10, 40, 80], 7], array_slice($captured, 1));
    }
}
