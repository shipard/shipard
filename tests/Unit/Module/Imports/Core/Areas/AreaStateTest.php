<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Imports\Core\Areas;

use PHPUnit\Framework\TestCase;
use Shipard\Module\Imports\Core\Areas\AreaDiff;
use Shipard\Module\Imports\Core\Areas\AreaDiffGroup;
use Shipard\Module\Imports\Core\Areas\AreaDiffItem;
use Shipard\Module\Imports\Core\Areas\AreaMode;
use Shipard\Module\Imports\Core\Areas\AreaState;
use Shipard\Module\Imports\Core\Areas\PlanArea;
use Shipard\Module\Imports\Core\Areas\SettingsDiff;
use Shipard\Module\Imports\Core\Areas\Standard\StandardMissing;
use Shipard\Module\Imports\Core\Areas\Standard\StandardPlan;
use Shipard\Module\Imports\Core\Areas\StepState;
use Shipard\Module\Imports\Core\Connector\SettingProposal;
use Shipard\Module\Imports\Core\Maps\PendingEntries;
use Shipard\Module\Imports\Core\Overview\MapCounts;

/**
 * Dopočítané stavy oblastí a kroků plánu převodu (#185 D66, D67, task U4).
 */
class AreaStateTest extends TestCase
{
    private static function diff(AreaDiffGroup ...$groups): AreaDiff
    {
        return new AreaDiff(array_map(
            // Konflikt plánu je bez dalšího konflikt kódu — tak ho plán převodu dává nejčastěji.
            static fn (AreaDiffGroup $group): AreaDiffItem => new AreaDiffItem(
                $group,
                'K',
                'Label',
                reason: $group === AreaDiffGroup::Conflict ? AreaDiffItem::REASON_KEY_TAKEN : null,
            ),
            $groups,
        ));
    }

    public function testStateOfAnAreaFollowsItsModeMapAndPlan(): void
    {
        $settled = self::diff(AreaDiffGroup::Unchanged);

        $this->assertSame(AreaState::Undecided, AreaState::of(AreaMode::Undecided, false, true, false, null));
        // „Nepřevádí se“ je hotové i bez zámku (#225 D2), „ručně“ je připravené k zamčení.
        $this->assertSame(AreaState::Done, AreaState::of(AreaMode::Skip, false, false, true, null));
        $this->assertSame(AreaState::Done, AreaState::of(AreaMode::Skip, false, true, false, null));
        $this->assertSame(AreaState::Ready, AreaState::of(AreaMode::Manual, false, false, true, null));
        // Data z jiného způsobu mají přednost (D89).
        $this->assertSame(AreaState::Mismatch, AreaState::of(AreaMode::Skip, false, true, false, null, null, 0, 3));
        $this->assertSame(AreaState::Mismatch, AreaState::of(AreaMode::Skip, true, true, false, null, null, 0, 3));

        // Ze zdroje: bez mapy nebo s neaktuální mapou nejdřív obnova.
        $this->assertSame(AreaState::Stale, AreaState::of(AreaMode::Source, false, false, false, null));
        $this->assertSame(AreaState::Stale, AreaState::of(AreaMode::Source, false, true, true, $settled));
        $this->assertSame(AreaState::ToDecide, AreaState::of(AreaMode::Source, false, true, false, self::diff(AreaDiffGroup::ToDecide, AreaDiffGroup::Create)));
        // Co Převést zapíše, je k převedení — i závislé záznamy (etapa 3b).
        foreach (AreaDiffGroup::operations() as $group) {
            $this->assertSame(AreaState::ToConvert, AreaState::of(AreaMode::Source, false, true, false, self::diff($group)), $group->value);
        }
        // Zmizelý závislý řádek, blokované založení a nevyřešený odkaz Převést nezmění (#225 D19):
        // oblast převedená není, ale „k převedení“ také ne — neměla by tlačítko.
        foreach (AreaDiffGroup::findings() as $group) {
            if ($group === AreaDiffGroup::TargetMissing || $group === AreaDiffGroup::Conflict) {
                continue;   // položky bez cíle se rozhodují znovu, konflikty mají vlastní stav — níže
            }
            $this->assertSame(AreaState::Findings, AreaState::of(AreaMode::Source, false, true, false, self::diff($group)), $group->value);
            // Je-li i co zapsat, má Převést přednost.
            $this->assertSame(AreaState::ToConvert, AreaState::of(AreaMode::Source, false, true, false, self::diff($group, AreaDiffGroup::Create)), $group->value);
        }
        $this->assertSame(AreaState::Ready, AreaState::of(AreaMode::Source, false, true, false, $settled));
        $this->assertSame(AreaState::Ready, AreaState::of(AreaMode::Source, false, true, false, self::diff()));
    }

