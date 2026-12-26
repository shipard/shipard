<?php

declare(strict_types=1);

namespace Shipard\Module\Economy\Pos\Dataset;

use Shipard\Module\Core\Exchange\Dataset\DatasetSection;
use Shipard\Module\Core\Exchange\Dataset\RecordExporter;
use Shipard\Module\Core\Exchange\Dataset\SectionExportContext;
use Shipard\Module\Core\Exchange\Dataset\SectionSeeder;
use Shipard\Module\Core\Exchange\Dataset\SeedContext;

/**
 * Sekce `posRegisters/` datové sady (#224 U6–U9): kasa se skupinami
 * a tlačítky jako jeden soubor. Prodeje kasy, kasa přiřazená zařízení ani
 * nastavení zařízení se nepřenášejí.
 */
final class PosRegistersSection implements DatasetSection
{
    public const string ID = 'posRegisters';

    public function schemasDir(): string
    {
        return dirname(__DIR__, 2) . '/schemas';
    }

    public function formatId(): string
    {
        return 'shpd.dataset.posRegister';
    }

    public function exporter(SectionExportContext $context): RecordExporter
    {
        return new RegisterExporter($context->db, $context->tables);
    }

    public function seeder(SeedContext $context): SectionSeeder
    {
        return new RegisterSeeder();
    }
}
