<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Core\Exchange\Dataset\E2e;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Module\ModuleClassLoader;
use Shipard\Core\Module\ModuleDefinition;
use Shipard\Core\Module\ModulePathResolver;
use Shipard\Module\Core\Exchange\Dataset\DatasetManifest;
use Shipard\Module\Core\Exchange\Dataset\DatasetReader;
use Shipard\Module\Core\Exchange\Dataset\DatasetSections;
use Shipard\Module\Core\Exchange\Dataset\DatasetWriter;
use Shipard\Module\Core\Exchange\Dataset\E2e\E2eException;
use Shipard\Module\Core\Exchange\Dataset\E2e\Walkthrough;
use Shipard\Module\Core\Exchange\Dataset\E2e\WalkthroughSelector;
use Shipard\Module\Test\DatasetSection\ThingsSection;
use Shipard\Module\Test\DatasetSection\WalkedSection;

/**
 * Který průchod sada dostane (#224 U18): pošta → karty, soubory sekce
 * s průchodem → scénář sekce, nic → odmítnutí, obojí → odmítnutí. Sekce bez
 * průchodu se nepočítá, ani když v sadě soubory má.
 */
final class WalkthroughSelectorTest extends TestCase
{
    private string $tmp;

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/shpd_e2e_selector_' . bin2hex(random_bytes(6));
        ModuleClassLoader::register(new ModulePathResolver([self::modulesPath(), self::fixturesPath()]));
        WalkedSection::reset();
    }

    protected function tearDown(): void
    {
        ModuleClassLoader::register(new ModulePathResolver([self::modulesPath()]));
        DatasetReader::removeTree($this->tmp);
        WalkedSection::reset();
    }

    private static function modulesPath(): string
    {
        return dirname(__DIR__, 7) . '/modules';
    }

    private static function fixturesPath(): string
    {
        return dirname(__DIR__, 6) . '/Fixtures/modules';
    }

    public static function sections(): DatasetSections
    {
        return DatasetSections::fromDefinitions([
            ModuleDefinition::fromArray(['id' => 'test.datasetSection', 'name' => 'x', 'datasetSections' => [
                ['id' => ThingsSection::ID, 'class' => ThingsSection::class],
                ['id' => WalkedSection::ID, 'class' => WalkedSection::class],
            ]]),
        ]);
    }

    /** @param list<string> $folders složky, do kterých sada dostane jeden soubor */
    private function set(array $folders): DatasetReader
    {
        $dir = $this->tmp . '/' . bin2hex(random_bytes(3));
        $w = DatasetWriter::create($dir);
        foreach ($folders as $folder) {
            $w->writeJsonc($folder . '/0001-a.jsonc', ['format' => 'x']);
        }
        $w->writeManifest(new DatasetManifest('demo-test', 'Test', null, 'fixed', '2026-12-26T00:00:00Z', [], country: 'cz'));
        return DatasetReader::open($dir);
    }

    public function testMailGivesTheCardWalkthrough(): void
    {
        $walkthrough = WalkthroughSelector::select($this->set(['mail', ThingsSection::ID]), self::sections(), true);

        $this->assertTrue($walkthrough->isCards());
        $this->assertSame(['kind' => 'cards', 'id' => 'cards', 'spec' => Walkthrough::CARDS_SPEC], $walkthrough->toArray());
        $this->assertNull($walkthrough->section);
        $this->assertNull(WalkthroughSelector::sectionOnly($this->set(['mail']), self::sections(), true));
    }

    public function testMailMessageIdsCountOnlyMessagesWithAnId(): void
    {
        $dir = $this->tmp . '/mail-ids';
        $w = DatasetWriter::create($dir);
        $w->writeJsonc('mail/0001-a.jsonc', ['messageId' => '<a@example.test>']);
        $w->writeJsonc('mail/0002-b.jsonc', ['messageId' => '']);
        $w->writeJsonc('mail/0003-c.jsonc', ['subject' => 'bez id']);
        $w->writeJsonc('mail/0004-d.jsonc', ['messageId' => '<d@example.test>']);
        $w->writeManifest(new DatasetManifest('demo-test', 'Test', null, 'fixed', '2026-12-26T00:00:00Z', [], country: 'cz'));

        $this->assertSame(['<a@example.test>', '<d@example.test>'], WalkthroughSelector::mailMessageIds(DatasetReader::open($dir)));
        $this->assertSame([], WalkthroughSelector::mailMessageIds($this->set([WalkedSection::ID])), 'sada bez pošty nemá karty');
    }

    public function testSectionWithAWalkthroughGivesItsSpec(): void
    {
        $reader = $this->set([WalkedSection::ID, ThingsSection::ID]);
        $walkthrough = WalkthroughSelector::select($reader, self::sections(), false);

        $this->assertFalse($walkthrough->isCards());
        $this->assertSame(['kind' => 'section', 'id' => WalkedSection::ID, 'spec' => WalkedSection::SPEC], $walkthrough->toArray());
        $this->assertInstanceOf(WalkedSection::class, $walkthrough->section);
        $this->assertSame(WalkedSection::ID, WalkthroughSelector::sectionOnly($reader, self::sections(), false)?->id);
    }

    public function testSetWithoutAWalkthroughIsRefused(): void
    {
        // Sekce bez průchodu se soubory, sekce s průchodem bez souborů.
        $reader = $this->set([ThingsSection::ID, 'items']);
        $this->assertNull(WalkthroughSelector::sectionOnly($reader, self::sections(), false));

        $this->expectException(E2eException::class);
        $this->expectExceptionMessage('sada nemá žádnou zprávu v mail/ ani sekci s vlastním průchodem — není co proklikat');
        WalkthroughSelector::select($reader, self::sections(), false);
    }

    public function testSetWithTwoWalkthroughsIsRefused(): void
    {
        $reader = $this->set(['mail', WalkedSection::ID]);
        $this->assertNull(WalkthroughSelector::sectionOnly($reader, self::sections(), true));

        $this->expectException(E2eException::class);
        $this->expectExceptionMessage('sada má víc průchodů (karty návrhů (mail/), testWalked/) — dataset-e2e umí jeden průchod na běh');
        WalkthroughSelector::select($reader, self::sections(), true);
    }

    public function testSpecNameThatIsNotAFileNameIsRefused(): void
    {
        WalkedSection::$spec = '../outside.spec.mjs';
        $reader = $this->set([WalkedSection::ID]);
        $this->assertNull(WalkthroughSelector::sectionOnly($reader, self::sections(), false));

        $this->expectException(E2eException::class);
        $this->expectExceptionMessage("Sekce 'testWalked': jméno scénáře '../outside.spec.mjs' není jméno souboru");
        WalkthroughSelector::select($reader, self::sections(), false);
    }

    public function testSpecNameShape(): void
    {
        foreach (['pos-walkthrough.spec.mjs', 'a.spec.mjs', '2x.spec.mjs'] as $ok) {
            $this->assertTrue(Walkthrough::isValidSpec($ok), $ok);
        }
        foreach (['', 'x.spec.js', 'dir/x.spec.mjs', '../x.spec.mjs', 'X.spec.mjs', '-x.spec.mjs', "x.spec.mjs\n", 'x.spec.mjs.bak'] as $bad) {
            $this->assertFalse(Walkthrough::isValidSpec($bad), $bad);
        }
    }
}
