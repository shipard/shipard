<?php

declare(strict_types=1);

namespace Shipard\Tests\Integration\Imports;

use Shipard\Core\Status\StatusContext;
use Shipard\Core\Status\StatusItem;
use Shipard\Module\Imports\Core\Command\RawDropCommand;
use Shipard\Module\Imports\Core\Raw\SourceCode;
use Shipard\Module\Imports\Core\Status\ConversionStatusProvider;

/**
 * Položka stavového řádku „Převod dat“ nad skutečnou evidencí (#185 D36,
 * task U1, U3): převod vede otevřený zdroj s aktivním snímkem — zamčený
 * zdroj ani zdroj po `raw-drop` položku nedrží.
 *
 * Zdroj dat testů může mít i jiné zdroje převodu, proto test hlídá svůj
 * zdroj v seznamu a položku jen tam, kde je její tvar daný.
 */
class ConversionStatusItemTest extends RawLayerTestCase
{
    private function load(SourceCode $code): int
    {
        [$exit, $display] = $this->runLoad($this->writePackage($this->simplePackage($code)));
        $this->assertSame(0, $exit, $display);
        return (int) $this->sourceRow($code)['id'];
    }

    /** @return array<string, int> kód → id zdrojů, u kterých převod probíhá */
    private function converting(): array
    {
        $out = [];
        foreach ($this->registry->convertingSources() as $row) {
            $out[(string) $row['code']] = (int) $row['id'];
        }
        return $out;
    }

    /** @return list<StatusItem> */
    private function items(bool $isAdmin): array
    {
        return (new ConversionStatusProvider())->collect(new StatusContext(
            $this->db,
            null,
            $this->dsConfig,
            $this->serverConfig,
            'cs',
            userId: 1,
            isAdmin: $isAdmin,
            tables: $this->tables,
        ));
    }

    public function testOpenSourceWithAnActiveSnapshotShowsTheItem(): void
    {
        $others = $this->converting();
        $code = $this->newSource();
        $sourceId = $this->load($code);

        $this->assertSame($others + [$code->code() => $sourceId], $this->converting());

        $items = $this->items(isAdmin: true);
        $this->assertCount(1, $items);
        $this->assertSame(ConversionStatusProvider::ITEM_ID, $items[0]->id);
        if ($others === []) {
            $this->assertStringContainsString($code->code(), $items[0]->text);
            $this->assertSame(
                ['viewerId' => ConversionStatusProvider::SOURCES_VIEWER, 'recordId' => $sourceId],
                $items[0]->actions[0]['target'],
            );
        }
        // Ne-správce vidí tutéž položku bez akce.
        $plain = $this->items(isAdmin: false);
        $this->assertSame([$items[0]->label, $items[0]->text], [$plain[0]->label, $plain[0]->text]);
        $this->assertSame([], $plain[0]->actions);

        // Druhý zdroj: pořád jedna položka, v textu počet a akce do seznamu.
        // Dva otevřené zdroje dnes nevzniknou (D75) — první se na dobu načtení zamkne.
        $second = $this->newSource();
        $this->lockSource($code);
        $this->load($second);
        $this->reopenSource($code);
        $both = $this->items(isAdmin: true);
        $this->assertCount(1, $both);
        $this->assertStringContainsString((string) (count($others) + 2), $both[0]->text);
        $this->assertSame(['viewerId' => ConversionStatusProvider::SOURCES_VIEWER], $both[0]->actions[0]['target']);
    }

    public function testLockedSourceDoesNotShowTheItem(): void
    {
        $others = $this->converting();
        $code = $this->newSource();
        $sourceId = $this->load($code);
        $this->assertArrayHasKey($code->code(), $this->converting());

        $this->assertTrue($this->registry->lockSource($sourceId, 'tester'));

        // Snímek zůstává aktivní, převod ale zámkem skončil.
        $this->assertNotNull($this->registry->activeSnapshot($sourceId));
        $this->assertSame($others, $this->converting());
        if ($others === []) {
            $this->assertSame([], $this->items(isAdmin: true));
        }
    }

    public function testOpenSourceWithoutASnapshotDoesNotShowTheItem(): void
    {
        $others = $this->converting();
        $code = $this->newSource();
        $this->load($code);

        [$exit, $display] = $this->runCommand(
            new class ($this->dsConfig, $this->db, $this->admin) extends RawDropCommand {
                protected function configureLogging(\Shipard\Core\Config\DataSourceConfig $config, string $context): void
                {
                }
            },
            ['code' => $code->code(), '--yes' => true],
        );
        $this->assertSame(0, $exit, $display);

        // Evidence zůstává a zdroj je dál otevřený — bez snímku ale není co převádět.
        $this->assertSame('open', $this->sourceRow($code)['state']);
        $this->assertSame($others, $this->converting());

        $this->load($code);
        $this->assertArrayHasKey($code->code(), $this->converting());
    }
}
