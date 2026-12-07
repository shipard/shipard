<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas;

/**
 * Kdy jde oblasti zvolit způsob (#185 D67, task U3) — čisté pravidlo:
 *
 * - způsob jde změnit jen u nezamčené oblasti,
 * - `skip` jen u volitelné oblasti,
 * - `source` jen když otevřený zdroj převodu má mapu oblasti — u oblasti
 *   `settings` (D73) když jeho konektor navrhuje parametry; nikdy u oblasti,
 *   kterou zdroj převodu neplní (`fromSource: false`, D85), ani u oblasti,
 *   které zdroj dodává jen hodnoty navíc k výchozím datům
 *   (`sourceMode: false`, D137),
 * - `standard` jen u oblasti s plničem výchozích dat (D84),
 * - `manual` vždy — kromě oblasti záznamů (D113): tu plní jen zdroj, takže
 *   má jen „ze zdroje“ (a nerozhodnuto). „Ze zdroje“ jí jde zvolit i bez
 *   konektoru, který záznamy dodává — že je převést nejde, řekne až Převést
 *   a stav oblasti.
 */
final class AreaModeRules
{
    /**
     * @param bool $locked oblast je zamčená (Hotovo)
     * @param bool $hasMap otevřený zdroj převodu má pro oblast mapu, u oblasti
     *        `settings` konektor s návrhy parametrů
     * @return string|null kód porušeného pravidla ({@see AreaRuleException}), `null` = jde
     */
    public static function violation(PlanArea $area, bool $locked, AreaMode $mode, bool $hasMap): ?string
    {
        if ($locked) {
            return AreaRuleException::LOCKED;
        }
        if ($area->isRecords()) {
            return match ($mode) {
                AreaMode::Source, AreaMode::Undecided => null,
                default => AreaRuleException::RECORDS_FROM_SOURCE_ONLY,
            };
        }
        return match ($mode) {
            AreaMode::Skip => $area->optional ? null : AreaRuleException::NOT_OPTIONAL,
            AreaMode::Source => match (true) {
                !$area->fromSource => AreaRuleException::NOT_FROM_SOURCE,
                !$area->sourceMode => AreaRuleException::NO_SOURCE_MODE,
                $hasMap => null,
                $area->isSettings() => AreaRuleException::NO_SETTINGS_SOURCE,
                default => AreaRuleException::NO_MAP,
            },
            AreaMode::Standard => $area->standard !== null ? null : AreaRuleException::NO_STANDARD,
            AreaMode::Manual, AreaMode::Undecided => null,
        };
    }

    /**
     * Způsoby, které jde oblasti právě zvolit — pro dialog akce Způsob.
     *
     * @return list<AreaMode>
     */
    public static function available(PlanArea $area, bool $locked, bool $hasMap): array
    {
        return array_values(array_filter(
            AreaMode::choices(),
            static fn (AreaMode $mode): bool => self::violation($area, $locked, $mode, $hasMap) === null,
        ));
    }
}
