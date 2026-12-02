<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Raw\Load;

use Shipard\Core\Config\DataSourceConfig;
use Shipard\Module\Imports\Core\Raw\Package\PackageManifest;
use Shipard\Module\Imports\Core\Raw\RawRegistry;
use Shipard\Module\Imports\Core\Raw\SourceCode;
use Shipard\Module\Imports\Core\Raw\SourceLimitReached;
use Shipard\Module\Imports\Core\Raw\SourceState;

/**
 * Rozhodnutí před načtením snímku, která nic nezapisují a nepotřebují admin
 * spojení (#185 D20, D22, task U5 kroky 1 a 3) — sdílí je `raw-load`
 * i `raw-load --dry-run`.
 */
final class LoadPreflight
{
    public function __construct(
        private readonly DataSourceConfig $dsConfig,
        private readonly RawRegistry $registry,
    ) {
    }

    /**
     * Surová data jsou vždy reálná (D22): do zdroje dat s třídou `free`
     * smí jen balík označený jako syntetický.
     *
     * @throws RawLoadRefused
     */
    public function checkDataClass(PackageManifest $manifest): void
    {
        if ($this->dsConfig->isFree() && !$manifest->synthetic) {
            throw new RawLoadRefused(
                'This data source has the data class "free" (sample data that may be reset or published) '
                . 'and the package holds real data — a raw snapshot is a complete copy of the source system. '
                . 'Load it into a data source with the class "realCopy". '
                . 'Only a package marked "synthetic": true may go into a free data source.',
            );
        }
    }

    /**
     * Zdroj převodu podle manifestu a jeho aktivní snímek; zamčený zdroj
     * snímek nepřijme a nový zdroj vedle jiného otevřeného nevznikne.
     *
     * @return array{source: array<string, mixed>|null, active: array<string, mixed>|null}
     * @throws RawLoadRefused
     */
    public function inspectSource(SourceCode $code): array
    {
        $source = $this->registry->findSource($code);
        if ($source === null) {
            // Nový zdroj převodu vedle otevřeného nevznikne (#185 D75).
            try {
                $this->registry->refuseSecondOpenSource($code);
            } catch (SourceLimitReached $e) {
                throw new RawLoadRefused($e->getMessage());
            }
            return ['source' => null, 'active' => null];
        }
        $this->refuseLocked($source, $code);
        return ['source' => $source, 'active' => $this->registry->activeSnapshot((int) $source['id'])];
    }

    /**
     * @param array<string, mixed> $source
     * @throws RawLoadRefused
     */
    public function refuseLocked(array $source, SourceCode $code): void
    {
        if ((string) $source['state'] === SourceState::Locked->value) {
            throw new RawLoadRefused("Source {$code} is locked — it does not accept another snapshot.");
        }
    }
}
