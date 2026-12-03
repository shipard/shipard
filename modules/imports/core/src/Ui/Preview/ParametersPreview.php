<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Ui\Preview;

use Shipard\Module\Imports\Core\Areas\AreaRuleTexts;
use Shipard\Module\Imports\Core\Areas\AreaStatus;

/**
 * Náhled oblasti `settings` (#185 D99): tabulka parametrů jako v detailu
 * oblasti — parametr, návrh zdroje, hodnota ve zdroji dat a co Převést
 * udělá. Nejde-li plán parametrů spočítat, řekne proč.
 */
final class ParametersPreview implements AreaPreview
{
    public function read(PreviewContext $context, AreaStatus $status): PreviewResult
    {
        $settings = $status->settings;
        if ($settings?->diff !== null) {
            return new PreviewResult([$context->telling->settingsTable($settings->diff)]);
        }
        if ($settings?->problem === null) {
            return new PreviewResult();
        }
        return new PreviewResult(array_values(array_filter([
            ['type' => 'hint', 'text' => AreaRuleTexts::of($context->config, $settings->problem, $status->area->name)],
            $settings->detail !== null ? ['type' => 'hint', 'text' => $settings->detail] : null,
        ])));
    }
}
