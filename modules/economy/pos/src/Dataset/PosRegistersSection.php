<?php

declare(strict_types=1);

namespace Shipard\Module\Economy\Pos\Dataset;

use Shipard\Module\Core\Exchange\Dataset\DatasetSection;
use Shipard\Module\Core\Exchange\Dataset\E2e\DatasetWalkthrough;
use Shipard\Module\Core\Exchange\Dataset\E2e\WalkthroughVerifyContext;
use Shipard\Module\Core\Exchange\Dataset\RecordExporter;
use Shipard\Module\Core\Exchange\Dataset\SectionExportContext;
use Shipard\Module\Core\Exchange\Dataset\SectionSeeder;
use Shipard\Module\Core\Exchange\Dataset\SeedContext;
use Shipard\Module\Economy\Pos\Dataset\E2e\PerformedSales;
use Shipard\Module\Economy\Pos\Dataset\E2e\SalesSnapshotReader;
use Shipard\Module\Economy\Pos\Dataset\E2e\WalkthroughChecks;

/**
 * Sekce `posRegisters/` datové sady (#224 U6–U9): kasa se skupinami
 * a tlačítky jako jeden soubor. Prodeje kasy, kasa přiřazená zařízení ani
 * nastavení zařízení se nepřenášejí.
 *
 * Sada s kasami má vlastní průchod v prohlížeči (#224 U18): `dataset-e2e`
 * ji projde scénářem prodeje na kase místo průchodu karet návrhů.
 */
final class PosRegistersSection implements DatasetSection, DatasetWalkthrough
{
    public const string ID = 'posRegisters';

    /** Scénář průchodu kasy v `tests/e2e/`. */
    public const string WALKTHROUGH_SPEC = 'pos-walkthrough.spec.mjs';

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

    public function specFile(): string
    {
        return self::WALKTHROUGH_SPEC;
    }

    /**
     * Ověření prodejů na serveru (U19): co scénář zapsal, že prodal, proti
     * prodejkám, deníku a prodejům kasy ve zdroji dat. Zápis, který nemá
     * tvar scénáře, je výjimka — ověření se odmítne, neprojde naprázdno.
     */
    public function verify(WalkthroughVerifyContext $context, array $performed): array
    {
        return WalkthroughChecks::run(
            PerformedSales::fromArray($performed),
            new SalesSnapshotReader($context->db)->read(),
        );
    }
}
