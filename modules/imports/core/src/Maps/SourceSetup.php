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
 * rok a zapnutí nebo vypnutí volitelných map — a hned obnova map pro nové
 * období. Všechno v jedné transakci: když obnova neprojde, nezmění se nic.
 *
 * Volitelná je mapa volitelné oblasti plánu převodu (D66). Vypnutá dostane politiku `skip`; zapnutá, která je dnes
 * `skip`, se vrátí k výchozí politice konektoru. Jinou politiku, kterou
 * mapě nastavil člověk, zapnutí nemění.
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
     * @param array<string, bool> $convert id volitelné mapy → převádět;
     *        mapa, která tu není, zůstává beze změny
     * @throws ConnectorMissing druh zdroje nemá ve zdroji dat konektor
     * @throws RawSnapshotUnavailable zdroj nemá aktivní snímek
     * @throws \LogicException konektor porušuje pravidla definic map
     */
    public function apply(array $source, SourceFiscalYear $year, array $convert): RefreshResult
    {
        $sourceId = (int) $source['id'];
        $kind = (string) $source['source_kind'];
        $connector = $this->connectors->get($kind) ?? throw ConnectorMissing::forKind($kind);
        $violations = MapDefinitionRules::violations($kind, $connector, $this->targets->tables(), $this->plan);
        if ($violations !== []) {
            throw new \LogicException(implode('; ', $violations));
        }

        $store = new MapStore($this->db);
        $registry = new RawRegistry($this->db);
        $refresher = new MapRefresher($this->db, $this->dsConfig, $this->connectors, $this->targets, $this->plan);

        return NestedTransaction::run(
            $this->db->getDibiConnection(),
            function () use ($source, $sourceId, $year, $convert, $connector, $store, $registry, $refresher): RefreshResult {
                $registry->setFirstYear($sourceId, $year->key, $year->dateBegin);

                foreach ($connector->maps() as $definition) {
                    $map = $store->ensureMap($sourceId, $definition);
                    $optional = $this->plan->area($definition->areaId())?->optional ?? false;
                    if (!$optional || !array_key_exists($definition->id, $convert)) {
                        continue;
                    }
                    $skipped = (string) $map['policy'] === MapPolicy::Skip->value;
                    if (!$convert[$definition->id] && !$skipped) {
                        $store->setPolicy((int) $map['id'], MapPolicy::Skip);
                    } elseif ($convert[$definition->id] && $skipped) {
                        $store->setPolicy((int) $map['id'], $definition->defaultPolicy);
                    }
                }

                return $refresher->refresh((string) $source['code']);
            },
        );
    }
}
