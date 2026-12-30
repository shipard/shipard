<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Imports\Core\Areas;

use PHPUnit\Framework\TestCase;
use Shipard\Module\Imports\Core\Areas\AreaDiffGroup;
use Shipard\Module\Imports\Core\Areas\AreaDiffItem;
use Shipard\Module\Imports\Core\Areas\AreaMode;
use Shipard\Module\Imports\Core\Areas\AreaState;
use Shipard\Module\Imports\Core\Areas\SettingsDiff;
use Shipard\Module\Imports\Core\Areas\SettingsDiffRow;
use Shipard\Module\Imports\Core\Connector\SettingProposal;

/**
 * Plán převodu oblasti bez tabulky — parametry zdroje dat (#185 D73,
 * tasks/import-setup-params.md U5).
 */
class SettingsDiffTest extends TestCase
{
    private const MONTH = 'economy.fiscalYearStartMonth';
    private const CURRENCY = 'economy.homeCurrency';
    private const VAT = 'economy.vatAgenda';
    private const KEYS = [self::MONTH, self::CURRENCY, self::VAT];

    /** @return list<SettingProposal> */
    private static function proposals(mixed ...$values): array
    {
        $proposals = [];
        foreach ($values as $key => $value) {
            $proposals[] = new SettingProposal((string) $key, $value, "options.json: {$key}");
        }
        return $proposals;
    }

    /** @return array<string, string> klíč → skupina */
    private static function groupsOf(SettingsDiff $diff): array
    {
        return array_column(array_map(static fn (SettingsDiffRow $row): array => [$row->key, $row->group->value], $diff->rows), 1, 0);
    }

    public function testUndecidedParametersWithAProposalAreSet(): void
    {
        $diff = SettingsDiff::fromSource(self::KEYS, self::proposals(...[self::MONTH => '4', self::CURRENCY => 'eur', self::VAT => true]), []);

        $this->assertSame([self::MONTH => 'create', self::CURRENCY => 'create', self::VAT => 'create'], self::groupsOf($diff));
        $month = $diff->row(self::MONTH);
        $this->assertSame('4', $month?->proposal, 'návrh, jak ho dal konektor');
        $this->assertSame(4, $month?->value, 'hodnota po validaci Nastavení');
        $this->assertNull($month?->current);
        $this->assertFalse($month?->isDecided());
        $this->assertSame('options.json: ' . self::MONTH, $month?->reason);
        $this->assertNull($month?->finding);
        $this->assertTrue($diff->row(self::VAT)?->value);

        // Tentýž plán ve skupinách tabulkové oblasti: „nastavit“ je „založit“.
        $area = $diff->diff();
        $this->assertSame(3, $area->count(AreaDiffGroup::Create));
        $this->assertSame(3, $area->operations());
        $this->assertSame(0, $area->findings());
        $this->assertFalse($area->isSettled());
        $items = $area->items(AreaDiffGroup::Create);
        $this->assertSame([self::MONTH, self::CURRENCY, self::VAT], array_map(static fn (AreaDiffItem $i): string => $i->sourceKey, $items));
        $this->assertSame([self::MONTH => 4], $items[0]->values);
        $this->assertSame([self::VAT => true], $items[2]->values);
        $this->assertSame(AreaState::ToConvert, AreaState::of(AreaMode::Source, false, true, false, $area));
    }

    public function testDecidedParameterEqualToTheProposalIsUnchanged(): void
    {
        $diff = SettingsDiff::fromSource(
            self::KEYS,
            self::proposals(...[self::MONTH => 4, self::CURRENCY => 'eur', self::VAT => 'false']),
            // Uložené hodnoty mohou mít jiný typ než návrh.
            [self::MONTH => '4', self::CURRENCY => 'eur', self::VAT => false],
        );

        $this->assertSame([self::MONTH => 'unchanged', self::CURRENCY => 'unchanged', self::VAT => 'unchanged'], self::groupsOf($diff));
        $this->assertTrue($diff->row(self::VAT)?->isDecided(), 'false je rozhodnutá hodnota');
        $this->assertTrue($diff->diff()->isSettled());
        $this->assertSame(AreaState::Ready, AreaState::of(AreaMode::Source, false, true, false, $diff->diff()));
    }

