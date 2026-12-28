<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Maps;

use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Database\NestedTransaction;
use Shipard\Module\Imports\Core\Areas\AreaLocks;
use Shipard\Module\Imports\Core\Areas\AreaRuleException;
use Shipard\Module\Imports\Core\Areas\ConversionPlan;
use Shipard\Module\Imports\Core\Areas\Scope\SourceScope;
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
 * První rok rozhoduje o položkách oblasti fiskálních roků (etapa 3b) —
 * obnova je přepočítá. Dokud je ta oblast zamčená, **jiný rok zvolit nejde**
 * ({@see AreaLocks::guardFirstYearChange()}).
 *
 * První rok platí jen pro doklady a fiskální roky (#225 D6): zdroj
 * s vybraným rozsahem bez dokladů ho nemá, a je-li začátek používaného
 * období (`usage_from`) pozdější než nový první rok, posune se s ním.
 *
 * Co se nepřevádí, říká způsob oblasti ({@see \Shipard\Module\Imports\Core\Areas\AreaModes},
 * D67) — zaškrtávátka volitelných map zanikla.
 */
final class SourceSetup
{
    /** @param ConversionPlan $plan plán převodu, jak ho vidí zdroj dat ({@see MapRefresher}) */
    public function __construct(
        private readonly DataSourceConnection $db,
        private readonly DataSourceConfig $dsConfig,
        private readonly ImportConnectors $connectors,
        private readonly TargetTables $targets,
        private readonly ConversionPlan $plan,
    ) {
    }

    /**
     * @param array<string, mixed> $source řádek zdroje převodu
     * @param SourceFiscalYear $year první převáděný rok — rok z konektoru zdroje
     * @throws ConnectorMissing druh zdroje nemá ve zdroji dat konektor
     * @throws RawSnapshotUnavailable zdroj nemá aktivní snímek
     * @throws \LogicException konektor porušuje pravidla definic map
     * @throws AreaRuleException jiný rok při zamčené oblasti, o které rok rozhoduje
     */
    public function apply(array $source, SourceFiscalYear $year): RefreshResult
    {
        $sourceId = (int) $source['id'];
        $kind = (string) $source['source_kind'];
        $scope = SourceScope::ofSource($source);
        if (!$scope->hasDocuments()) {
            // První rok patří dokladům (#225 D6) — akce se bez nich nenabízí.
            throw new \LogicException('The first converted year has no meaning without documents in the scope of the conversion.');
        }
        if ($year->key !== (string) ($source['first_fiscal_year'] ?? '')) {
            (new AreaLocks($this->db, $this->plan))->guardFirstYearChange();
        }
        $connector = $this->connectors->get($kind) ?? throw ConnectorMissing::forKind($kind);
        $violations = MapDefinitionRules::violations($kind, $connector, $this->targets->tables(), $this->plan);
        if ($violations !== []) {
            throw new \LogicException(implode('; ', $violations));
        }

        $registry = new RawRegistry($this->db);
        $refresher = new MapRefresher($this->db, $this->dsConfig, $this->connectors, $this->targets, $this->plan);

        return NestedTransaction::run(
            $this->db->getDibiConnection(),
            static function () use ($source, $sourceId, $year, $scope, $registry, $refresher): RefreshResult {
                $registry->setFirstYear($sourceId, $year->key, $year->dateBegin);
                // Používané období nesmí začínat později než období dokladů —
                // pozdější začátek se posouvá s prvním rokem.
                if ($scope->isChosen() && SourceScope::usageStartsTooLate($scope->usageFrom, $year->dateBegin)) {
                    $registry->setUsageFrom($sourceId, $year->dateBegin);
                }
                return $refresher->refresh((string) $source['code']);
            },
        );
    }
}