    /**
     * Stav `conflict` (#225 D12, D19): odemčená oblast, kde Převést nemá co
     * zapsat a položka mapy má konflikt kódu — i vedle jiného nálezu. Nesmí
     * skrýt práci: má-li Převést co zapsat, je oblast dál k převedení.
     */
    public function testAreaLeftWithConflictsOnlyHasItsOwnState(): void
    {
        $state = static fn (AreaDiff $diff, bool $locked = false, ?StandardPlan $standard = null): AreaState
            => AreaState::of(AreaMode::Source, $locked, true, false, $diff, $standard);

        $this->assertSame(AreaState::Conflict, $state(self::diff(AreaDiffGroup::Conflict)));
        $this->assertSame(AreaState::Conflict, $state(self::diff(AreaDiffGroup::Conflict, AreaDiffGroup::Conflict, AreaDiffGroup::Unchanged)));
        // Převést má co zapsat: práce má přednost, konflikty počkají.
        foreach (AreaDiffGroup::operations() as $group) {
            $this->assertSame(AreaState::ToConvert, $state(self::diff(AreaDiffGroup::Conflict, $group)), $group->value);
        }
        // Výchozí data ještě nejsou doplněná (způsob „ze zdroje“ s plničem `ensure`).
        $missing = new StandardPlan(['systemAccounts' => StandardMissing::ofKeys(['395000'])]);
        $this->assertSame(AreaState::ToConvert, $state(self::diff(AreaDiffGroup::Conflict), false, $missing));
        // Jiný nález vedle konfliktu (blokováno, nevyřešený odkaz) na stavu nic nemění (D19) —
        // dřív oblast zůstala „k převedení“ bez jediného zápisu a bez tlačítka.
        foreach ([AreaDiffGroup::Blocked, AreaDiffGroup::Unresolved, AreaDiffGroup::ChildGone, AreaDiffGroup::ChildUnresolved] as $group) {
            $both = self::diff(AreaDiffGroup::Conflict, $group);
            $this->assertSame(AreaState::Conflict, $state($both), $group->value);
            $this->assertSame([1, 1], [$both->keyConflicts(), $both->stuckFindings()], $group->value);
        }
        // Výchozí data, která doplnit nejdou, drží oblast dřív než konflikt.
        $blocked = new StandardPlan(['accountChart' => StandardMissing::blocked(StandardMissing::BLOCKED_NO_CHART_KIND)]);
        $this->assertSame(AreaState::Findings, $state(self::diff(AreaDiffGroup::Conflict), false, $blocked));
        // Rozhodování a položky bez cíle jdou dřív.
        $this->assertSame(AreaState::ToDecide, $state(self::diff(AreaDiffGroup::Conflict, AreaDiffGroup::ToDecide)));
        $this->assertSame(AreaState::ToDecide, $state(self::diff(AreaDiffGroup::Conflict, AreaDiffGroup::TargetMissing)));
        // Hotová oblast zůstává hotová k převedení — rada řekne nejdřív odemknout.
        $this->assertSame(AreaState::LockedToConvert, $state(self::diff(AreaDiffGroup::Conflict), true));

        // Konflikt parametru oblasti `settings` se řeší v Nastavení a konflikt jiného důvodu
        // okno Vyřešit konflikt neumí: stav `conflict` nedostávají — jsou to nálezy, které nejdou převést.
        foreach ([AreaDiffItem::REASON_SETTING_DIFFERS, AreaDiffItem::REASON_KEY_CHANGED, AreaDiffItem::REASON_NO_VALUES] as $reason) {
            $other = new AreaDiff([new AreaDiffItem(AreaDiffGroup::Conflict, 'K', 'Label', reason: $reason)]);
            $this->assertSame([0, 1], [$other->keyConflicts(), $other->stuckFindings()], $reason);
            $this->assertSame(AreaState::Findings, $state($other), $reason);
        }
        $this->assertSame([1, 0], [self::diff(AreaDiffGroup::Conflict)->keyConflicts(), self::diff(AreaDiffGroup::Conflict)->stuckFindings()]);
        $this->assertSame([0, 0], [self::diff(AreaDiffGroup::Unchanged)->keyConflicts(), self::diff(AreaDiffGroup::Unchanged)->stuckFindings()]);
        // Položka bez cíle se rozhoduje znovu — mezi nálezy, které nejdou převést, není.
        $this->assertSame(0, self::diff(AreaDiffGroup::TargetMissing)->stuckFindings());
        // Pořadí: za rozhodováním, před převodem — krok s konfliktem i oblastí k převedení je v konfliktu.
        $this->assertSame(StepState::Conflict, StepState::of(true, [AreaState::ToConvert, AreaState::Conflict, AreaState::Done]));
        $this->assertSame(StepState::Conflict, StepState::of(true, [AreaState::Findings, AreaState::Conflict]));
        $this->assertSame(StepState::Findings, StepState::of(true, [AreaState::ToConvert, AreaState::Findings, AreaState::Done]));
        $this->assertSame(StepState::ToDecide, StepState::of(true, [AreaState::ToDecide, AreaState::Conflict]));
    }

