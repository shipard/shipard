<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Imports\Core\Status;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Status\StatusContext;
use Shipard\Core\Status\StatusItem;
use Shipard\Core\Status\StatusItemCollector;
use Shipard\Module\Imports\Core\Raw\RawRegistry;
use Shipard\Module\Imports\Core\Status\ConversionStatusProvider;
use Shipard\Tests\Fixtures\Core\Config\ConfigRuntimeFactory;

/**
 * Položka stavového řádku „Převod dat“ (#185 D36, D42): bez tabulek a bez
 * probíhajícího převodu nic, jinak jedna položka pro všechny přihlášené
 * s akcí do přehledu převodu jen pro správce. Které zdroje převod vedou
 * (otevřený s aktivním snímkem, ne zamčený), hlídá integrační
 * `ConversionStatusItemTest` nad skutečnou evidencí.
 */
final class ConversionStatusProviderTest extends TestCase
{
    private const TABLES = [RawRegistry::SOURCES => true, RawRegistry::SNAPSHOTS => true];

    public function testWithoutTheTablesNothingIsQueried(): void
    {
        $db = $this->createMock(DataSourceConnection::class);
        $db->expects($this->never())->method('fetchAll');

        $this->assertSame([], $this->collect($db, tables: []));
        $this->assertSame([], $this->collect($db, tables: [RawRegistry::SOURCES => true]));
    }

    public function testNoConvertingSourceGivesNoItem(): void
    {
        $this->assertSame([], $this->collect($this->db([])));
        $this->assertSame([], $this->collect($this->db([]), isAdmin: true));
    }

    public function testTheSourcesComeFromOneQuery(): void
    {
        $db = $this->createMock(DataSourceConnection::class);
        $db->expects($this->once())->method('fetchAll')->willReturn([['id' => 7, 'code' => 'testSystem-a1']]);
        $db->expects($this->never())->method('fetchRow');
        $db->expects($this->never())->method('fetchSingle');

        $this->assertCount(1, $this->collect($db, isAdmin: true));
    }

    public function testOneSourceGivesTheItemWithItsCode(): void
    {
        $items = $this->collect($this->db([['id' => 7, 'code' => 'testSystem-a1']]));

        $this->assertCount(1, $items);
        $item = $items[0];
        $this->assertSame(
            ['imports.core.conversion', 'dataSource', 'info', 'cloud-download', 'Data conversion'],
            [$item->id, $item->group, $item->tone, $item->icon, $item->label],
        );
        $this->assertStringContainsString('(source testSystem-a1)', $item->text);
        $this->assertStringContainsString('Settings (chart of accounts, cost centers, bank accounts, fiscal years) stay.', $item->text);
        $this->assertNull($item->progress);
    }

    public function testMoreSourcesGiveOneItemWithTheirCount(): void
    {
        $items = $this->collect($this->db([
            ['id' => 7, 'code' => 'testSystem-a1'],
            ['id' => 9, 'code' => 'testSystem-b2'],
        ]));

        $this->assertCount(1, $items);
        $this->assertStringContainsString('(sources: 2)', $items[0]->text);
        $this->assertStringNotContainsString('testSystem-a1', $items[0]->text);
    }

    public function testOnlyTheAdministratorGetsTheAction(): void
    {
        $one = [['id' => 7, 'code' => 'testSystem-a1']];

        // Položku vidí každý přihlášený, akci do sekce Import dat jen správce.
        $this->assertSame([], $this->collect($this->db($one))[0]->actions);
        $this->assertSame([], $this->collect($this->db($one), userId: 5)[0]->actions);

        $this->assertSame(
            [[
                'id' => 'openOverview',
                'label' => 'Open conversion overview',
                'kind' => 'open_viewer',
                'target' => ['viewerId' => 'imports.core.sources', 'recordId' => 7],
            ]],
            $this->collect($this->db($one), userId: 1, isAdmin: true)[0]->actions,
        );
    }

    public function testMoreSourcesOpenTheListInsteadOfOneOverview(): void
    {
        $actions = $this->collect($this->db([
            ['id' => 7, 'code' => 'testSystem-a1'],
            ['id' => 9, 'code' => 'testSystem-b2'],
        ]), isAdmin: true)[0]->actions;

        $this->assertSame(
            [[
                'id' => 'openSources',
                'label' => 'Open import sources',
                'kind' => 'open_viewer',
                'target' => ['viewerId' => 'imports.core.sources'],
            ]],
            $actions,
        );
    }

    public function testActionsPassTheCollectorRules(): void
    {
        foreach ([[['id' => 7, 'code' => 'x-1']], [['id' => 7, 'code' => 'x-1'], ['id' => 8, 'code' => 'x-2']]] as $sources) {
            foreach ($this->collect($this->db($sources), isAdmin: true)[0]->actions as $action) {
                $this->assertNull(StatusItemCollector::actionProblem($action));
            }
        }
    }

    public function testTextsComeFromTheCatalogInTheUserLanguage(): void
    {
        $config = ConfigRuntimeFactory::fromItems([ConversionStatusProvider::TEXTS_ITEM => [
            'conversion.label' => ['text' => 'Převod dat'],
            'conversion.text.one' => ['text' => 'Probíhá převod (zdroj {code}).'],
            'conversion.action.overview' => ['text' => 'Otevřít přehled převodu'],
        ]]);

        $item = $this->collect($this->db([['id' => 7, 'code' => 'testSystem-a1']]), isAdmin: true, config: $config)[0];

        $this->assertSame('Převod dat', $item->label);
        $this->assertSame('Probíhá převod (zdroj testSystem-a1).', $item->text);
        $this->assertSame('Otevřít přehled převodu', $item->actions[0]['label']);
    }

    /** @param list<array<string, mixed>> $sources řádky, které vrátí dotaz na zdroje s probíhajícím převodem */
    private function db(array $sources): DataSourceConnection
    {
        $db = $this->createStub(DataSourceConnection::class);
        $db->method('fetchAll')->willReturn($sources);
        return $db;
    }

    /**
     * @param array<string, mixed> $tables
     * @return list<StatusItem>
     */
    private function collect(
        DataSourceConnection $db,
        array $tables = self::TABLES,
        ?int $userId = null,
        bool $isAdmin = false,
        mixed $config = null,
    ): array {
        return (new ConversionStatusProvider())->collect(new StatusContext(
            $db,
            $config,
            $this->createStub(DataSourceConfig::class),
            null,
            'cs',
            userId: $userId,
            isAdmin: $isAdmin,
            tables: $tables,
        ));
    }
}
