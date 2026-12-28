<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas\Scope;

use Shipard\Core\Config\ConfigRuntime;
use Shipard\Module\Imports\Core\Texts;

/**
 * Věty o nastavení rozsahu převodu v jazyce uživatele (#225 D8) — jedno
 * místo pro akce aplikace. Konzole mluví anglicky zprávou výjimky.
 */
final class ScopeTexts
{
    /** Proč rozsah nastavit nejde. */
    public static function refused(?ConfigRuntime $config, ScopeRefused $refused): string
    {
        $params = $refused->params + ['year' => '', 'areas' => '', 'detail' => '', 'kind' => ''];
        return match ($refused->reason) {
            ScopeRefused::JOB_RUNNING => Texts::t($config, 'convert.jobRunning', 'A job of the import source is running — wait until it ends.'),
            ScopeRefused::NO_CONNECTOR => Texts::t($config, 'refresh.noConnector', 'The source kind {kind} has no connector in this data source.', $params),
            ScopeRefused::NO_SNAPSHOT => Texts::t($config, 'refresh.noSnapshot', 'The source has no active snapshot.'),
            ScopeRefused::DOCUMENTS_YEAR_MISSING => Texts::t($config, 'scope.refused.documentsYearMissing', 'Documents are in the scope — choose the first converted year.'),
            ScopeRefused::YEAR_UNKNOWN => Texts::t($config, 'scope.refused.yearUnknown', 'The source does not have the fiscal year {year}.', $params),
            ScopeRefused::USAGE_TOO_LATE => Texts::t(
                $config,
                'scope.refused.usageTooLate',
                'Persons and items cannot count as used from a later year than the documents start with — a person of a converted document would miss its proposal.',
            ),
            ScopeRefused::KEEPS_CONVERTED_DATA => Texts::t(
                $config,
                'scope.refused.keepsConvertedData',
                'The change would leave converted records in these areas: {areas}. They can be removed only by Rebuild from decisions, which works only in the conversion mode.',
                $params,
            ),
            default => Texts::t($config, 'scope.refused.invalidChoices', 'The scope cannot be set: {detail}', $params),
        };
    }
}