    /**
     * Schválené „zmapovat“ na cíl, který v cílové tabulce není (#195 D151,
     * D152): odemčená oblast je k rozhodnutí, zamčená k převedení — ale až
     * když Převést nemá co dělat (nejdřív Převést, pak rozhodovat).
     */
    public function testEntriesWithoutATargetWaitForANewDecision(): void
    {
        $missing = self::diff(AreaDiffGroup::TargetMissing);
        $complete = new StandardPlan(['accountChart' => StandardMissing::none()]);
        $unfilled = new StandardPlan(['accountChart' => StandardMissing::ofKeys(['211000'])]);

        // Ze zdroje: po zápisu podle mapy a doplnění výchozích dat.
        $this->assertSame(AreaState::ToDecide, AreaState::of(AreaMode::Source, false, true, false, $missing));
        $this->assertSame(AreaState::ToDecide, AreaState::of(AreaMode::Source, false, true, false, $missing, $complete));
        $this->assertSame(AreaState::ToConvert, AreaState::of(AreaMode::Source, false, true, false, self::diff(AreaDiffGroup::TargetMissing, AreaDiffGroup::Create)));
        $this->assertSame(AreaState::ToConvert, AreaState::of(AreaMode::Source, false, true, false, $missing, $unfilled));
        // Jiný nález Převést také nevyřeší — rozhodování má přednost.
        $this->assertSame(AreaState::ToDecide, AreaState::of(AreaMode::Source, false, true, false, self::diff(AreaDiffGroup::TargetMissing, AreaDiffGroup::Blocked)));
        $this->assertSame(AreaState::ToDecide, AreaState::of(AreaMode::Source, false, true, false, self::diff(AreaDiffGroup::TargetMissing, AreaDiffGroup::ToDecide)));
        $this->assertSame(AreaState::LockedToConvert, AreaState::of(AreaMode::Source, true, true, false, $missing));

        // Výchozí Shipardu: cíl „stejného kódu“ doplní výchozí data — nejdřív Převést.
        $this->assertSame(AreaState::ToDecide, AreaState::of(AreaMode::Standard, false, true, false, $missing, $complete));
        $this->assertSame(AreaState::ToConvert, AreaState::of(AreaMode::Standard, false, true, false, $missing, $unfilled));
        $this->assertSame(AreaState::ToConvert, AreaState::of(AreaMode::Standard, false, true, false, self::diff(AreaDiffGroup::TargetMissing, AreaDiffGroup::Create), $complete));
        $this->assertSame(AreaState::LockedToConvert, AreaState::of(AreaMode::Standard, true, true, false, $missing, $complete));

        // Ručně: oblast plán nemá, počet dává volající z evidence mapy.
        $this->assertSame(AreaState::ToDecide, AreaState::of(AreaMode::Manual, false, true, false, null, null, 0, 0, 2));
        $this->assertSame(AreaState::Ready, AreaState::of(AreaMode::Manual, false, true, false, null, null, 0, 0, 0));
        $this->assertSame(AreaState::LockedToConvert, AreaState::of(AreaMode::Manual, true, true, false, null, null, 0, 0, 2));
        $this->assertSame(AreaState::Done, AreaState::of(AreaMode::Manual, true, true, false, null, null, 0, 0, 0));

        // S plánem je počet jen v něm; „nepřevádí se“ a nerozhodnutá oblast položky nemají.
        $this->assertSame(AreaState::Ready, AreaState::of(AreaMode::Source, false, true, false, self::diff(AreaDiffGroup::Unchanged), null, 0, 0, 5));
        $this->assertSame(AreaState::Done, AreaState::of(AreaMode::Skip, false, true, false, null, null, 0, 0, 5));
        $this->assertSame(AreaState::Done, AreaState::of(AreaMode::Skip, true, true, false, null, null, 0, 0, 5));
        $this->assertSame(AreaState::Undecided, AreaState::of(AreaMode::Undecided, false, true, false, null, null, 0, 0, 5));
    }

