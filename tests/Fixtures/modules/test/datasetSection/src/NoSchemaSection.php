<?php

declare(strict_types=1);

namespace Shipard\Module\Test\DatasetSection;

use Shipard\Module\Core\Exchange\Dataset\DatasetSection;
use Shipard\Module\Core\Exchange\Dataset\RecordExporter;
use Shipard\Module\Core\Exchange\Dataset\SectionExportContext;
use Shipard\Module\Core\Exchange\Dataset\SectionSeeder;
use Shipard\Module\Core\Exchange\Dataset\SeedContext;

/** Fixture: sekce, jejíž schéma v adresáři schémat není. */
final class NoSchemaSection implements DatasetSection
{
    public function schemasDir(): string
    {
        return dirname(__DIR__) . '/schemas';
    }

    public function formatId(): string
    {
        return 'shpd.dataset.missing';
    }

    public function exporter(SectionExportContext $context): RecordExporter
    {
        return (new ThingsSection())->exporter($context);
    }

    public function seeder(SeedContext $context): SectionSeeder
    {
        return (new ThingsSection())->seeder($context);
    }
}
