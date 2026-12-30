<?php

declare(strict_types=1);

namespace Shipard\Tests\Integration\Imports;

use Shipard\Core\Config\ConfigRuntime;
use Shipard\Module\Imports\Core\Areas\AreaConvertRules;
use Shipard\Module\Imports\Core\Areas\AreaDiffGroup;
use Shipard\Module\Imports\Core\Areas\AreaDiffItem;
use Shipard\Module\Imports\Core\Areas\AreaDiffReader;
use Shipard\Module\Imports\Core\Areas\AreaMode;
use Shipard\Module\Imports\Core\Areas\AreaRuleException;
use Shipard\Module\Imports\Core\Areas\AreaStatus;
use Shipard\Module\Imports\Core\Areas\AreaStore;
use Shipard\Module\Imports\Core\Areas\ConversionPlan;
use Shipard\Module\Imports\Core\Areas\PlanStatus;
use Shipard\Module\Imports\Core\Areas\SettingsDiffReader;
use Shipard\Module\Imports\Core\Areas\SettingsRead;
use Shipard\Module\Imports\Core\Connector\ImportConnectors;
use Shipard\Module\Imports\Core\Overview\ConversionStatus;
use Shipard\Module\Imports\Core\Raw\RawRegistry;
use Shipard\Module\Test\ImportConnector\TestSystemConnector;
use Shipard\Module\Test\ImportConnector\WithoutMaps;

/**
 * Oblast plánu bez tabulky — Parametry zdroje dat (#185 D73, task U3–U5):
 * návrhy konektoru z konfiguračního souboru snímku proti hodnotám
 * v nastavení zdroje dat, stav oblasti a způsoby.
 */
class SettingsAreaTest extends ImportMapsTestCase
{
    private const USER = 7;
    private const MONTH = 'economy.fiscalYearStartMonth';
    private const CURRENCY = 'economy.homeCurrency';
    private const VAT = 'economy.vatAgenda';

    /** @param array<string, mixed>|null $options obsah `config/options.json` (`null` = soubor na zdroji chyběl) */
    private function prepare(?array $options, array $values = []): void
    {
        $this->loadSnapshot(configFiles: [
            TestSystemConnector::OPTIONS_FILE => $options === null ? null : json_encode($options, JSON_THROW_ON_ERROR),
        ]);
        $this->openParameters($values);
    }

    private function planStatus(?ImportConnectors $connectors = null): PlanStatus
    {
        $connectors ??= $this->connectors();
        $source = $this->db->fetchRow('SELECT * FROM %n WHERE [id] = %i', RawRegistry::SOURCES, (int) $this->sourceRow($this->code)['id']);
        $this->assertNotNull($source);
        return PlanStatus::load(
            $this->db,
            ConversionPlan::fromConfig(null),
            $connectors,
            new AreaDiffReader($this->db, $this->tables, ConfigRuntime::load($this->realDsPath, 'cs')),
            $source,
            ConversionStatus::load($this->db, $connectors, $source, ConversionPlan::fromConfig(null)),
            new SettingsDiffReader($this->db, $this->dsConfig, $connectors),
        );
    }

    private function parametersArea(?ImportConnectors $connectors = null): AreaStatus
    {
        $area = $this->planStatus($connectors)->area(self::AREA_PARAMETERS);
        $this->assertNotNull($area);
        return $area;
    }

    /** @return array<string, list<string>> skupina → klíče parametrů */
    private static function groupsOf(AreaStatus $area): array
    {
        $groups = [];
        foreach (AreaDiffGroup::cases() as $group) {
            $keys = array_map(static fn (AreaDiffItem $item): string => (string) $item->key, $area->diff?->items($group) ?? []);
            if ($keys !== []) {
                $groups[$group->value] = $keys;
            }
        }
        return $groups;
    }