    public function testLockedAreaIsDoneOnlyWhenItsTargetMatchesTheDecisions(): void
    {
        $settled = self::diff(AreaDiffGroup::Unchanged);

        // Ručně a „nepřevádí se“ nemají co převádět — zámek je hotovo.
        foreach ([AreaMode::Skip, AreaMode::Manual, AreaMode::Undecided] as $mode) {
            foreach ([null, self::diff(AreaDiffGroup::Create)] as $diff) {
                $this->assertSame(AreaState::Done, AreaState::of($mode, true, false, true, $diff), $mode->value);
            }
        }

        // Ze zdroje: mapa musí být aktuální, jinak nejdřív obnova.
        $this->assertSame(AreaState::Stale, AreaState::of(AreaMode::Source, true, false, false, null));
        $this->assertSame(AreaState::Stale, AreaState::of(AreaMode::Source, true, true, true, $settled));
        $this->assertSame(AreaState::Stale, AreaState::of(AreaMode::Source, true, true, false, null));

        // Cíl neodpovídá zamrzlým rozhodnutím (po Přestavět z rozhodnutí) — Převést.
        // Závislé záznamy k zápisu, zmizelý závislý řádek i blokované založení: oblast převedená není (etapa 3b).
        foreach ([...AreaDiffGroup::operations(), ...AreaDiffGroup::findings()] as $group) {
            $this->assertSame(AreaState::LockedToConvert, AreaState::of(AreaMode::Source, true, true, false, self::diff($group)), $group->value);
            $this->assertSame(AreaState::LockedToConvert, AreaState::of(AreaMode::Source, true, true, false, self::diff($group, AreaDiffGroup::ToDecide)), $group->value);
        }

        // Vyrovnaný plán je hotovo; nové hodnoty ve snímku oblast neotevřou.
        $this->assertSame(AreaState::Done, AreaState::of(AreaMode::Source, true, true, false, $settled));
        $this->assertSame(AreaState::Done, AreaState::of(AreaMode::Source, true, true, false, self::diff()));
        $this->assertSame(AreaState::Done, AreaState::of(AreaMode::Source, true, true, false, self::diff(AreaDiffGroup::ToDecide, AreaDiffGroup::Unchanged)));
    }

    /**
     * Výchozí data Shipardu a parametry způsobu (#185 D84): oblast je
     * vyrovnaná až s nimi, nález (plnič nemůže doplnit, parametr rozhodnutý
     * jinak) ji drží nepřevedenou.
     */
    public function testAreaIsSettledOnlyWithItsDefaultsAndModeParameters(): void
    {
        $settled = self::diff(AreaDiffGroup::Unchanged);
        $parameter = static fn (mixed $current): SettingsDiff => SettingsDiff::fromSource(
            ['economy.accountChartSeed'],
            [new SettingProposal('economy.accountChartSeed', true, 'plan')],
            $current === null ? [] : ['economy.accountChartSeed' => $current],
        );
        $complete = new StandardPlan(['accountChart' => StandardMissing::none()], $parameter(true));
        $unsettled = [
            'missing rows' => new StandardPlan(['accountChart' => StandardMissing::ofKeys(['211000'])]),
            'blocked fill' => new StandardPlan(['accountChart' => StandardMissing::blocked(StandardMissing::BLOCKED_NO_CHART_KIND)]),
            'parameter to set' => new StandardPlan([], $parameter(null)),
            'parameter conflict' => new StandardPlan([], $parameter(false)),
        ];
        $this->assertTrue($complete->isSettled());

        // Výchozí Shipardu: mapa ani plán podle mapy nerozhodují.
        $this->assertSame(AreaState::Ready, AreaState::of(AreaMode::Standard, false, false, true, null, $complete));
        $this->assertSame(AreaState::Ready, AreaState::of(AreaMode::Standard, false, false, true, null));
        $this->assertSame(AreaState::Done, AreaState::of(AreaMode::Standard, true, false, true, null, $complete));
        // Ze zdroje: vyrovnaná mapa nestačí.
        $this->assertSame(AreaState::Ready, AreaState::of(AreaMode::Source, false, true, false, $settled, $complete));
        $this->assertSame(AreaState::Done, AreaState::of(AreaMode::Source, true, true, false, $settled, $complete));

        foreach ($unsettled as $name => $standard) {
            $this->assertFalse($standard->isSettled(), $name);
            // Co Převést doplní, je k převedení; co doplnit nejde, Převést nezmění (#225 D19).
            $open = $standard->operations() > 0 ? AreaState::ToConvert : AreaState::Findings;
            $this->assertSame(in_array($name, ['missing rows', 'parameter to set'], true), $standard->operations() > 0, $name);
            $this->assertSame($open, AreaState::of(AreaMode::Standard, false, false, true, null, $standard), $name);
            $this->assertSame(AreaState::LockedToConvert, AreaState::of(AreaMode::Standard, true, false, true, null, $standard), $name);
            $this->assertSame($open, AreaState::of(AreaMode::Source, false, true, false, $settled, $standard), $name);
            $this->assertSame(AreaState::LockedToConvert, AreaState::of(AreaMode::Source, true, true, false, $settled, $standard), $name);
            // Rozhodování a neaktuální mapa mají ve způsobu „ze zdroje“ přednost.
            $this->assertSame(AreaState::ToDecide, AreaState::of(AreaMode::Source, false, true, false, self::diff(AreaDiffGroup::ToDecide), $standard), $name);
            $this->assertSame(AreaState::Stale, AreaState::of(AreaMode::Source, false, true, true, $settled, $standard), $name);
        }
    }

