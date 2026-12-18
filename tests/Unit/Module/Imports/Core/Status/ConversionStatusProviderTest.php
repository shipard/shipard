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
 * s akcí do přehledu převodu jen pro správce; v režimu převodu je položka
 * už před prvním snímkem (upřesnění D42). Které zdroje převod vedou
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

    public function testConversionModeBeforeTheFirstSnapshotShowsTheWaitingItem(): void
    {
        // Bez zdroje převodu i s otevřeným zdrojem bez snímku: zdroj dat čeká na první snímek.
        foreach ([[], ['open'], ['locked', 'open']] as $states) {
            $items = $this->collect($this->waitingDb($states), conversion: true);

            $this->assertCount(1, $items);
            $item = $items[0];
            $this->assertSame(
                ['imports.core.conversion', 'dataSource', 'info', 'cloud-download', 'Data conversion'],
                [$item->id, $item->group, $item->tone, $item->icon, $item->label],
            );
            $this->assertSame(
                'This data source is in conversion mode and is waiting for the first snapshot of the source system.'
                . ' The data of the data source is rebuilt during the conversion — manual changes to it are lost.',
                $item->text,
            );
            $this->assertSame([], $item->actions);
        }
    }

    public function testWaitingItemGivesTheAdministratorThePageAction(): void
    {
        $item = $this->collect($this->waitingDb([]), userId: 1, isAdmin: true, conversion: true)[0];

        $this->assertSame([$this->pageAction()], $item->actions);
        $this->assertNull(StatusItemCollector::actionProblem($item->actions[0]));
    }

    public function testWaitingTextComesFromTheCatalog(): void
    {
        $config = ConfigRuntimeFactory::fromItems([ConversionStatusProvider::TEXTS_ITEM => [
            'conversion.text.waiting' => ['text' => 'Zdroj dat čeká na první snímek.'],
        ]]);

        $item = $this->collect($this->waitingDb(['open']), config: $config, conversion: true)[0];

        $this->assertSame('Zdroj dat čeká na první snímek.', $item->text);
    }

    public function testEndedConversionShowsNothingEvenInConversionMode(): void
    {
        // Zdroje převodu jsou a všechny zamčené — převod skončil, položka mizí jako dosud.
        $this->assertSame([], $this->collect($this->waitingDb(['locked']), conversion: true));
        $this->assertSame([], $this->collect($this->waitingDb(['locked']), isAdmin: true, conversion: true));
    }

    public function testOutsideConversionModeTheSourceStatesAreNotQueried(): void
    {
        $db = $this->createMock(DataSourceConnection::class);
        $db->expects($this->once())->method('fetchAll')->willReturn([]);

        $this->assertSame([], $this->collect($db));
    }

    public function testWithASnapshotTheConversionModeItemIsUnchanged(): void
    {
        $db = $this->createMock(DataSourceConnection::class);
        $db->expects($this->once())->method('fetchAll')->willReturn([['id' => 7, 'code' => 'testSystem-a1']]);

        $item = $this->collect($db, conversion: true)[0];

        $this->assertStringContainsString('(source testSystem-a1)', $item->text);
        $this->assertStringNotContainsString('waiting for the first snapshot', $item->text);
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
        // D71: text neslibuje, že nastavení zůstává — a mimo režim převodu nemluví o přestavbě ani o Začít od začátku.
        $this->assertStringContainsString('The data of the data source is rebuilt during the conversion — manual changes to it are lost.', $item->text);
        $this->assertStringNotContainsString('stay', $item->text);
        $this->assertStringNotContainsString('rebuild the conversion', $item->text);
        $this->assertStringNotContainsString('start from the beginning', $item->text);
        $this->assertNull($item->progress);
    }

    public function testConversionModeAddsThatTheDataSourceCanBeRebuiltOrStartedFromTheBeginning(): void
    {
        // #185 D72, #196 D146: v režimu převodu smí správce převod přestavět
        // z rozhodnutí nebo začít od začátku — pro jeden zdroj i pro více.
        $restart = 'The administrator can rebuild the conversion from the decisions, or start from the beginning — the data of the data source is deleted either way.';

        $one = $this->collect($this->db([['id' => 7, 'code' => 'testSystem-a1']]), conversion: true)[0];
        $this->assertStringContainsString('(source testSystem-a1)', $one->text);
        $this->assertStringEndsWith('manual changes to it are lost. ' . $restart, $one->text);

        $many = $this->collect($this->db([['id' => 7, 'code' => 'testSystem-a1'], ['id' => 9, 'code' => 'testSystem-b2']]), conversion: true)[0];
        $this->assertStringContainsString('(sources: 2)', $many->text);
        $this->assertStringEndsWith($restart, $many->text);
    }

    public function testRebuildSentenceComesFromTheCatalogToo(): void
    {
        $config = ConfigRuntimeFactory::fromItems([ConversionStatusProvider::TEXTS_ITEM => [
            'conversion.text.one' => ['text' => 'Probíhá převod (zdroj {code}).'],
            'conversion.text.rebuild' => ['text' => 'Správce může převod přestavět.'],
        ]]);

        $item = $this->collect($this->db([['id' => 7, 'code' => 'testSystem-a1']]), config: $config, conversion: true)[0];

        $this->assertSame('Probíhá převod (zdroj testSystem-a1). Správce může převod přestavět.', $item->text);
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

        // Položku vidí každý přihlášený, akci na stránku Převod dat jen správce.
        $this->assertSame([], $this->collect($this->db($one))[0]->actions);
        $this->assertSame([], $this->collect($this->db($one), userId: 5)[0]->actions);

        $this->assertSame([$this->pageAction()], $this->collect($this->db($one), userId: 1, isAdmin: true)[0]->actions);
    }

    public function testMoreSourcesOpenThePageToo(): void
    {
        // Stránka sama řekne, že otevřených zdrojů je víc (D75) — seznam zdrojů nabízí ona.
        $actions = $this->collect($this->db([
            ['id' => 7, 'code' => 'testSystem-a1'],
            ['id' => 9, 'code' => 'testSystem-b2'],
        ]), isAdmin: true)[0]->actions;

        $this->assertSame([$this->pageAction()], $actions);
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
            'conversion.action.page' => ['text' => 'Otevřít Převod dat'],
        ]]);

        $item = $this->collect($this->db([['id' => 7, 'code' => 'testSystem-a1']]), isAdmin: true, config: $config)[0];

        $this->assertSame('Převod dat', $item->label);
        $this->assertSame('Probíhá převod (zdroj testSystem-a1).', $item->text);
        $this->assertSame('Otevřít Převod dat', $item->actions[0]['label']);
    }

    /** @return array<string, mixed> */
    private function pageAction(): array
    {
        return [
            'id' => 'openConversion',
            'label' => 'Open Data conversion',
            'kind' => 'open_page',
            'target' => ['pageId' => 'imports.core.conversion'],
        ];
    }

    /**
     * Zdroj dat bez zdroje s aktivním snímkem: první dotaz (zdroje
     * s probíhajícím převodem) nic nevrátí, druhý dá stavy zdrojů převodu.
     *
     * @param list<string> $states
     */
    private function waitingDb(array $states): DataSourceConnection
    {
        $db = $this->createStub(DataSourceConnection::class);
        $db->method('fetchAll')->willReturnCallback(
            static fn (mixed ...$args): array => str_contains((string) $args[0], 'SELECT DISTINCT [state]')
                ? array_map(static fn (string $state): array => ['state' => $state], $states)
                : [],
        );
        return $db;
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
        bool $conversion = false,
    ): array {
        $dsConfig = $this->createStub(DataSourceConfig::class);
        $dsConfig->method('isConversion')->willReturn($conversion);

        return (new ConversionStatusProvider())->collect(new StatusContext(
            $db,
            $config,
            $dsConfig,
            null,
            'cs',
            userId: $userId,
            isAdmin: $isAdmin,
            tables: $tables,
        ));
    }
}
