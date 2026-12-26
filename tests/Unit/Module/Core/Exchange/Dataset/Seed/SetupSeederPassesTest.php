<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Core\Exchange\Dataset\Seed;

use Dibi\Connection;
use PHPUnit\Framework\TestCase;
use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Document\DocumentRegistry;
use Shipard\Module\Core\Attachments\AttachmentService;
use Shipard\Module\Core\Exchange\Dataset\DatasetManifest;
use Shipard\Module\Core\Exchange\Dataset\DatasetReader;
use Shipard\Module\Core\Exchange\Dataset\DatasetSeeder;
use Shipard\Module\Core\Exchange\Dataset\DatasetWriter;
use Shipard\Module\Core\Exchange\Dataset\Seed\SetupSeeder;
use Shipard\Module\Core\Exchange\Dataset\SeedContext;
use Shipard\Module\Core\Exchange\Dataset\SeedReport;

/**
 * Dva průchody sekce `setup/` (#224 U5): soubor tabulky s `afterRecords`
 * (platební terminály) první průchod přeskočí beze stopy v reportu a druhý
 * zpracuje jen ten. Počet za sekci dál odpovídá počtu souborů.
 *
 * Tabulky tu na zdroji dat nejsou — každý soubor, který na průchod přijde,
 * skončí jako přeskočený; uložení přes gateway kryje integrační
 * `DatasetRoundTripTest`.
 */
class SetupSeederPassesTest extends TestCase
{
    private string $tmp;

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/shpd-setup-passes-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        DatasetReader::removeTree($this->tmp);
    }

    /** @param array<string, string> $files soubor sekce → klíč tabulky */
    private function context(array $files, bool $broken = false): SeedContext
    {
        $w = DatasetWriter::create($this->tmp);
        foreach ($files as $file => $table) {
            $w->writeJsonc("setup/{$file}.jsonc", ['format' => 'shpd.dataset.setup.v1', 'table' => $table, 'rows' => []]);
        }
        if ($broken) {
            $w->writeRaw('setup/broken.jsonc', '{ not json');
        }
        $w->writeManifest(new DatasetManifest(
            'demo', 'Demo', null, 'fixed', '2026-08-26T10:00:00Z', ['setup' => count($files) + ($broken ? 1 : 0)],
        ));

        return new SeedContext(
            reader: DatasetReader::open($this->tmp),
            db: $this->createMock(Connection::class),
            dsConnection: $this->createMock(DataSourceConnection::class),
            config: $this->createMock(ConfigRuntime::class),
            dsConfig: $this->createMock(DataSourceConfig::class),
            registry: new DocumentRegistry(),
            tables: [],
            dsDir: $this->tmp,
            attachments: $this->createMock(AttachmentService::class),
            dispatcher: null,
            merge: true,
        );
    }

    private function pass(SeedContext $ctx, SetupSeeder $seeder): SeedReport
    {
        $report = new SeedReport();
        $seeder->seed($ctx, $report);
        return $report;
    }

    public function testFirstPassLeavesDeferredFilesWithoutATrace(): void
    {
        $ctx = $this->context(['binders' => 'binders', 'payment_terminals' => 'payment_terminals']);

        $report = $this->pass($ctx, new SetupSeeder());

        $this->assertSame(1, $report->processed('setup'), 'jen šanony — terminály čekají na druhý průchod');
        $this->assertSame([], $report->errors());
        $this->assertCount(1, $report->warnings());
        $this->assertStringContainsString('setup/binders.jsonc', $report->warnings()[0]);
    }

    public function testSecondPassTakesOnlyDeferredFiles(): void
    {
        $ctx = $this->context(['binders' => 'binders', 'payment_terminals' => 'payment_terminals']);

        $report = $this->pass($ctx, new SetupSeeder(afterRecords: true));

        $this->assertSame('setup', (new SetupSeeder(afterRecords: true))->section());
        $this->assertSame(1, $report->processed('setup'));
        $this->assertCount(1, $report->warnings());
        $this->assertStringContainsString('setup/payment_terminals.jsonc', $report->warnings()[0]);
    }

    public function testBothPassesTogetherCountEveryFileOnce(): void
    {
        $ctx = $this->context(
            ['binders' => 'binders', 'cash_desks' => 'cash_desks', 'payment_terminals' => 'payment_terminals'],
        );

        $report = (new DatasetSeeder())->seed($ctx, [new SetupSeeder(), new SetupSeeder(afterRecords: true)]);

        $this->assertSame(3, $report->processed('setup'));
        $this->assertSame([], $report->errors());
        $this->assertSame(
            [],
            array_values(array_filter($report->warnings(), static fn(string $w): bool => str_contains($w, 'manifest counts'))),
            'counts.setup počítá soubory — dva průchody je nezdvojí ani neztratí',
        );
    }

    public function testUnknownTableAndUnreadableFileAreReportedOnce(): void
    {
        $ctx = $this->context(['nonsense' => 'nonsense', 'payment_terminals' => 'payment_terminals'], broken: true);

        $first = $this->pass($ctx, new SetupSeeder());
        $second = $this->pass($ctx, new SetupSeeder(afterRecords: true));

        $this->assertCount(2, $first->errors());
        $this->assertStringContainsString("neznámá tabulka 'nonsense'", implode("\n", $first->errors()));
        $this->assertSame([], $second->errors(), 'druhý průchod chybu prvního neopakuje');
        $this->assertSame(1, $second->processed('setup'));
    }

    public function testSetWithoutDeferredFilesGivesTheSecondPassNothing(): void
    {
        $ctx = $this->context(['binders' => 'binders']);

        $report = $this->pass($ctx, new SetupSeeder(afterRecords: true));

        $this->assertSame(0, $report->processed('setup'));
        $this->assertSame([], $report->warnings());
    }
}