    private function refuse(AreaMode $mode, ?ImportConnectors $connectors = null): string
    {
        try {
            $this->areaModes($connectors)->change(self::AREA_PARAMETERS, $mode, self::USER);
        } catch (AreaRuleException $e) {
            return $e->rule;
        }
        $this->fail("Způsob {$mode->value} oblasti Parametry měl být odmítnut.");
    }

    public function testUndecidedAreaHasNoPlanAndOffersSourceAndManual(): void
    {
        $this->prepare(['firstFiscalYearMonth' => 4, 'currency' => 'eur', 'vatPayer' => true]);

        $area = $this->parametersArea();
        $this->assertSame(['undecided', false, true], [$area->state->value, $area->stale, $area->hasSource()]);
        $this->assertNull($area->diff);
        $this->assertNull($area->map);
        $this->assertSame('undecided', $this->planStatus()->stepOf(self::AREA_PARAMETERS)?->state->value);

        // Povinná oblast se nevynechává.
        $this->assertSame([AreaMode::Source, AreaMode::Manual], $this->areaModes()->available(self::AREA_PARAMETERS));
        $this->assertSame(AreaRuleException::NOT_OPTIONAL, $this->refuse(AreaMode::Skip));
    }

    public function testSourceModeComparesTheProposalsWithTheSettings(): void
    {
        // Nerozhodnuté parametry: všechny tři návrhy jsou k zápisu.
        $this->prepare(['firstFiscalYearMonth' => 4, 'currency' => 'eur', 'vatPayer' => true]);
        $this->areaModes()->change(self::AREA_PARAMETERS, AreaMode::Source, self::USER);
        $this->assertSame(['source', self::USER], [(string) $this->area(self::AREA_PARAMETERS)['mode'], (int) $this->area(self::AREA_PARAMETERS)['mode_by']]);

        $area = $this->parametersArea();
        $this->assertSame('toConvert', $area->state->value);
        $this->assertSame(['create' => [self::MONTH, self::CURRENCY, self::VAT]], self::groupsOf($area));
        $this->assertSame(
            [[self::MONTH => 4], [self::CURRENCY => 'eur'], [self::VAT => true]],
            array_map(static fn (AreaDiffItem $item): array => $item->values, $area->diff->items(AreaDiffGroup::Create)),
        );
        $row = $area->settings?->diff?->row(self::MONTH);
        $this->assertSame([4, 4, null, 'options.json: firstFiscalYearMonth = 4'], [$row?->proposal, $row?->value, $row?->current, $row?->reason]);
        // Nic se nezapsalo — plán je jen výpočet.
        $this->assertSame([self::MONTH => null, self::CURRENCY => null, self::VAT => null], $this->parameters());

        // Rozhodnutý shodný parametr se nemění, rozhodnutý odlišný je konflikt.
        $this->openParameters([self::MONTH => 4, self::CURRENCY => 'czk']);
        $this->areaModes()->change(self::AREA_PARAMETERS, AreaMode::Source, self::USER);
        $area = $this->parametersArea();
        $this->assertSame('toConvert', $area->state->value);
        $this->assertSame(
            ['create' => [self::VAT], 'conflict' => [self::CURRENCY], 'unchanged' => [self::MONTH]],
            self::groupsOf($area),
        );
        $this->assertSame(AreaDiffItem::REASON_SETTING_DIFFERS, $area->diff->items(AreaDiffGroup::Conflict)[0]->reason);
        $this->assertSame([1, 1], [$area->diff->operations(), $area->diff->findings()]);

        // Všechno shodné: oblast je vyrovnaná a jde zamknout.
        $this->openParameters([self::MONTH => 4, self::CURRENCY => 'eur', self::VAT => true]);
        $this->areaModes()->change(self::AREA_PARAMETERS, AreaMode::Source, self::USER);
        $area = $this->parametersArea();
        $this->assertSame(['ready', true], [$area->state->value, $area->diff->isSettled()]);
        (new AreaStore($this->db))->setLocked(self::AREA_PARAMETERS, true, self::USER);
        $this->assertSame('done', $this->parametersArea()->state->value);
    }