    public function testDecidedParameterDifferentFromTheProposalIsAConflictAndIsNotOverwritten(): void
    {
        $diff = SettingsDiff::fromSource(self::KEYS, self::proposals(...[self::MONTH => 4, self::VAT => true]), [self::MONTH => 1, self::CURRENCY => 'czk', self::VAT => false]);

        $this->assertSame([self::MONTH => 'conflict', self::CURRENCY => 'unchanged', self::VAT => 'conflict'], self::groupsOf($diff));
        $month = $diff->row(self::MONTH);
        $this->assertSame(AreaDiffItem::REASON_SETTING_DIFFERS, $month?->finding);
        $this->assertSame([4, 1], [$month?->value, $month?->current]);

        $area = $diff->diff();
        $this->assertSame(0, $area->operations(), 'konflikt se nezapisuje');
        $this->assertSame(2, $area->findings());
        $this->assertSame(AreaDiffItem::REASON_SETTING_DIFFERS, $area->items(AreaDiffGroup::Conflict)[0]->reason);
        $this->assertSame([], $area->items(AreaDiffGroup::Conflict)[0]->values);
        // Převést nemá co zapsat a parametr nepřepíše — oblast není „k převedení“ (#225 D19).
        $this->assertSame(AreaState::Findings, AreaState::of(AreaMode::Source, false, true, false, $area));
    }

    public function testParameterWithoutAProposalIsUnchangedWhenDecidedAndMissingOtherwise(): void
    {
        $diff = SettingsDiff::fromSource(self::KEYS, [], [self::CURRENCY => 'czk']);

        $this->assertSame([self::MONTH => 'blocked', self::CURRENCY => 'unchanged', self::VAT => 'blocked'], self::groupsOf($diff));
        $missing = $diff->row(self::MONTH);
        $this->assertSame(AreaDiffItem::REASON_SETTING_MISSING, $missing?->finding);
        $this->assertFalse($missing?->proposed);
        $this->assertNull($missing?->reason);
        $this->assertSame(2, $diff->diff()->count(AreaDiffGroup::Blocked));
        $this->assertFalse($diff->diff()->isSettled(), 'chybějící parametr oblast blokuje');
        $this->assertCount(2, $diff->rows(AreaDiffGroup::Blocked));
    }

    public function testProposalThatFailsTheValidationOfSettingsIsBlockedWithItsMessage(): void
    {
        $diff = SettingsDiff::fromSource(
            self::KEYS,
            self::proposals(...[self::MONTH => 13, self::CURRENCY => 'EURO', self::VAT => 'maybe']),
            // Rozhodnutý parametr neplatný návrh neomlouvá — zdroj nese něco, čemu převod nerozumí.
            [self::CURRENCY => 'czk'],
        );

        $this->assertSame([self::MONTH => 'blocked', self::CURRENCY => 'blocked', self::VAT => 'blocked'], self::groupsOf($diff));
        $month = $diff->row(self::MONTH);
        $this->assertSame(AreaDiffItem::REASON_SETTING_INVALID, $month?->finding);
        $this->assertSame(13, $month?->proposal);
        $this->assertNull($month?->value);
        $this->assertStringContainsString('Allowed: integer 1-12', (string) $month?->note);
        $this->assertSame('czk', $diff->row(self::CURRENCY)?->current);
        $this->assertSame(0, $diff->diff()->operations());
        $this->assertSame(3, $diff->diff()->findings());
    }

    public function testProposalsOfOtherAreasAreIgnoredAndTheOrderIsThePlanOrder(): void
    {
        $diff = SettingsDiff::fromSource(
            [self::VAT, self::MONTH],
            self::proposals(...[self::MONTH => 1, self::CURRENCY => 'eur', self::VAT => false]),
            [],
        );

        $this->assertSame([self::VAT, self::MONTH], array_map(static fn (SettingsDiffRow $r): string => $r->key, $diff->rows));
        $this->assertNull($diff->row(self::CURRENCY));
        $this->assertFalse($diff->row(self::VAT)?->value);
    }

    public function testManualModeWaitsForUndecidedParametersAndReadsNoProposals(): void
    {
        $diff = SettingsDiff::manual(self::KEYS, [self::MONTH => 1, self::VAT => false]);

        $this->assertSame([self::MONTH => 'unchanged', self::CURRENCY => 'toDecide', self::VAT => 'unchanged'], self::groupsOf($diff));
        $this->assertFalse($diff->row(self::CURRENCY)?->proposed);
        $area = $diff->diff();
        $this->assertSame(1, $area->count(AreaDiffGroup::ToDecide));
        // Ručně: nerozhodnutý parametr čeká na člověka, pak je oblast připravená.
        $this->assertSame(AreaState::ToDecide, AreaState::of(AreaMode::Manual, false, false, false, $area));
        $this->assertSame(
            AreaState::Ready,
            AreaState::of(AreaMode::Manual, false, false, false, SettingsDiff::manual(self::KEYS, [self::MONTH => 1, self::CURRENCY => 'czk', self::VAT => true])->diff()),
        );
        // Zamčená ruční oblast zůstává hotová, i když někdo parametr smazal.
        $this->assertSame(AreaState::Done, AreaState::of(AreaMode::Manual, true, false, false, $area));
    }
}