    /**
     * Oblast, kterou převod nestaví (#185 D86): položky mapy bez platného
     * rozhodnutí ji drží „k rozhodnutí“ — ve způsobu „výchozí Shipardu“ až
     * po doplnění výchozích řádků, zamčenou oblast neotevřou.
     */
    public function testMapEntriesWithoutAValidDecisionKeepTheAreaToDecide(): void
    {
        $missing = new StandardPlan(['accountChart' => StandardMissing::ofKeys(['211000'])]);
        $complete = new StandardPlan(['accountChart' => StandardMissing::none()]);

        $this->assertSame(AreaState::ToDecide, AreaState::of(AreaMode::Manual, false, true, false, null, null, 3));
        $this->assertSame(AreaState::Ready, AreaState::of(AreaMode::Manual, false, true, false, null, null, 0));
        $this->assertSame(AreaState::ToDecide, AreaState::of(AreaMode::Standard, false, true, false, null, $complete, 1));
        $this->assertSame(AreaState::Ready, AreaState::of(AreaMode::Standard, false, true, false, null, $complete, 0));
        // Nejdřív Převést, pak rozhodovat — návrh „stejný kód“ potřebuje doplněné řádky.
        $this->assertSame(AreaState::ToConvert, AreaState::of(AreaMode::Standard, false, true, false, null, $missing, 1));

        // Zámek: nové hodnoty snímku oblast neotevřou.
        $this->assertSame(AreaState::Done, AreaState::of(AreaMode::Manual, true, true, false, null, null, 3));
        $this->assertSame(AreaState::Done, AreaState::of(AreaMode::Standard, true, true, false, null, $complete, 3));
        $this->assertSame(AreaState::LockedToConvert, AreaState::of(AreaMode::Standard, true, true, false, null, $missing, 3));
    }

    /**
     * Způsob „výchozí Shipardu“ s plánem z mapy (#185 D91): vlastní záznamy
     * ze schválených „založit“ se převádějí jako ve způsobu „ze zdroje“,
     * neaktuální mapa ale oblast nezastaví.
     */
    public function testStandardAreaFollowsThePlanOfItsOwnRecords(): void
    {
        $missing = new StandardPlan(['accountChart' => StandardMissing::ofKeys(['211000'])]);
        $complete = new StandardPlan(['accountChart' => StandardMissing::none()]);
        $state = static fn (bool $locked, ?AreaDiff $diff, StandardPlan $standard, bool $stale = false): AreaState
            => AreaState::of(AreaMode::Standard, $locked, true, $stale, $diff, $standard);

        // Nejdřív výchozí řádky, pak rozhodování, pak vlastní záznamy.
        $this->assertSame(AreaState::ToConvert, $state(false, self::diff(AreaDiffGroup::ToDecide), $missing));
        $this->assertSame(AreaState::ToDecide, $state(false, self::diff(AreaDiffGroup::ToDecide, AreaDiffGroup::Create), $complete));
        $this->assertSame(AreaState::ToConvert, $state(false, self::diff(AreaDiffGroup::Create), $complete));
        // Zbývají jen konflikty vlastních záznamů (#225 D12) — až po doplnění výchozích dat.
        $this->assertSame(AreaState::Conflict, $state(false, self::diff(AreaDiffGroup::Conflict), $complete));
        $this->assertSame(AreaState::ToConvert, $state(false, self::diff(AreaDiffGroup::Conflict), $missing));
        $this->assertSame(AreaState::ToConvert, $state(false, self::diff(AreaDiffGroup::Conflict, AreaDiffGroup::Create), $complete));
        $this->assertSame(AreaState::LockedToConvert, $state(true, self::diff(AreaDiffGroup::Conflict), $complete));
        $this->assertSame(AreaState::Ready, $state(false, self::diff(AreaDiffGroup::Unchanged), $complete));
        $this->assertSame(AreaState::Ready, $state(false, self::diff(AreaDiffGroup::Unchanged), $complete, true), 'neaktuální mapa oblast nezastaví');

        // Zámek: hotovo jen s výchozími daty i vlastními záznamy; nové hodnoty snímku ho neotevřou.
        $this->assertSame(AreaState::Done, $state(true, self::diff(AreaDiffGroup::ToDecide), $complete));
        $this->assertSame(AreaState::LockedToConvert, $state(true, self::diff(AreaDiffGroup::Create), $complete));
        $this->assertSame(AreaState::LockedToConvert, $state(true, self::diff(), $missing));
        $this->assertSame(AreaState::Done, $state(true, self::diff(), $complete, true));
    }

