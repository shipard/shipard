<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas;

use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Logging\ErrorLogger;
use Shipard\Core\Settings\SettingsStore;
use Shipard\Module\Imports\Core\Connector\ImportConnectors;
use Shipard\Module\Imports\Core\Connector\ImportPeriod;
use Shipard\Module\Imports\Core\Connector\SettingProposal;
use Shipard\Module\Imports\Core\Connector\SettingsSource;
use Shipard\Module\Imports\Core\Connector\SettingsSourceRules;
use Shipard\Module\Imports\Core\Raw\RawSnapshotReader;
use Shipard\Module\Imports\Core\Raw\RawSnapshotUnavailable;

/**
 * Čtení podkladů plánu převodu oblasti `settings` (#185 D73, task U5):
 * návrhy konektoru z aktivního snímku ({@see SettingsSource}) a současné
 * hodnoty parametrů — **jeden dotaz na nastavení**, návrhy konektor počítá
 * ze snímku při každém čtení (nikam se neukládají) a pro převáděné období
 * zdroje ({@see ImportPeriod::ofRecords()}). Výpočet dělá {@see SettingsDiff}.
 *
 * Způsob „ručně“ konektor ani snímek nepotřebuje. Plán „ze zdroje“ nejde
 * spočítat bez `SettingsSource`, bez aktivního snímku a s konfiguračním
 * souborem, který nejde přečíst — výsledek pak nese důvod
 * ({@see SettingsRead}) a oblast není aktuální.
 */
final class SettingsDiffReader
{
    /** @var list<string>|null klíče oblastí `settings` celého plánu */
    private ?array $planKeys = null;

    public function __construct(
        private readonly DataSourceConnection $db,
        private readonly DataSourceConfig $dsConfig,
        private readonly ImportConnectors $connectors,
        private readonly ?ConfigRuntime $config = null,
    ) {
    }

    /** Navrhuje konektor zdroje parametry zdroje dat? */
    public function hasSource(string $sourceKind): bool
    {
        return $this->connectors->get($sourceKind) instanceof SettingsSource;
    }

    /**
     * Plán převodu oblasti podle jejího způsobu: „ze zdroje“ s návrhy
     * konektoru, „ručně“ bez nich. Nerozhodnutá oblast plán nemá.
     *
     * @param array<string, mixed> $source řádek zdroje převodu
     * @throws \LogicException konektor porušuje pravidla návrhů ({@see SettingsSourceRules})
     */
    public function read(PlanArea $area, array $source, AreaMode $mode): ?SettingsRead
    {
        return match ($mode) {
            AreaMode::Source => $this->fromSource($area, $source),
            AreaMode::Manual => SettingsRead::of(SettingsDiff::manual($area->parameters, $this->current($area))),
            default => null,
        };
    }

    /**
     * Co by oblast dostala „ze zdroje“ — pro detail oblasti, i když způsob
     * ještě nikdo nezvolil.
     *
     * @param array<string, mixed> $source řádek zdroje převodu
     * @throws \LogicException konektor porušuje pravidla návrhů
     */
    public function fromSource(PlanArea $area, array $source): SettingsRead
    {
        $kind = (string) $source['source_kind'];
        $connector = $this->connectors->get($kind);
        if (!$connector instanceof SettingsSource) {
            return SettingsRead::failed(SettingsRead::NO_SOURCE);
        }

        $raw = null;
        try {
            $raw = RawSnapshotReader::forSource($this->db, $this->dsConfig, (string) $source['code']);
            $proposals = $connector->settingProposals($raw, ImportPeriod::ofRecords($source, $raw->snapshotAt()));
        } catch (RawSnapshotUnavailable $e) {
            return SettingsRead::failed(SettingsRead::UNAVAILABLE, $e->getMessage());
        } catch (\Throwable $e) {
            // Chyba konektoru nebo surové databáze přehled neshodí — jde do logu.
            ErrorLogger::logException($e, 'Setting proposals of an import source');
            return SettingsRead::failed(SettingsRead::UNAVAILABLE);
        } finally {
            $raw?->disconnect();
        }

        $violations = SettingsSourceRules::violations($kind, $proposals, $this->planKeys());
        if ($violations !== []) {
            throw new \LogicException(implode('; ', $violations));
        }
        /** @var list<SettingProposal> $proposals */
        return SettingsRead::of(SettingsDiff::fromSource($area->parameters, $proposals, $this->current($area)));
    }

    /**
     * Současné hodnoty parametrů oblasti — vždy čerstvě, po Převést se mění.
     *
     * @return array<string, mixed>
     */
    private function current(PlanArea $area): array
    {
        return (new SettingsStore($this->db))->getMany($area->parameters);
    }

    /**
     * Klíče, které konektor smí navrhovat: parametry oblastí `settings`
     * **celého** plánu — i oblastí, které zdroj dat kvůli modulům nevidí.
     *
     * @return list<string>
     */
    private function planKeys(): array
    {
        return $this->planKeys ??= ConversionPlan::fromConfig($this->config)->settingKeys();
    }
}
