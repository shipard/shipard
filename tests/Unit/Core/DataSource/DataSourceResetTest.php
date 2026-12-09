<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Core\DataSource;

use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\DataSource\DataSourceReset;
use Shipard\Core\DataSource\ResetPlan;
use Shipard\Core\Module\ModulePathResolver;

/**
 * Plán a provedení resetu zdroje dat (#185 U5) — pravidla sdílená příkazem
 * `ds-reset` a úlohami Přestavět z rozhodnutí a Začít od začátku. Výpis a potvrzení hlídá
 * `DsResetCommandTest`.
 */
class DataSourceResetTest extends TestCase
{
    private string $tempDir;
    private string $modulesPath;
    private string $dsDir;
    private DataSourceConnection&MockObject $db;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/shpd_ds_reset_service_' . uniqid();
        $this->modulesPath = $this->tempDir . '/modules';
        $this->dsDir = $this->tempDir . '/ds';
        mkdir($this->dsDir, 0755, true);
        $this->db = $this->createMock(DataSourceConnection::class);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->tempDir));
    }

    /** @param array<string, mixed> $extra */
    private function declareModule(string $id, array $extra): void
    {
        $dir = $this->modulesPath . '/' . str_replace('.', '/', $id);
        mkdir($dir, 0755, true);
        file_put_contents($dir . '/module.jsonc', json_encode($extra + [
            'id' => $id, 'name' => $id, 'dependencies' => [], 'tables' => [], 'extensions' => [], 'config' => [],
        ]));
    }

    /**
     * @param list<string> $activeModules
     * @param list<string> $tables tabulky v databázi
     */
    private function reset(array $activeModules, array $tables): DataSourceReset
    {
        $config = $this->createMock(DataSourceConfig::class);
        $config->method('getModules')->willReturn($activeModules);
        $config->method('getDataSourceDir')->willReturn($this->dsDir);
        $this->db->method('getAllTableNames')->willReturn($tables);

        return DataSourceReset::forDataSource($config, $this->db, new ModulePathResolver([$this->modulesPath]));
    }

    public function testPlanKeepsTheTablesDeclaredByActiveModulesAndDropsTheRest(): void
    {
        $this->declareModule('test.unit', ['tables' => ['users', 'missing_in_db'], 'keepOnReset' => ['users', 'missing_in_db']]);
        $this->declareModule('test.inactive', ['tables' => ['docs'], 'keepOnReset' => ['docs']]);

        $plan = $this->reset(['test.unit'], ['users', 'docs', 'orphan'])->plan();

        $this->assertSame(['users'], $plan->keep, 'jen existující tabulky');
        $this->assertSame(['docs', 'orphan'], $plan->drop, 'keepOnReset neaktivního modulu neplatí; abecedně');
        $this->assertSame([], $plan->clearSettings);
        $this->assertFalse($plan->cleansAttachments);
        $this->assertFalse($plan->isEmpty());
    }

    public function testPlanKeepsExtraTablesOfTheCaller(): void
    {
        $this->declareModule('test.unit', ['tables' => ['users'], 'keepOnReset' => ['users']]);

        $plan = $this->reset(['test.unit'], ['users', 'docs', 'items'])->plan(['items']);

        $this->assertSame(['items', 'users'], $plan->keep);
        $this->assertSame(['docs'], $plan->drop);
    }

    public function testPlanWithNothingToDropIsEmpty(): void
    {
        $this->declareModule('test.unit', ['tables' => ['users'], 'keepOnReset' => ['users']]);

        $plan = $this->reset(['test.unit'], ['users'])->plan();

        $this->assertTrue($plan->isEmpty());
        $this->assertSame(['users'], $plan->keep);
    }

    public function testPlanClearsSettingsOfDroppedTablesOnly(): void
    {
        $this->declareModule('test.unit', [
            'tables' => ['core_system_settings', 'kept', 'series'],
            'keepOnReset' => ['core_system_settings', 'kept'],
            'clearSettingsOnReset' => [
                ['key' => 'test.unit.seriesId', 'table' => 'series'],
                ['key' => 'test.unit.keptRef', 'table' => 'kept'],
                ['key' => 'test.unit.aSeriesId', 'table' => 'series'],
            ],
        ]);

        $plan = $this->reset(['test.unit'], ['core_system_settings', 'kept', 'series'])->plan();

        $this->assertSame(
            ['test.unit.aSeriesId' => 'series', 'test.unit.seriesId' => 'series'],
            $plan->clearSettings,
            'klíč zachované tabulky zůstává; řazeno podle klíče',
        );
    }

    public function testPlanClearsNoSettingsWhenTheSettingsTableIsMissingOrDropped(): void
    {
        $declaration = ['tables' => ['series'], 'clearSettingsOnReset' => [['key' => 'test.unit.seriesId', 'table' => 'series']]];
        $this->declareModule('test.unit', $declaration);

        // Tabulka nastavení se maže s ostatními — není co čistit zvlášť.
        $this->assertSame([], $this->reset(['test.unit'], ['core_system_settings', 'series'])->plan()->clearSettings);
    }

    public function testPlanCleansAttachmentsOnlyWhenTheirTableIsDropped(): void
    {
        $this->declareModule('test.unit', ['tables' => ['users'], 'keepOnReset' => ['users']]);
        $reset = $this->reset(['test.unit'], ['users', 'core_attachments_files']);

        $this->assertTrue($reset->plan()->cleansAttachments);
        $this->assertFalse($reset->plan(['core_attachments_files'])->cleansAttachments);
    }

    public function testUnknownModuleIsReportedAsAnError(): void
    {
        $this->declareModule('test.unit', []);

        $reset = $this->reset(['test.unit', 'test.gone'], ['docs']);

        $this->assertNotSame([], $reset->moduleErrors);
        $this->assertStringContainsString('test.gone', implode("\n", $reset->moduleErrors));
    }

    public function testExecuteDropsTablesThenClearsSettingsAndAttachmentFolders(): void
    {
        mkdir($this->dsDir . '/att/2026/11', 0755, true);
        file_put_contents($this->dsDir . '/att/2026/11/a.pdf', 'x');
        mkdir($this->dsDir . '/cache/thumbnails/ab', 0755, true);
        file_put_contents($this->dsDir . '/cache/thumbnails/ab/t.jpg', 'x');
        mkdir($this->dsDir . '/raw/src', 0755, true);
        file_put_contents($this->dsDir . '/raw/src/keep.txt', 'x');

        $events = [];
        $this->db->method('executeSQL')->willReturnCallback(function (string $sql) use (&$events): void {
            $events[] = $sql;
        });
        $this->db->method('deleteWhere')->willReturnCallback(function (string $table, string $where, mixed ...$params) use (&$events): void {
            $events[] = 'delete ' . $table . ' ' . implode(',', array_map('strval', $params));
        });

        $reset = new DataSourceReset($this->db, [], $this->dsDir);
        $reset->execute(new ResetPlan(['users'], ['docs', 'core_attachments_files'], ['test.unit.seriesId' => 'docs'], true));

        $this->assertSame('DROP TABLE IF EXISTS `docs`, `core_attachments_files`', $events[0]);
        $this->assertCount(2, $events);
        $this->assertStringContainsString('test.unit.seriesId', $events[1]);

        $this->assertDirectoryExists($this->dsDir . '/att');
        $this->assertSame([], array_diff(scandir($this->dsDir . '/att'), ['.', '..']));
        $this->assertSame([], array_diff(scandir($this->dsDir . '/cache/thumbnails'), ['.', '..']));
        $this->assertFileExists($this->dsDir . '/raw/src/keep.txt', 'surová vrstva reset přežije');
    }

    public function testExecuteOfAnEmptyPlanTouchesNothing(): void
    {
        mkdir($this->dsDir . '/att', 0755, true);
        file_put_contents($this->dsDir . '/att/a.pdf', 'x');
        $this->db->expects($this->never())->method('executeSQL');
        $this->db->expects($this->never())->method('deleteWhere');

        (new DataSourceReset($this->db, [], $this->dsDir))->execute(new ResetPlan(['users'], [], [], false));

        $this->assertFileExists($this->dsDir . '/att/a.pdf');
    }

    public function testEstimateRowsSumsTheStatisticsOfDroppedTables(): void
    {
        $this->db->method('fetchAll')->willReturn([
            ['table_name' => 'docs', 'table_rows' => 1200],
            ['table_name' => 'items', 'table_rows' => '34'],
            ['table_name' => 'users', 'table_rows' => 5],
        ]);
        $reset = new DataSourceReset($this->db, [], $this->dsDir);

        $this->assertSame(1234, $reset->estimateRows(new ResetPlan(['users'], ['docs', 'items'], [], false)));
    }

    public function testEstimateRowsIsNullWhenTheDatabaseCannotBeAsked(): void
    {
        $this->db->method('fetchAll')->willThrowException(new \RuntimeException('no access'));
        $reset = new DataSourceReset($this->db, [], $this->dsDir);

        $this->assertNull($reset->estimateRows(new ResetPlan([], ['docs'], [], false)));
        $this->assertSame(0, $reset->estimateRows(new ResetPlan(['users'], [], [], false)), 'prázdný plán se databáze neptá');
    }
}
