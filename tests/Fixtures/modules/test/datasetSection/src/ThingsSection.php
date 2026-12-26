<?php

declare(strict_types=1);

namespace Shipard\Module\Test\DatasetSection;

use Shipard\Module\Core\Exchange\Dataset\DatasetSection;
use Shipard\Module\Core\Exchange\Dataset\ExportedRecord;
use Shipard\Module\Core\Exchange\Dataset\RecordExporter;
use Shipard\Module\Core\Exchange\Dataset\SectionExportContext;
use Shipard\Module\Core\Exchange\Dataset\SectionSeeder;
use Shipard\Module\Core\Exchange\Dataset\SeedContext;
use Shipard\Module\Core\Exchange\Dataset\SeedReport;

/**
 * Fixture (#224 U3): sekce `testThings/` — exportér vrací záznamy ze
 * statického pole, seeder soubory sekce jen spočítá.
 */
final class ThingsSection implements DatasetSection
{
    public const string ID = 'testThings';

    /** @var list<array{code: string, name: string}> co exportér „najde“ ve zdroji dat */
    public static array $records = [];

    /** @var list<string> soubory, které seeder zpracoval */
    public static array $seeded = [];

    public function schemasDir(): string
    {
        return dirname(__DIR__) . '/schemas';
    }

    public function formatId(): string
    {
        return 'shpd.dataset.testThing';
    }

    public function exporter(SectionExportContext $context): RecordExporter
    {
        return new class implements RecordExporter {
            public function section(): string
            {
                return ThingsSection::ID;
            }

            public function exportAll(): array
            {
                $out = [];
                foreach (ThingsSection::$records as $index => $record) {
                    $out[] = new ExportedRecord(
                        $index + 1,
                        $record['code'],
                        ['format' => 'shpd.dataset.testThing.v1'] + $record,
                    );
                }
                return $out;
            }

            public function exportByIds(array $ids): array
            {
                return [];
            }

            public function getWarnings(): array
            {
                return [];
            }
        };
    }

    public function seeder(SeedContext $context): SectionSeeder
    {
        return new class implements SectionSeeder {
            public function section(): string
            {
                return ThingsSection::ID;
            }

            public function seed(SeedContext $ctx, SeedReport $report): void
            {
                foreach ($ctx->reader->listFiles(ThingsSection::ID) as $file) {
                    ThingsSection::$seeded[] = $file;
                    $report->ok(ThingsSection::ID);
                }
            }
        };
    }
}
