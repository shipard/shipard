<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Imports\Core\Areas;

use PHPUnit\Framework\TestCase;
use Shipard\Module\Imports\Core\Areas\AreaMode;
use Shipard\Module\Imports\Core\Areas\AreaModeRules;
use Shipard\Module\Imports\Core\Areas\AreaModes;
use Shipard\Module\Imports\Core\Areas\AreaRuleException;
use Shipard\Module\Imports\Core\Areas\AreaStore;
use Shipard\Module\Imports\Core\Areas\PlanArea;
use Shipard\Module\Imports\Core\Maps\MapPolicy;

/**
 * Pravidla způsobů oblasti převodu a politika mapy podle způsobu
 * (#185 D67, task U3).
 */
class AreaModeRulesTest extends TestCase
{
    private static function area(bool $optional = false): PlanArea
    {
        return new PlanArea('costCenters', 'Cost centers', 'economy_codebooks_cost_centers', 'codebooks', $optional);
    }

    public function testSkipNeedsAnOptionalAreaAndSourceNeedsAMap(): void
    {
        $required = self::area();
        $optional = self::area(optional: true);

        $this->assertSame(AreaRuleException::NOT_OPTIONAL, AreaModeRules::violation($required, false, AreaMode::Skip, true));
        $this->assertNull(AreaModeRules::violation($optional, false, AreaMode::Skip, false));
        $this->assertSame(AreaRuleException::NO_MAP, AreaModeRules::violation($required, false, AreaMode::Source, false));
        $this->assertNull(AreaModeRules::violation($required, false, AreaMode::Source, true));
        $this->assertNull(AreaModeRules::violation($required, false, AreaMode::Manual, false));
    }

    public function testSettingsAreaIsFilledFromTheSourceOnlyWhenTheConnectorProposesItsParameters(): void
    {
        $settings = new PlanArea('parameters', 'Parameters', null, 'setup', kind: PlanArea::KIND_SETTINGS, parameters: ['economy.homeCurrency']);

        $this->assertNull(AreaModeRules::violation($settings, false, AreaMode::Source, true));
        $this->assertSame(AreaRuleException::NO_SETTINGS_SOURCE, AreaModeRules::violation($settings, false, AreaMode::Source, false));
        $this->assertNull(AreaModeRules::violation($settings, false, AreaMode::Manual, false));
        // Oblast bez tabulky vynechat nejde — parametry zdroj dat potřebuje vždy.
        $this->assertSame(AreaRuleException::NOT_OPTIONAL, AreaModeRules::violation($settings, false, AreaMode::Skip, true));
        $this->assertSame([AreaMode::Source, AreaMode::Manual], AreaModeRules::available($settings, false, true));
        $this->assertSame([AreaMode::Manual], AreaModeRules::available($settings, false, false));
        $this->assertSame([], AreaModeRules::available($settings, true, true));
    }

    /** Oblast záznamů (#185 D113) plní jen zdroj — i bez konektoru, který záznamy dodává. */
    public function testRecordsAreaIsFilledOnlyFromTheSource(): void
    {
        $documents = new PlanArea('documents', 'Documents', 'docs_core_heads', 'documents', kind: PlanArea::KIND_RECORDS, format: 'shpd.docs.document.v1');

        foreach ([true, false] as $hasSource) {
            $this->assertNull(AreaModeRules::violation($documents, false, AreaMode::Source, $hasSource));
            $this->assertNull(AreaModeRules::violation($documents, false, AreaMode::Undecided, $hasSource));
            foreach ([AreaMode::Manual, AreaMode::Standard, AreaMode::Skip] as $mode) {
                $this->assertSame(AreaRuleException::RECORDS_FROM_SOURCE_ONLY, AreaModeRules::violation($documents, false, $mode, $hasSource), $mode->value);
            }
            $this->assertSame([AreaMode::Source], AreaModeRules::available($documents, false, $hasSource));
        }
        $this->assertSame(AreaRuleException::LOCKED, AreaModeRules::violation($documents, true, AreaMode::Source, true));
        $this->assertSame([], AreaModeRules::available($documents, true, true));
    }

    /** Výchozí data Shipardu (#185 D84) a oblast, kterou zdroj neplní (D85). */
    public function testStandardNeedsAFillAndSourceNeedsAnAreaFilledFromTheSource(): void
    {
        $accounts = new PlanArea('accounts', 'Accounts', 'economy_accounting_accounts', 'chart', standard: 'accountChart');
        $balances = new PlanArea('balances', 'Balances', 'economy_accbal_balances', 'chart', standard: 'balances', fromSource: false);
        $manualOnly = new PlanArea('notes', 'Notes', 'economy_accbal_balances', 'chart', fromSource: false);

        $this->assertSame(AreaRuleException::NO_STANDARD, AreaModeRules::violation(self::area(), false, AreaMode::Standard, true));
        $this->assertNull(AreaModeRules::violation($accounts, false, AreaMode::Standard, false));
        $this->assertNull(AreaModeRules::violation($accounts, false, AreaMode::Source, true));
        $this->assertNull(AreaModeRules::violation($balances, false, AreaMode::Standard, false));
        // Ani s mapou (kterou mít nesmí) oblast ze zdroje plnit nejde.
        $this->assertSame(AreaRuleException::NOT_FROM_SOURCE, AreaModeRules::violation($balances, false, AreaMode::Source, true));
        $this->assertSame(AreaRuleException::NOT_FROM_SOURCE, AreaModeRules::violation($manualOnly, false, AreaMode::Source, false));
        $this->assertSame(AreaRuleException::NO_STANDARD, AreaModeRules::violation($manualOnly, false, AreaMode::Standard, false));
        $this->assertNull(AreaModeRules::violation($manualOnly, false, AreaMode::Manual, false));
        $this->assertSame(AreaRuleException::LOCKED, AreaModeRules::violation($accounts, true, AreaMode::Standard, true));

        // Nabídka dialogu Způsob: výchozí data hned za zdrojem.
        $this->assertSame([AreaMode::Source, AreaMode::Standard, AreaMode::Manual], AreaModeRules::available($accounts, false, true));
        $this->assertSame([AreaMode::Standard, AreaMode::Manual], AreaModeRules::available($accounts, false, false));
        $this->assertSame([AreaMode::Standard, AreaMode::Manual], AreaModeRules::available($balances, false, true));
        $this->assertSame([AreaMode::Manual], AreaModeRules::available($manualOnly, false, true));
    }