    public function testCreateIsAllowedAndProposedOnlyInSomeModes(): void
    {
        $area = new PlanArea('accounts', 'Accounts', 'economy_accounting_accounts', 'chart', standard: 'accountChart');
        $derived = new PlanArea('fiscalYears', 'Fiscal years', 'economy_codebooks_fiscal_years', 'setup', decisions: PlanArea::DECISIONS_FIRST_YEAR);

        // [smí se schválit „založit“, navrhuje ho obnova map]
        $expected = [
            AreaMode::Source->value    => [true, true],
            AreaMode::Undecided->value => [true, true],
            AreaMode::Skip->value      => [true, true],
            // Vlastní záznam navíc k výchozím datům schválit jde, návrh se nedělá (D91).
            AreaMode::Standard->value  => [true, false],
            AreaMode::Manual->value    => [false, false],
        ];
        foreach (AreaMode::cases() as $mode) {
            $this->assertSame($expected[$mode->value], [$area->allowsCreate($mode), $area->proposesCreate($mode)], $mode->value);
            // O položkách oblasti s odvozenými rozhodnutími člověk nerozhoduje — pravidlo se jí netýká.
            $this->assertSame([true, true], [$derived->allowsCreate($mode), $derived->proposesCreate($mode)], $mode->value);
        }
    }

    public function testEntriesToDecideAreCountedFromTheSnapshotOnly(): void
    {
        $row = static fn (string $state, ?string $action, ?string $by, int $present, int $count): array
            => ['state' => $state, 'action' => $action, 'proposed_by' => $by, 'present' => $present, 'cnt' => $count];
        $counts = MapCounts::fromRows([
            $row('unmapped', null, null, 1, 2),
            $row('unmapped', null, null, 0, 8),
            $row('proposed', 'map', 'sameCode', 1, 3),
            $row('proposed', 'skip', 'unused', 0, 16),
            $row('approved', 'create', 'create', 1, 4),
            $row('approved', 'create', 'create', 0, 32),
            $row('approved', 'map', 'user', 1, 64),
            $row('approved', 'skip', 'user', 1, 128),
        ]);

        $this->assertSame([4, 2 + 3], [$counts->pendingCreate, $counts->pending]);
        // Schválené „založit“ čeká na rozhodnutí jen tam, kde se z mapy nezakládá (ručně).
        $this->assertSame(2 + 3 + 4, $counts->toDecide(false));
        $this->assertSame(2 + 3, $counts->toDecide(true));
        $this->assertSame([0, 0], [(new MapCounts())->toDecide(false), (new MapCounts())->toDecide(true)]);
    }

    /** Položky, na které převod nečeká (#225 D4): nepočítají se k rozhodnutí, jen zvlášť. */
    public function testEntriesTheConversionDoesNotWaitForAreCountedApart(): void
    {
        $row = static fn (string $state, ?string $action, ?string $by, int $need, int $count, int $present = 1): array
            => ['state' => $state, 'action' => $action, 'proposed_by' => $by, 'present' => $present, 'need' => $need, 'cnt' => $count];
        $counts = MapCounts::fromRows([
            $row('unmapped', null, null, 2, 1),
            $row('unmapped', null, null, 1, 2),
            $row('unmapped', null, null, 0, 4),
            $row('proposed', 'map', 'sameCode', 2, 8),
            $row('proposed', 'map', 'sameCode', 1, 16),
            $row('proposed', 'map', 'sameCode', 0, 32),
            $row('proposed', 'skip', 'unused', 0, 64),
            // Rozhodnutá položka se nepočítá nikam, ať ji převod potřebuje, nebo ne.
            $row('approved', 'map', 'user', 0, 128),
            $row('approved', 'create', 'create', 1, 256),
            // Mimo snímek se nepočítá nic.
            $row('proposed', 'map', 'sameCode', 1, 512, 0),
        ]);

        $this->assertSame([1 + 8, 1, ['sameCode' => 8]], [$counts->pending, $counts->pendingUnmapped, $counts->pendingProposed]);
        $this->assertSame([2 + 16, 4 + 32 + 64], [$counts->optional, $counts->unneeded]);
        // Hromadné schválení bere potřebné i nabízené, nepotřebné ne.
        $this->assertSame(['sameCode' => 8 + 16], $counts->offeredProposed);
        // Schválené „založit“, na které převod nečeká, nečeká ani v oblasti plněné ručně.
        $this->assertSame([0, 1 + 8], [$counts->pendingCreate, $counts->toDecide(false)]);
        // Řádek bez sloupce `need` (starší čtení) je potřebný.
        $this->assertSame(3, MapCounts::fromRows([['state' => 'unmapped', 'action' => null, 'proposed_by' => null, 'present' => 1, 'cnt' => 3]])->pending);
    }

