<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Maps;

use Shipard\Module\Imports\Core\Connector\SourceFiscalYear;

/**
 * Rozhodnutí položek oblasti s `decisions: "firstYear"` (#185 D67, etapa 3b,
 * task U5) — o převodu fiskálních roků nerozhoduje člověk po položkách, ale
 * **první převáděný rok** z Úvodního nastavení:
 *
 * - rok, který začíná prvním dnem převáděného období nebo později, se
 *   založí,
 * - dřívější rok a klíč, který konektor mezi roky nemá, se nepřevádí,
 * - bez zvoleného prvního roku položka rozhodnutí nemá.
 *
 * Čistá funkce; kdy se rozhodnutí zapisuje a kdy ne (zamčená oblast), říká
 * {@see MapRefresher}.
 */
final class FirstYearDecisions
{
    /**
     * @param string $key klíč položky mapy — klíč roku ve zdroji
     * @param iterable<SourceFiscalYear> $years roky konektoru
     * @param string|null $convertFrom první den převáděného období (`Y-m-d`)
     */
    public static function decide(string $key, iterable $years, ?string $convertFrom): Proposal
    {
        if ($convertFrom === null || $convertFrom === '') {
            return Proposal::unmapped();
        }
        foreach ($years as $year) {
            if ($year->key === $key) {
                return self::decision(substr($year->dateBegin, 0, 10) >= substr($convertFrom, 0, 10));
            }
        }
        return self::decision(false);
    }

    private static function decision(bool $convert): Proposal
    {
        return new Proposal(
            EntryState::Approved,
            $convert ? EntryAction::Create : EntryAction::Skip,
            null,
            EntryProposer::FirstYear,
        );
    }
}
