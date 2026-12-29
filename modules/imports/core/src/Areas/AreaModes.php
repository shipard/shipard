<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas;

use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Database\NestedTransaction;
use Shipard\Core\Database\TableDefinition;
use Shipard\Module\Imports\Core\Areas\Scope\ScopeResolver;
use Shipard\Module\Imports\Core\Areas\Standard\StandardFills;
use Shipard\Module\Imports\Core\Areas\Standard\StandardReader;
use Shipard\Module\Imports\Core\Connector\ConnectorMissing;
use Shipard\Module\Imports\Core\Connector\ImportConnectors;
use Shipard\Module\Imports\Core\Connector\MapDefinition;
use Shipard\Module\Imports\Core\Connector\RecordSourceRules;
use Shipard\Module\Imports\Core\Connector\SettingsSource;
use Shipard\Module\Imports\Core\Maps\MapPolicy;
use Shipard\Module\Imports\Core\Maps\MapRefresher;
use Shipard\Module\Imports\Core\Maps\MapStore;
use Shipard\Module\Imports\Core\Maps\NeededEntries;
use Shipard\Module\Imports\Core\Maps\TargetTables;
use Shipard\Module\Imports\Core\Raw\RawRegistry;
use Shipard\Module\Imports\Core\Raw\RawSnapshotUnavailable;
use Shipard\Module\Imports\Core\Raw\SourceState;

/**
 * Způsob plnění oblasti převodu (#185 D67, task U3): pravidla
 * {@see AreaModeRules} nad evidencí a mapami otevřených zdrojů převodu.
 *
 * Způsob `skip` drží politiku mapy oblasti: přechod na `skip` ji nastaví na
 * `skip`, jiný způsob vrátí mapě se `skip` výchozí politiku konektoru
 * ({@see policyFor()}). Mapa, které se politika změnila, hned projde
 * obnovou — návrhy položek na politice závisí. Všechno v jedné transakci.
 *
 * Způsob řídí i schválená „založit“ (D86, D91): vstup do způsobu „ručně“
 * je vrací všechna, vstup do způsobu „výchozí Shipardu“ jen ta, jejichž
 * klíč mají výchozí data oblasti ({@see StandardReader::keysOf()}) —
 * vlastní záznamy navíc zůstávají schválené.
 */
final class AreaModes
{
    private readonly AreaStore $areas;
    private readonly MapStore $maps;
    private readonly RawRegistry $registry;
    private readonly StandardReader $standard;

    /** @param StandardFills|null $fills registr plničů výchozích dat; `null` = výchozí */
    public function __construct(
        private readonly DataSourceConnection $db,
        private readonly DataSourceConfig $dsConfig,
        private readonly ImportConnectors $connectors,
        private readonly TargetTables $targets,
        private readonly ConversionPlan $plan,
        ?StandardFills $fills = null,
    ) {
        $this->areas = new AreaStore($db);
        $this->maps = new MapStore($db);
        $this->registry = new RawRegistry($db);
        $this->standard = new StandardReader($db, $dsConfig, $fills);
    }

    /** @param array<string, TableDefinition>|null $tables */
    public static function forDataSource(
        DataSourceConnection $db,
        DataSourceConfig $dsConfig,
        ?ConfigRuntime $config,
        ?array $tables = null,
        ?StandardFills $fills = null,
    ): self {
        return new self(
            $db,
            $dsConfig,
            ImportConnectors::fromConfig($config),
            TargetTables::forDataSource($db, $dsConfig, $tables),
            ConversionPlan::forDataSource($config, $dsConfig),
            $fills,
        );
    }

    /**
     * Politika, kterou má mít mapa oblasti v daném způsobu: `skip` u oblasti,
     * která se nepřevádí; mapě se `skip` v jiném způsobu výchozí politika
     * konektoru; jinak se politika nemění — je to rozhodnutí člověka.
     */
    public static function policyFor(AreaMode $mode, MapPolicy $current, MapPolicy $default): MapPolicy
    {
        if ($mode === AreaMode::Skip) {
            return MapPolicy::Skip;
        }
        return $current === MapPolicy::Skip ? $default : $current;
    }