    public function testMissingAndInvalidProposalsAreFindings(): void
    {
        // Soubor na zdroji nebyl: nerozhodnutý parametr nemá odkud vzít hodnotu.
        $this->prepare(null);
        $this->areaModes()->change(self::AREA_PARAMETERS, AreaMode::Source, self::USER);
        $area = $this->parametersArea();
        $this->assertSame(['blocked' => [self::MONTH, self::CURRENCY, self::VAT]], self::groupsOf($area));
        $this->assertSame(
            [AreaDiffItem::REASON_SETTING_MISSING],
            array_values(array_unique(array_map(static fn (AreaDiffItem $item): ?string => $item->reason, $area->diff->items(AreaDiffGroup::Blocked)))),
        );
        // Převést nemá co zapsat: „Nejde převést“, ne „K převedení“ bez tlačítka (#225 D19).
        $this->assertSame(['findings', false, 3], [$area->state->value, $area->diff->isSettled(), $area->diff->findings()]);
        $this->assertSame([3, 3, 0], [$area->stuckFindings(), $area->findingsToShow(), $area->conflicts()]);

        // Rozhodnutý parametr bez návrhu zdroj nepotřebuje.
        $this->openParameters([self::MONTH => 1, self::CURRENCY => 'czk', self::VAT => false]);
        $this->areaModes()->change(self::AREA_PARAMETERS, AreaMode::Source, self::USER);
        $area = $this->parametersArea();
        $this->assertSame(['unchanged' => [self::MONTH, self::CURRENCY, self::VAT]], self::groupsOf($area));
        $this->assertSame('ready', $area->state->value);
    }

    public function testProposalTheSettingsWouldRefuseIsBlocked(): void
    {
        $this->prepare(['firstFiscalYearMonth' => 13, 'currency' => 'czk', 'vatPayer' => false]);
        $this->areaModes()->change(self::AREA_PARAMETERS, AreaMode::Source, self::USER);

        $area = $this->parametersArea();
        $this->assertSame(['create' => [self::CURRENCY, self::VAT], 'blocked' => [self::MONTH]], self::groupsOf($area));
        $row = $area->settings?->diff?->row(self::MONTH);
        $this->assertSame([AreaDiffItem::REASON_SETTING_INVALID, 13], [$row?->finding, $row?->proposal]);
        $this->assertStringContainsString('Allowed: integer 1-12', (string) $row?->note);
    }

    public function testManualModeWaitsForTheUndecidedParameters(): void
    {
        $this->prepare(['firstFiscalYearMonth' => 4, 'currency' => 'eur', 'vatPayer' => true], [self::CURRENCY => 'czk']);
        $this->areaModes()->change(self::AREA_PARAMETERS, AreaMode::Manual, self::USER);

        // Návrhy zdroje se ve způsobu „ručně“ nečtou — čeká se na Nastavení.
        $area = $this->parametersArea();
        $this->assertSame(['toDecide' => [self::MONTH, self::VAT], 'unchanged' => [self::CURRENCY]], self::groupsOf($area));
        $this->assertSame(['toDecide', 2], [$area->state->value, $area->toDecide()]);

        $this->openParameters([self::MONTH => 1, self::CURRENCY => 'czk', self::VAT => false]);
        $this->areaModes()->change(self::AREA_PARAMETERS, AreaMode::Manual, self::USER);
        $this->assertSame('ready', $this->parametersArea()->state->value);

        // Zamčená ručně plněná oblast je hotová bez ohledu na hodnoty.
        $this->openParameters();
        $this->areaModes()->change(self::AREA_PARAMETERS, AreaMode::Manual, self::USER);
        (new AreaStore($this->db))->setLocked(self::AREA_PARAMETERS, true, self::USER);
        $this->assertSame('done', $this->parametersArea()->state->value);
    }

