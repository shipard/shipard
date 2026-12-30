<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Imports\Core\Ui\Page;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shipard\Module\Imports\Core\Areas\AreaDiff;
use Shipard\Module\Imports\Core\Areas\AreaDiffItem;
use Shipard\Module\Imports\Core\Areas\AreaMode;
use Shipard\Module\Imports\Core\Areas\AreaState;
use Shipard\Module\Imports\Core\Areas\AreaStatus;
use Shipard\Module\Imports\Core\Areas\Standard\StandardMissing;
use Shipard\Module\Imports\Core\Areas\Standard\StandardPlan;
use Shipard\Module\Imports\Core\Overview\AreaAdvice;
use Shipard\Module\Imports\Core\Ui\Page\PageActions;

/**
 * **Odemčená nehotová oblast má vždy hlavní tlačítko** (#225 D19) — tabulka
 * způsob × nálezy × zápisy. Stav se počítá ({@see AreaState::of()}), rada
 * z něj ({@see AreaAdvice::ofArea()}) a tlačítko z rady
 * ({@see PageActions::forAdvice()}) — celý řetěz, jak ho skládá stránka
 * Převod dat. Akce záznamu jsou dostupné jako ve skutečnosti: **Převést
 * jen když má co zapsat**, Hotovo jen u připravené oblasti.
 *
 * Průchod převodem našel oblast „K převedení“ s nulou zápisů — rada
 * Převést, akce nedostupná, řádek bez tlačítka.
 */
class AreaButtonInvariantTest extends TestCase
{
    private const string UNLOCK = AreaAdvice::ACTION_UNLOCK;

    /** Nálezy plánu převodu: skupina → důvod (`null` = výchozí důvod továrny). */
    private const array FINDINGS = [
        'žádný'              => [],
        'konflikt kódu'      => ['conflict' => null],
        'blokováno'          => ['blocked' => null],
        'nevyřešený odkaz'   => ['unresolved' => null],
        'závislý odkaz'      => ['childUnresolved' => null],
        'zmizelý závislý'    => ['childGone' => null],
        'klíč se změnil'     => ['conflict' => AreaDiffItem::REASON_KEY_CHANGED],
        'bez hodnot'         => ['conflict' => AreaDiffItem::REASON_NO_VALUES],
        'konflikt a blokace' => ['conflict' => null, 'blocked' => null],
        'konflikt a odkaz'   => ['conflict' => null, 'unresolved' => null],
        'blokace a odkaz'    => ['blocked' => null, 'unresolved' => null],
    ];

    /** @return iterable<string, array{AreaMode, array<string, ?string>, int, bool, string}> */
    public static function cases(): iterable
    {
        $modes = [
            'ze zdroje'               => [AreaMode::Source, 'none'],
            'výchozí Shipardu'        => [AreaMode::Standard, 'complete'],
            'výchozí, chybí řádky'    => [AreaMode::Standard, 'missing'],
            'výchozí, nejde doplnit'  => [AreaMode::Standard, 'blocked'],
            'ze zdroje, nejde doplnit' => [AreaMode::Source, 'blocked'],
        ];
        foreach ($modes as $modeName => [$mode, $standard]) {
            foreach (self::FINDINGS as $findingName => $findings) {
                foreach ([0, 2] as $writes) {
                    foreach ([false, true] as $locked) {
                        $name = "{$modeName} · {$findingName} · zápisů {$writes}" . ($locked ? ' · hotovo' : '');
                        yield $name => [$mode, $findings, $writes, $locked, $standard];
                    }
                }
            }
        }
    }

    private static function standard(string $kind): ?StandardPlan
    {
        return match ($kind) {
            'complete' => new StandardPlan(['accountChart' => StandardMissing::none()]),
            'missing'  => new StandardPlan(['accountChart' => StandardMissing::ofKeys(['211000'])]),
            'blocked'  => new StandardPlan(['accountChart' => StandardMissing::blocked(StandardMissing::BLOCKED_NO_CHART_KIND)]),
            default    => null,
        };
    }

    /** @param array<string, ?string> $findings */
    private static function area(AreaMode $mode, array $findings, int $writes, bool $locked, string $standardKind): AreaStatus
    {
        $groups = array_fill_keys(array_keys($findings), 1) + ($writes > 0 ? ['create' => $writes] : []) + ['unchanged' => 3];
        $reasons = array_filter($findings, static fn (?string $reason): bool => $reason !== null);
        $standard = self::standard($standardKind);
        // Stav z plánu převodu, ne z tabulky testu.
        $plan = PageFixture::area('centers', AreaState::Ready, $mode, $groups, reasons: $reasons)->diff;
        self::assertInstanceOf(AreaDiff::class, $plan);
        $state = AreaState::of($mode, $locked, true, false, $plan, $standard);

        return PageFixture::area('centers', $state, $mode, $groups, ['id' => 7, 'locked' => $locked ? 1 : 0], reasons: $reasons, standard: $standard);
    }

