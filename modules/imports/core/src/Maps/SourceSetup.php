<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Maps;

use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Database\NestedTransaction;
use Shipard\Module\Imports\Core\Areas\ConversionPlan;
use Shipard\Module\Imports\Core\Connector\ConnectorMissing;
use Shipard\Module\Imports\Core\Connector\ImportConnectors;
use Shipard\Module\Imports\Core\Connector\MapDefinitionRules;
use Shipard\Module\Imports\Core\Connector\SourceFiscalYear;
use Shipard\Module\Imports\Core\Raw\RawRegistry;
use Shipard\Module\Imports\Core\Raw\RawSnapshotUnavailable;

/**
 * Úvodní nastavení zdroje převodu (#185 D33, D41, task U6): první převáděný
 * rok — a hned obnova map pro nové období. Všechno v jedné transakci: když
 * obnova neprojde, nezmění se nic.
 *
 * Co se nepřevádí, říká způsob oblasti ({@see \Shipard\Module\Imports\Core\Areas\AreaModes},
 * D67) — zaškrtávátka volitelných map zanikla.
 */
final class SourceSetup
{
    private readonly ConversionPlan $plan;

    public function __construct(
        private readonly DataSourceConnection $db,
        private readonly DataSourceConfig $dsConfig,
        private readonly ImportConnectors $connectors,
        private readonly TargetTables $targets,
        ?ConversionPlan $plan = null,
    ) {
        $this->plan = $plan ?? ConversionPlan::forDataSource(null, $dsConfig);
    }

    /**
     * @param array<string, mixed> $source řádek zdroje převodu
     * @param SourceFiscalYear $year první převáděný rok — rok z konektoru zdroje
     * @throws ConnectorMissing druh zdroje nemá ve zdroji dat konektor
     * @throws RawSnapshotUnavailable zdroj nemá aktivní snímek
     * @throws \LogicException konektor porušuje pravidla definic map
     */
    public function apply(array $source, SourceFiscalYear $year): RefreshResult
    {
        $sourceId = (int) $source['id'];
        $kind = (string) $source['source_kind'];
        $connector = $this->connectors->get($kind) ?? throw ConnectorMissing::forKind($kind);
        $violations = MapDefinitionRules::violations($kind, $connector, $this->targets->tables(), $this->plan);
        if ($violations !== []) {
            throw new \LogicException(implode('; ', $violations));
        }

        $registry = new RawRegistry($this->db);
        $refresher = new MapRefresher($this->db, $this->dsConfig, $this->connectors, $this->targets, $this->plan);

        return NestedTransaction::run(
            $this->db->getDibiConnection(),
            static function () use ($source, $sourceId, $year, $registry, $refresher): RefreshResult {
                $registry->setFirstYear($sourceId, $year->key, $year->dateBegin);
                return $refresher->refresh((string) $source['code']);
            },
        );
    }
}