    public function testConnectorWithoutSettingsSourceLeavesOnlyTheManualMode(): void
    {
        $this->prepare(['firstFiscalYearMonth' => 4]);
        $connectors = new ImportConnectors([TestSystemConnector::KIND => new WithoutMaps()]);

        $this->assertSame([AreaMode::Manual], $this->areaModes($connectors)->available(self::AREA_PARAMETERS));
        $this->assertSame(AreaRuleException::NO_SETTINGS_SOURCE, $this->refuse(AreaMode::Source, $connectors));
        $this->assertFalse($this->parametersArea($connectors)->hasSource());

        // Způsob zvolený dřív, než konektor návrhy přestal dávat: oblast není aktuální.
        $this->areaModes()->change(self::AREA_PARAMETERS, AreaMode::Source, self::USER);
        $status = $this->planStatus($connectors);
        $area = $status->area(self::AREA_PARAMETERS);
        $this->assertSame(['stale', true], [$area?->state->value, $area?->stale]);
        $this->assertSame(SettingsRead::NO_SOURCE, $area?->settings?->problem);
        $this->assertSame(AreaRuleException::NO_SETTINGS_SOURCE, AreaConvertRules::violation($area, $status->stepOf(self::AREA_PARAMETERS)));
    }

    public function testConnectorGetsTheConvertedPeriodOfTheSource(): void
    {
        // Hodnota, která stojí na prvním převáděném roce: bez zvoleného roku
        // ji zdroj nenavrhne.
        $this->prepare([TestSystemConnector::OPTION_MONTH_OF_FIRST_YEAR => true, 'currency' => 'czk', 'vatPayer' => true]);
        $this->areaModes()->change(self::AREA_PARAMETERS, AreaMode::Source, self::USER);
        $this->assertSame(['create' => [self::CURRENCY, self::VAT], 'blocked' => [self::MONTH]], self::groupsOf($this->parametersArea()));

        // Se zvoleným rokem dostane konektor jeho začátek — stejné období jako mapy.
        $this->db->updateWhere(
            RawRegistry::SOURCES,
            ['first_fiscal_year' => '2023', 'convert_from' => '2023-04-01'],
            '[id] = %i',
            (int) $this->sourceRow($this->code)['id'],
        );
        $area = $this->parametersArea();
        $this->assertSame(['create' => [self::MONTH, self::CURRENCY, self::VAT]], self::groupsOf($area));
        $row = $area->settings?->diff?->row(self::MONTH);
        $this->assertSame([4, 'first converted year starts 2023-04-01'], [$row?->proposal, $row?->reason]);
    }

    public function testUnreadableConfigFileMakesTheAreaStale(): void
    {
        $this->loadSnapshot(configFiles: [TestSystemConnector::OPTIONS_FILE => '{"firstFiscalYearMonth": ']);
        $this->openParameters();
        $this->areaModes()->change(self::AREA_PARAMETERS, AreaMode::Source, self::USER);

        $status = $this->planStatus();
        $area = $status->area(self::AREA_PARAMETERS);
        $this->assertSame(['stale', true], [$area?->state->value, $area?->stale]);
        $this->assertNull($area?->diff);
        $this->assertSame(SettingsRead::UNAVAILABLE, $area?->settings?->problem);
        $this->assertStringContainsString(TestSystemConnector::OPTIONS_FILE, (string) $area?->settings?->detail);
        $this->assertSame(AreaRuleException::SETTINGS_UNAVAILABLE, AreaConvertRules::violation($area, $status->stepOf(self::AREA_PARAMETERS)));

        // Nový čitelný snímek oblast vrátí mezi převáděné.
        $this->loadSnapshot(configFiles: [TestSystemConnector::OPTIONS_FILE => '{"firstFiscalYearMonth": 7}']);
        $area = $this->parametersArea();
        $this->assertSame('toConvert', $area->state->value);
        $this->assertSame(['create' => [self::MONTH], 'blocked' => [self::CURRENCY, self::VAT]], self::groupsOf($area));
    }
}
