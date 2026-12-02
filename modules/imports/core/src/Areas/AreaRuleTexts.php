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
    /** @param string $area název oblasti (nebo její id, když v plánu není) */
    public static function of(?ConfigRuntime $config, string $rule, string $area): string
    {
        $params = ['area' => $area];
        return match ($rule) {
            AreaRuleException::LOCKED => Texts::t($config, 'area.rule.locked', 'The area {area} is marked as done — unlock it first.', $params),
            AreaRuleException::NOT_SOURCE => Texts::t($config, 'area.rule.notSource', 'The area {area} is not filled from the source.', $params),
            AreaRuleException::STEP_LOCKED => Texts::t($config, 'area.rule.stepLocked', 'The step of the area {area} waits for the previous steps.', $params),
            AreaRuleException::STALE => Texts::t($config, 'area.rule.stale', 'The map of the area {area} is not up to date — refresh the maps first.', $params),
            AreaRuleException::NOT_OPTIONAL => Texts::t($config, 'area.rule.notOptional', 'The area {area} cannot be left out of the conversion.', $params),
            AreaRuleException::NO_MAP => Texts::t($config, 'area.rule.noMap', 'The area {area} has no map of the import source.', $params),
            default => Texts::t($config, 'area.rule.unknownArea', 'The conversion plan has no area {area}.', $params),
        };
    }
}
