<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas;

use Shipard\Core\Config\ConfigRuntime;
use Shipard\Module\Imports\Core\Texts;

/**
 * Pravidla oblastí převodu slovy (#185 D67, D72) — jedna věta na kód
 * pravidla {@see AreaRuleException}, pro akce záznamu i příkazy. Texty jsou
 * v katalogu `imports.core.texts`.
 */
final class AreaRuleTexts
{
    /** Pravidlo z výjimky — oblast a parametry nese ona. */
    public static function ofException(?ConfigRuntime $config, AreaRuleException $e, ?string $area = null): string
    {
        $params = $e->params;
        $name = (string) ($area ?? $params['area'] ?? '');
        unset($params['area']);
        return self::of($config, $e->rule, $name, $params);
    }

    /**
     * @param string $area název oblasti (nebo její id, když v plánu není)
     * @param array<string, scalar> $params další parametry pravidla (`areas` u {@see AreaRuleException::DEPENDENT_LOCKED} a {@see AreaRuleException::NEEDED_BY})
     */
    public static function of(?ConfigRuntime $config, string $rule, string $area, array $params = []): string
    {
        $params = ['area' => $area] + $params + ['areas' => ''];
        return match ($rule) {
            AreaRuleException::NOT_READY => Texts::t($config, 'area.rule.notReady', 'The area {area} is not ready yet — choose its mode, decide its entries and convert it first.', $params),
            AreaRuleException::NOT_LOCKED => Texts::t($config, 'area.rule.notLocked', 'The area {area} is not marked as done.', $params),
            AreaRuleException::DEPENDENT_LOCKED => Texts::t($config, 'area.rule.dependentLocked', 'The area {area} cannot be unlocked while the areas of the following steps are done — unlock them first: {areas}.', $params),
            AreaRuleException::LOCKED => Texts::t($config, 'area.rule.locked', 'The area {area} is marked as done — unlock it first.', $params),
            AreaRuleException::NOT_SOURCE => Texts::t($config, 'area.rule.notSource', 'The area {area} is filled neither from the source nor from the Shipard defaults.', $params),
            AreaRuleException::STEP_LOCKED => Texts::t($config, 'area.rule.stepLocked', 'The step of the area {area} waits for the previous steps.', $params),
            AreaRuleException::STALE => Texts::t($config, 'area.rule.stale', 'The map of the area {area} is not up to date — refresh the maps first.', $params),
            AreaRuleException::NOT_OPTIONAL => Texts::t($config, 'area.rule.notOptional', 'The area {area} cannot be left out of the conversion.', $params),
            AreaRuleException::NEEDED_BY => Texts::t($config, 'area.rule.neededBy', 'The area {area} cannot be left out of the conversion — these converted areas need it: {areas}.', $params),
            AreaRuleException::FIRST_YEAR_LOCKED => Texts::t($config, 'area.rule.firstYearLocked', 'The first converted year cannot be changed while the area {area} is marked as done — the year decides about its entries. Unlock the area first.', $params),
            AreaRuleException::NO_SETTINGS_SOURCE => Texts::t($config, 'area.rule.noSettingsSource', 'The import source does not propose the parameters of the area {area} — fill them manually in Settings.', $params),
            AreaRuleException::SETTINGS_UNAVAILABLE => Texts::t($config, 'area.rule.settingsUnavailable', 'The parameters of the area {area} cannot be read from the import source — load a new snapshot first.', $params),
            AreaRuleException::NOT_FROM_SOURCE => Texts::t($config, 'area.rule.notFromSource', 'The area {area} cannot be filled from the import source.', $params),
            AreaRuleException::NO_SOURCE_MODE => Texts::t($config, 'area.rule.noSourceMode', 'The area {area} cannot be converted from the source — the source only delivers values on top of the default data.', $params),
            AreaRuleException::RECORDS_FROM_SOURCE_ONLY => Texts::t($config, 'area.rule.recordsFromSourceOnly', 'The area {area} is filled only from the import source.', $params),
            AreaRuleException::RECORDS_NOT_SUPPORTED => Texts::t($config, 'area.rule.recordsNotSupported', 'The import source does not deliver the records of the area {area}.', $params),
            AreaRuleException::RECORDS_UNAVAILABLE => Texts::t($config, 'area.rule.recordsUnavailable', 'The records of the area {area} cannot be read from the import source — load a new snapshot first.', $params),
            AreaRuleException::RECORDS_BY_JOB => Texts::t($config, 'area.rule.recordsByJob', 'The area {area} is converted by a job of its own, not together with the other areas.', $params),
            AreaRuleException::NO_STANDARD => Texts::t($config, 'area.rule.noStandard', 'The area {area} has no Shipard defaults.', $params),
            AreaRuleException::MISMATCH => Texts::t($config, 'area.rule.mismatch', 'The area {area} holds records converted from the source, but it is filled another way now. The change of the mode reaches the data only with Rebuild from decisions.', $params),
            AreaRuleException::NO_MAP => Texts::t($config, 'area.rule.noMap', 'The area {area} has no map of the import source.', $params),
            default => Texts::t($config, 'area.rule.unknownArea', 'The conversion plan has no area {area}.', $params),
        };
    }
}