    /**
     * Mapy oblasti u otevřených zdrojů převodu — podle konektoru, řádek mapy
     * ještě existovat nemusí (zakládá ho obnova map).
     *
     * @return list<array{source: array<string, mixed>, definition: MapDefinition}>
     */
    public function mapsOf(string $areaId): array
    {
        $found = [];
        foreach ($this->registry->sources() as $source) {
            if ((string) $source['state'] !== SourceState::Open->value) {
                continue;
            }
            foreach ($this->connectors->get((string) $source['source_kind'])?->maps() ?? [] as $definition) {
                if ($definition->areaId() === $areaId) {
                    $found[] = ['source' => $source, 'definition' => $definition];
                }
            }
        }
        return $found;
    }

    /**
     * Umí oblast některý otevřený zdroj převodu dodat: má pro ni mapu,
     * u oblasti `settings` (D73) jeho konektor navrhuje parametry, u oblasti
     * `records` (D113) dodává její záznamy?
     */
    public function hasSource(PlanArea $area): bool
    {
        if (!$area->isSettings() && !$area->isRecords()) {
            return $this->mapsOf($area->id) !== [];
        }
        foreach ($this->registry->sources() as $source) {
            if ((string) $source['state'] !== SourceState::Open->value) {
                continue;
            }
            $connector = $this->connectors->get((string) $source['source_kind']);
            if ($area->isSettings() ? $connector instanceof SettingsSource : ($connector !== null && RecordSourceRules::definitionOf($connector, $area->id) !== null)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Způsoby, které jde oblasti právě zvolit.
     *
     * @return list<AreaMode>
     */
    public function available(string $areaId): array
    {
        $area = $this->plan->area($areaId);
        if ($area === null) {
            return [];
        }
        $rows = $this->areas->rows();
        return AreaModeRules::available(
            $area,
            AreaStore::isLocked($rows[$areaId] ?? null),
            $this->hasSource($area),
            ScopeResolver::neededBy($this->plan, $areaId, AreaStore::modesOf($rows)),
        );
    }

    /**
     * Způsob „nerozhodnuto“ dává jen Reset oblasti ({@see AreaReset}, D88) —
     * dialog Způsob ho nenabízí.
     *
     * Změna rozsahu převodu (`Scope\ScopeSetup`, #225 D8) mění způsoby víc
     * oblastí najednou: pravidlo „nepřevádí se“ se pak ověřuje proti
     * **cílovému stavu** všech oblastí (`$targetModes`), ne proti dnešku,
     * a mapy obnoví volající jednou na konci (`$refreshMaps = false`).
     *
     * @param array<string, AreaMode>|null $targetModes způsoby oblastí po celé
     *        změně; `null` = dnešní způsoby z evidence
     * @param bool $refreshMaps obnovit mapu, které se změnila politika nebo
     *        návrhy, a přepočítat potřebu položek — `false`, když to hned
     *        po změně udělá volající celou obnovou map
     * @throws AreaRuleException oblast není v plánu, je zamčená, potřebují ji
     *         převáděné oblasti (`skip`, #225 D2), nemá mapu nebo (oblast
     *         `settings`) zdroj její parametry nenavrhuje
     * @throws \LogicException konektor porušuje pravidla definic map (z obnovy mapy)
     */
    public function change(string $areaId, AreaMode $mode, ?int $userId, ?array $targetModes = null, bool $refreshMaps = true): AreaModeChange
    {
        $area = $this->plan->area($areaId)
            ?? throw new AreaRuleException(AreaRuleException::UNKNOWN_AREA, "The conversion plan has no area '{$areaId}'.", ['area' => $areaId]);
        $rows = $this->areas->rows();
        $row = $rows[$areaId] ?? null;
        $maps = $this->mapsOf($areaId);

        // „Nepřevádí se“ jen u oblasti, kterou nepotřebuje žádná převáděná (#225 D2).
        $neededBy = ScopeResolver::neededBy($this->plan, $areaId, $targetModes ?? AreaStore::modesOf($rows));
        $rule = AreaModeRules::violation($area, AreaStore::isLocked($row), $mode, $this->hasSource($area), $neededBy);
        if ($rule !== null) {
            throw new AreaRuleException($rule, "Area '{$areaId}' cannot be switched to the mode '{$mode->value}' ({$rule}).", [
                'area' => $area->name,
                'areas' => implode(', ', array_map(fn (string $id): string => $this->plan->area($id)?->name ?? $id, $neededBy)),
            ]);
        }

        // Navrhuje se v novém způsobu „založit“? Ve způsobech „ručně“
        // a „výchozí Shipardu“ ne (D86) — návrhy mapy se přepočítají;
        // opačným směrem se návrhy „založit“ vracejí obnovou.
        $creates = $area->proposesCreate($mode);
        $created = $area->proposesCreate(AreaStore::modeOf($row));
        // Která schválená „založit“ nový způsob vrací mezi nerozhodnutá:
        // „ručně“ všechna, „výchozí Shipardu“ jen ta s klíčem výchozích dat
        // (D91) — po Převést by na něj byl konflikt.
        $revertKeys = match (true) {
            !$area->allowsCreate($mode) => null,
            $mode === AreaMode::Standard && !$area->hasDerivedDecisions() => $this->standard->keysOf($area),
            default => [],
        };

        return NestedTransaction::run($this->db->getDibiConnection(), function () use ($areaId, $mode, $userId, $row, $maps, $creates, $created, $revertKeys, $refreshMaps): AreaModeChange {
            $this->areas->setMode($areaId, $mode, $userId);

            $refreshed = [];
            foreach ($maps as ['source' => $source, 'definition' => $definition]) {
                $map = $this->maps->findMap((int) $source['id'], $definition->id);
                if ($map === null) {
                    // Řádek založí obnova map — politiku způsobu `skip` mu dá ona.
                    continue;
                }
                $current = MapPolicy::tryFrom((string) $map['policy']) ?? MapPolicy::Block;
                $policy = self::policyFor($mode, $current, $definition->defaultPolicy);
                $reverted = $this->maps->revertApprovedCreates(
                    (int) $map['id'],
                    $this->targets->keyColumn((string) $map['target_table']),
                    $revertKeys,
                );
                if ($policy === $current && $creates === $created && $reverted === 0) {
                    continue;
                }
                if ($policy !== $current) {
                    $this->maps->setPolicy((int) $map['id'], $policy);
                }
                if ($refreshMaps && $this->refresh((string) $source['code'], $definition->id)) {
                    $refreshed[] = $source['code'] . ':' . $definition->id;
                }
            }
            // Způsob oblasti mění, co se převádí — a tím které položky map
            // převod potřebuje (#225 D4). Obnova mapy je už přepočítala.
            if ($refreshed === [] && $refreshMaps) {
                (new NeededEntries($this->db, $this->plan, $this->connectors))->recomputeAll();
            }
            return new AreaModeChange($areaId, AreaStore::modeOf($row), $mode, $refreshed);
        });
    }

    /** Obnoví mapu po změně politiky; zdroj bez snímku nebo konektoru se obnoví později sám. */
    private function refresh(string $code, string $mapId): bool
    {
        $refresher = new MapRefresher($this->db, $this->dsConfig, $this->connectors, $this->targets, $this->plan);
        try {
            $refresher->refresh($code, $mapId);
            return true;
        } catch (RawSnapshotUnavailable | ConnectorMissing) {
            return false;
        }
    }
}