    /** Mapa bez způsobu „ze zdroje“ (#185 D137): zdroj dodává jen hodnoty navíc k výchozím datům. */
    public function testAreaWithoutTheSourceModeKeepsItsMapForTheDefaultsAndManual(): void
    {
        $units = new PlanArea('units', 'Units', 'core_units', 'items', standard: 'units', sourceMode: false);

        $this->assertFalse($units->allowsSourceMode());
        $this->assertTrue($units->fromSource, 'mapu oblast má');
        // S mapou i bez ní „ze zdroje“ nejde; jiný kód než u oblasti, kterou zdroj neplní vůbec.
        foreach ([true, false] as $hasMap) {
            $this->assertSame(AreaRuleException::NO_SOURCE_MODE, AreaModeRules::violation($units, false, AreaMode::Source, $hasMap));
            $this->assertNull(AreaModeRules::violation($units, false, AreaMode::Standard, $hasMap));
            $this->assertNull(AreaModeRules::violation($units, false, AreaMode::Manual, $hasMap));
            // Dialog Způsob „ze zdroje“ nenabídne.
            $this->assertSame([AreaMode::Standard, AreaMode::Manual], AreaModeRules::available($units, false, $hasMap));
        }
        $this->assertSame(AreaRuleException::LOCKED, AreaModeRules::violation($units, true, AreaMode::Source, true));

        // Vlastnost přežije zúžení odkazů plánu zdroje dat.
        $this->assertFalse($units->withReferences([])->sourceMode);
        $this->assertTrue((new PlanArea('kinds', 'Kinds', 'economy_items_kinds', 'items'))->allowsSourceMode());
        $this->assertFalse((new PlanArea('balances', 'Balances', 'economy_accbal_balances', 'chart', fromSource: false))->allowsSourceMode());
    }

    public function testLockedAreaKeepsItsMode(): void
    {
        foreach (AreaMode::choices() as $mode) {
            $this->assertSame(AreaRuleException::LOCKED, AreaModeRules::violation(self::area(optional: true), true, $mode, true), $mode->value);
        }
        $this->assertSame([], AreaModeRules::available(self::area(optional: true), true, true));
    }

    public function testAvailableModesFollowTheRules(): void
    {
        $this->assertSame([AreaMode::Source, AreaMode::Manual, AreaMode::Skip], AreaModeRules::available(self::area(optional: true), false, true));
        $this->assertSame([AreaMode::Source, AreaMode::Manual], AreaModeRules::available(self::area(), false, true));
        $this->assertSame([AreaMode::Manual, AreaMode::Skip], AreaModeRules::available(self::area(optional: true), false, false));
        $this->assertSame([AreaMode::Manual], AreaModeRules::available(self::area(), false, false));
        // „Nerozhodnuto“ je jen výchozí stav, zvolit nejde.
        $this->assertNotContains(AreaMode::Undecided, AreaMode::choices());
    }

    public function testPolicyOfTheMapFollowsTheMode(): void
    {
        // „Nepřevádí se“ dá `skip` každé politice.
        foreach (MapPolicy::cases() as $current) {
            $this->assertSame(MapPolicy::Skip, AreaModes::policyFor(AreaMode::Skip, $current, MapPolicy::Block), $current->value);
        }
        // Jiný způsob vrací ze `skip` výchozí politiku konektoru…
        foreach ([AreaMode::Source, AreaMode::Manual, AreaMode::Undecided] as $mode) {
            $this->assertSame(MapPolicy::Same, AreaModes::policyFor($mode, MapPolicy::Skip, MapPolicy::Same), $mode->value);
            // …a politiku, kterou mapě dal člověk, nemění.
            $this->assertSame(MapPolicy::DefaultTarget, AreaModes::policyFor($mode, MapPolicy::DefaultTarget, MapPolicy::Block), $mode->value);
        }
    }

    public function testMissingRowIsAnUndecidedUnlockedArea(): void
    {
        $this->assertSame(AreaMode::Undecided, AreaStore::modeOf(null));
        $this->assertSame(AreaMode::Undecided, AreaStore::modeOf(['mode' => 'nonsense']));
        $this->assertSame(AreaMode::Manual, AreaStore::modeOf(['mode' => 'manual']));
        $this->assertFalse(AreaStore::isLocked(null));
        $this->assertFalse(AreaStore::isLocked(['locked' => 0]));
        $this->assertTrue(AreaStore::isLocked(['locked' => 1]));
    }
}