    /**
     * Akce záznamu oblasti, jak je uživateli s právy dá kontext stránky.
     *
     * @return list<array<string, mixed>>
     */
    private static function available(AreaStatus $area): array
    {
        return array_values(array_filter([
            $area->locked ? null : PageFixture::recordAction(AreaAdvice::ACTION_MODE, 'Mode'),
            // {@see \Shipard\Module\Imports\Core\Actions\ConvertAreaAction::available()}
            $area->operations() > 0 ? PageFixture::recordAction(AreaAdvice::ACTION_CONVERT, 'Convert') : null,
            $area->state === AreaState::Ready ? PageFixture::recordAction(AreaAdvice::ACTION_LOCK, 'Done') : null,
            $area->locked ? PageFixture::recordAction(self::UNLOCK, 'Unlock') : null,
        ]));
    }

    /** @param array<string, ?string> $findings */
    #[DataProvider('cases')]
    public function testOpenAreaAlwaysHasItsMainButton(AreaMode $mode, array $findings, int $writes, bool $locked, string $standard): void
    {
        $area = self::area($mode, $findings, $writes, $locked, $standard);
        $actions = new PageActions([], PageFixture::telling(), PageFixture::texts());
        $available = self::available($area);

        $advice = AreaAdvice::ofArea($area);
        $main = $actions->forAdvice($advice, $area, $available);

        if ($area->state === AreaState::Done) {
            $this->assertNull($advice);
            return;
        }
        $this->assertNotNull($main, "oblast ve stavu {$area->state->value} s radou " . ($advice?->value ?? '—') . ' nemá tlačítko');
        $this->assertSame('primary', $main['variant']);

        // Invariant stavu: „k převedení“ jen když má Převést co zapsat.
        $this->assertSame(
            $area->operations() > 0,
            in_array($area->state, [AreaState::ToConvert], true) || ($area->state === AreaState::LockedToConvert && $main['id'] === AreaAdvice::ACTION_CONVERT),
            $area->state->value,
        );

        $conflicts = $area->conflicts();
        $stuck = $area->stuckFindings();
        $expected = match (true) {
            $area->operations() > 0 => AreaAdvice::ACTION_CONVERT,
            $locked => self::UNLOCK,
            // Výchozí data, která doplnit nejdou, drží oblast dřív než konflikt jejích vlastních záznamů.
            $conflicts > 0 && $area->state === AreaState::Conflict => PageActions::CONFLICT_ENTRIES,
            $stuck > 0 => 'showFindings',
            default => AreaAdvice::ACTION_LOCK,
        };
        $this->assertSame($expected, $main['id'], $area->state->value);

        // Vedlejší tlačítko: konflikt vedle Převést, ostatní nálezy vedle Vyřešit konflikt.
        $besides = $actions->besides($advice, $area, $available);
        $expectedBesides = match (true) {
            $locked => null,
            $main['id'] === AreaAdvice::ACTION_CONVERT && $conflicts > 0 => PageActions::CONFLICT_ENTRIES,
            $main['id'] === PageActions::CONFLICT_ENTRIES && $stuck > 0 => 'showFindings',
            $main['id'] === 'showFindings' && $conflicts > 0 => PageActions::CONFLICT_ENTRIES,
            default => null,
        };
        $this->assertSame($expectedBesides, $besides['id'] ?? null);
        if ($besides !== null) {
            $this->assertSame('secondary', $besides['variant']);
        }

        // Štítek „Konflikt (N)“ a „Nejde převést (N)“ jen u oblasti, které zbývají jen nálezy.
        if ($area->state === AreaState::Conflict) {
            $this->assertSame($conflicts, $area->conflictsToResolve());
            $this->assertGreaterThan(0, $conflicts);
        }
        if ($area->state === AreaState::Findings) {
            $this->assertGreaterThan(0, $area->findingsToShow());
        }
        // Žádný konflikt ani nález nezůstane bez tlačítka.
        $buttons = [$main['id'], $besides['id'] ?? null];
        if (!$locked && $conflicts > 0) {
            $this->assertContains(PageActions::CONFLICT_ENTRIES, $buttons);
        }
    }
}