    public function testPendingEntriesRuleAsAPredicateAndAsACondition(): void
    {
        $entry = static fn (int $present, string $state, ?string $action): array => ['present' => $present, 'state' => $state, 'action' => $action];
        // [řádek, čeká tam, kde se zakládá, čeká tam, kde se nezakládá]
        foreach ([
            [$entry(1, 'unmapped', null), true, true],
            [$entry(1, 'proposed', 'create'), true, true],
            [$entry(1, 'approved', 'create'), false, true],
            [$entry(1, 'approved', 'map'), false, false],
            [$entry(1, 'approved', 'skip'), false, false],
            [$entry(0, 'unmapped', null), false, false],
            [$entry(0, 'approved', 'create'), false, false],
            // Schválené „založit“ bez povinného vstupu čeká i tam, kde se zakládá (D127).
            [$entry(1, 'approved', 'create') + [PendingEntries::INPUT_MISSING => ['currency']], true, true],
            [$entry(1, 'approved', 'create') + [PendingEntries::INPUT_MISSING => []], false, true],
            [$entry(1, 'approved', 'map') + [PendingEntries::INPUT_MISSING => ['currency']], false, false],
            [$entry(0, 'approved', 'create') + [PendingEntries::INPUT_MISSING => ['currency']], false, false],
        ] as [$row, $allowed, $refused]) {
            $this->assertSame([$allowed, $refused], [PendingEntries::isPending($row, true), PendingEntries::isPending($row, false)], json_encode($row));
            // Potřebná položka (`need = 2`) se chová stejně; položka, na kterou
            // převod nečeká, nečeká nikdy — bez rozhodnutí je jen „otevřená“ (#225 D4).
            $needed = $row + ['need' => 2];
            $this->assertSame([$allowed, $refused], [PendingEntries::isPending($needed, true), PendingEntries::isPending($needed, false)], json_encode($needed));
            foreach ([0, 1] as $need) {
                $spare = $row + ['need' => $need];
                $this->assertSame([false, false], [PendingEntries::isPending($spare, true), PendingEntries::isPending($spare, false)], json_encode($spare));
                $this->assertSame([$allowed, $refused], [PendingEntries::isOpen($spare, true), PendingEntries::isOpen($spare, false)], json_encode($spare));
            }
        }

        [$sql, $params] = PendingEntries::condition('e', []);
        $this->assertSame(['(e.`present` = 1 AND e.`need` = 2 AND e.`state` <> %s)', ['approved']], [$sql, $params]);
        [$sql, $params] = PendingEntries::condition('e', [7, 9]);
        $this->assertSame(
            ['(e.`present` = 1 AND e.`need` = 2 AND (e.`state` <> %s OR (COALESCE(e.`action`, \'\') = %s AND e.`map` IN %in)))', ['approved', 'create', [7, 9]]],
            [$sql, $params],
        );

        // Povinné vstupy založení podle map (D127): chybí = ve sloupci není nebo je prázdný.
        $missing = static fn (): string => "COALESCE(JSON_VALUE(e.`create_inputs`, %s), '') = ''";
        [$sql, $params] = PendingEntries::condition('e', [], [4 => ['currency']]);
        $this->assertSame(
            [
                '(e.`present` = 1 AND e.`need` = 2 AND (e.`state` <> %s OR (COALESCE(e.`action`, \'\') = %s AND (e.`map` = %i AND (' . $missing() . ')))))',
                ['approved', 'create', 4, '$.currency'],
            ],
            [$sql, $params],
        );
        [$sql, $params] = PendingEntries::condition('e', [7], [4 => ['currency', 'kind'], 5 => [], 6 => ['unit']]);
        $this->assertSame(
            [
                '(e.`present` = 1 AND e.`need` = 2 AND (e.`state` <> %s OR (COALESCE(e.`action`, \'\') = %s AND (e.`map` IN %in'
                . ' OR (e.`map` = %i AND (' . $missing() . ' OR ' . $missing() . '))'
                . ' OR (e.`map` = %i AND (' . $missing() . '))))))',
                ['approved', 'create', [7], 4, '$.currency', '$.kind', 6, '$.unit'],
            ],
            [$sql, $params],
        );
    }

