<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Core\Viewer;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Database\SchemaLoader;
use Shipard\Core\Module\ModulePathResolver;
use Shipard\Core\Utils\JsoncParser;
use Shipard\Core\Viewer\TableViewer;
use Shipard\Module\Core\Exchange\Enrich\TagRulesViewer;
use Shipard\Module\Economy\Bank\BankStatementsViewer;
use Shipard\Module\Economy\Bank\BankTransactionsViewer;
use Shipard\Module\Imports\Core\Ui\MapsViewer;
use Shipard\Tests\Fixtures\Core\Config\ConfigRuntimeFactory;
use Shipard\Tests\Fixtures\Reports\FakeFiscalPeriodProvider;

/**
 * Akce lišty vieweru jsou akce seznamu (#213 D196, D197): seznam se
 * výběrem řádku nemění a Otevřít je v něm vždy — bez vybraného řádku ho
 * frontend kreslí neaktivní.
 */
class TableViewerToolbarActionsTest extends TestCase
{
    private const MODULES = __DIR__ . '/../../../../modules';

    private function db(): DataSourceConnection
    {
        $db = $this->createMock(DataSourceConnection::class);
        $db->method('fetchAll')->willReturn([]);
        $db->method('fetchRow')->willReturn(null);
        return $db;
    }

    private function baseViewer(): TableViewer
    {
        return new class ($this->db(), 'test_table') extends TableViewer {
            public function selectRows(?string $search, array $filters, int $pageNumber): array
            {
                return [];
            }

            public function renderRow(array $rowData): array
            {
                return ['id' => (int) $rowData['id'], 't1' => 'x'];
            }
        };
    }

    public function testBaseOffersAddAndOpenWithoutSelectedRow(): void
    {
        $this->assertSame(
            [
                ['id' => 'create', 'label' => 'Add', 'variant' => 'primary'],
                ['id' => 'edit', 'label' => 'Open', 'variant' => 'secondary'],
            ],
            $this->baseViewer()->getToolbarActions(null),
        );
    }

    public function testBaseToolbarDoesNotChangeWithSelectedRow(): void
    {
        $viewer = $this->baseViewer();

        $this->assertSame($viewer->getToolbarActions(null), $viewer->getToolbarActions(['id' => 5]));
    }

    public function testLabelsComeFromTheCatalog(): void
    {
        $viewer = $this->baseViewer();
        $viewer->setConfig(ConfigRuntimeFactory::fromItems([
            'core.system.viewerDefaults' => ['toolbarActions' => [
                'create' => ['name' => 'Přidat', 'variant' => 'primary'],
                'edit'   => ['name' => 'Otevřít', 'variant' => 'secondary'],
            ]],
        ]));

        $this->assertSame(['Přidat', 'Otevřít'], array_column($viewer->getToolbarActions(null), 'label'));
    }

    /** Viewery bez Přidat, které dřív ukázaly Otevřít až po výběru řádku (U8). */
    public function testViewersWithoutAddOfferOpenAlways(): void
    {
        $cases = [
            [TagRulesViewer::class, 'core_exchange_tag_rules', ['edit']],
            [BankTransactionsViewer::class, 'economy_bank_transactions', ['edit']],
            [BankStatementsViewer::class, 'economy_bank_statements', ['import_statement', 'edit']],
            [MapsViewer::class, 'imports_core_maps', ['edit']],
        ];
        foreach ($cases as [$class, $table, $expected]) {
            $viewer = new $class($this->db(), $table);

            $this->assertSame($expected, array_column($viewer->getToolbarActions(null), 'id'), $class);
            $this->assertSame($expected, array_column($viewer->getToolbarActions(['id' => 3, 'docState' => 40]), 'id'), $class);
        }
    }

    /**
     * Kontrakt nad všemi `viewers[]`: lišta seznamu a `toolbar` detailu
     * nesou stejné akce — záznam smí akci jen ubrat (ne přidat; akce
     * záznamu patří do `detailActions()`).
     */
    public function testNoViewerAddsToolbarActionsForASelectedRow(): void
    {
        $viewers = [];
        $moduleIds = [];
        foreach (glob(self::MODULES . '/*/*/module.jsonc') ?: [] as $file) {
            $module = JsoncParser::parseFile($file);
            $moduleIds[] = $module['id'];
            foreach ($module['viewers'] ?? [] as $viewer) {
                $viewers[$viewer['id']] = $viewer;
            }
        }
        $tables = SchemaLoader::loadResolvedTables(new ModulePathResolver([self::MODULES]), $moduleIds)['tables'];

        $config = $this->createMock(ConfigRuntime::class);
        $config->method('cfgItem')->willReturn(null);
        $record = ['id' => 1, 'docState' => 40, 'docStateMain' => 2, 'analysis_state' => 30];

        $checked = 0;
        foreach ($viewers as $id => $def) {
            $class = $def['class'];
            try {
                /** @var TableViewer $viewer */
                $viewer = new $class($this->db(), $def['table'] ?? '');
                $viewer->setConfig($config);
                $viewer->setLanguage('cs');
                $viewer->setTables($tables);
                if (method_exists($viewer, 'setFiscalPeriodProvider')) {
                    $viewer->setFiscalPeriodProvider(new FakeFiscalPeriodProvider());
                }
                $list = array_column($viewer->getToolbarActions(null), 'id');
                $selected = array_column($viewer->getToolbarActions($record), 'id');
            } catch (\Throwable) {
                continue;
            }
            $checked++;

            $this->assertSame(
                [],
                array_values(array_diff($selected, $list)),
                "viewer {$id}: akce jen pro vybraný řádek patří do detailActions(), ne do lišty (#213 D197)",
            );
        }
        $this->assertGreaterThan(50, $checked);
    }
}