    public function testStandardPlanCountsEachMissingRowOnce(): void
    {
        $plan = new StandardPlan([
            'accountChart' => StandardMissing::ofKeys(['211000', '261000']),
            'systemAccounts' => StandardMissing::ofKeys(['261000', '799000']),
            // Řádky bez klíče (řádky existujících skupin saldokont) se jen počítají.
            'balances' => new StandardMissing(5, ['rcv', 'pay']),
        ]);

        $this->assertSame(['211000', '261000', '799000', 'rcv', 'pay'], $plan->missingKeys());
        $this->assertSame(8, $plan->missingRows());
        $this->assertSame(8, $plan->operations());
        $this->assertSame(0, $plan->findings());
        $this->assertSame([], $plan->blocked());

        $blocked = new StandardPlan(['accountChart' => StandardMissing::blocked(StandardMissing::BLOCKED_NO_SEED), 'systemAccounts' => StandardMissing::none()]);
        $this->assertSame(['accountChart' => StandardMissing::BLOCKED_NO_SEED], $blocked->blocked());
        $this->assertSame(0, $blocked->operations());
        $this->assertSame(1, $blocked->findings());
        $this->assertTrue((new StandardPlan())->isSettled());
    }

    public function testRecordsConvertedFromTheMapDoNotBelongToAnAreaFilledAnotherWay(): void
    {
        // #185 D89: oblast se ze zdroje neplní, ale drží řádky převedené z její mapy.
        foreach ([AreaMode::Skip, AreaMode::Manual, AreaMode::Standard] as $mode) {
            $this->assertTrue(AreaState::watchesLineage($mode));
            $this->assertSame(AreaState::Mismatch, AreaState::of($mode, false, true, false, null, lineageRows: 3), $mode->value);
            // Zamčená hotová není.
            $this->assertSame(AreaState::Mismatch, AreaState::of($mode, true, true, false, null, lineageRows: 1), $mode->value);
            $this->assertNotSame(AreaState::Mismatch, AreaState::of($mode, false, true, false, null), $mode->value);
        }
        // Má přednost před rozhodováním i doplněním výchozích dat.
        $missing = new StandardPlan(['accountChart' => new StandardMissing(2, ['501', '502'])]);
        $this->assertSame(AreaState::Mismatch, AreaState::of(AreaMode::Standard, false, true, false, null, $missing, 4, 1));

        // Ze zdroje jsou to její řádky; nerozhodnutá oblast nejdřív potřebuje způsob.
        $settled = self::diff(AreaDiffGroup::Unchanged);
        $this->assertFalse(AreaState::watchesLineage(AreaMode::Source));
        $this->assertFalse(AreaState::watchesLineage(AreaMode::Undecided));
        $this->assertSame(AreaState::Ready, AreaState::of(AreaMode::Source, false, true, false, $settled, lineageRows: 5));
        $this->assertSame(AreaState::Undecided, AreaState::of(AreaMode::Undecided, false, true, false, null, lineageRows: 5));

        // Krok s takovou oblastí hotový není.
        $this->assertSame(StepState::Mismatch, StepState::of(true, [AreaState::Done, AreaState::Mismatch, AreaState::ToDecide]));
    }

    public function testStateOfAStepIsTheWorstOfItsAreas(): void
    {
        // Pořadí „nejhoršího“ stavu.
        $order = [
            AreaState::Undecided, AreaState::Stale, AreaState::Mismatch, AreaState::ToDecide, AreaState::Conflict, AreaState::Findings,
            AreaState::ToConvert, AreaState::LockedToConvert, AreaState::Ready, AreaState::Done,
        ];
        $this->assertSame($order, AreaState::cases());
        foreach ($order as $index => $state) {
            $this->assertSame($index, $state->rank());
            $better = array_slice($order, $index);
            shuffle($better);
            $this->assertSame($state->value, StepState::of(true, $better)->value, $state->value);
        }

        $this->assertSame(StepState::Done, StepState::of(true, [AreaState::Done, AreaState::Done]));
        $this->assertSame(StepState::Ready, StepState::of(true, [AreaState::Done, AreaState::Ready]));
        // Zamčený krok s nepřevedenou oblastí hotový není — navazující kroky čekají.
        $this->assertSame(StepState::LockedToConvert, StepState::of(true, [AreaState::Done, AreaState::LockedToConvert]));
        $this->assertSame(StepState::LockedToConvert, StepState::of(true, [AreaState::Ready, AreaState::LockedToConvert]));
        $this->assertSame(StepState::ToConvert, StepState::of(true, [AreaState::ToConvert, AreaState::LockedToConvert]));
        // Úvodní nastavení bez zvoleného roku hotové není, ani když jsou oblasti zamčené.
        $this->assertSame(StepState::Undecided, StepState::of(true, [AreaState::Done], extraDone: false));
        $this->assertSame(StepState::Ready, StepState::of(true, [AreaState::Ready], extraDone: false));
    }

    public function testStepIsLockedUntilItsRequirementsAreDone(): void
    {
        foreach ([[AreaState::Done], [AreaState::Undecided], []] as $areas) {
            $this->assertSame(StepState::Locked, StepState::of(false, $areas));
        }
    }
}
