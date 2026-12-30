<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Core\Page;

use Shipard\Tests\Unit\Core\Feed\TextsCatalogTestBase;

/**
 * Úplnost katalogů textů stránek modulů (#194 D5) — cfgItemy `*.pageTexts`;
 * jádro má hlášky izolace, moduly texty svých stránek. Pravidla
 * v {@see TextsCatalogTestBase}.
 */
final class PageTextsCatalogTest extends TextsCatalogTestBase
{
    protected static function suffix(): string
    {
        return '.pageTexts';
    }

    protected static function expected(): array
    {
        return ['core.system.pageTexts', 'imports.core.pageTexts'];
    }

    protected static function sources(): array
    {
        return [
            'core.system.pageTexts' => ['src/Core/Page/PageRunner.php'],
            'imports.core.pageTexts' => [
                'modules/imports/core/src/Ui/Preview/PreviewContext.php',
                'modules/imports/core/src/Ui/Preview/PreviewSentence.php',
                'modules/imports/core/src/Ui/Preview/TablePreview.php',
                'modules/imports/core/src/Ui/Preview/OwnPersonPreview.php',
                'modules/imports/core/src/Ui/Preview/PersonsPreview.php',
                'modules/imports/core/src/Ui/Preview/AccountsPreview.php',
                'modules/imports/core/src/Ui/Preview/ItemsPreview.php',
                'modules/imports/core/src/Ui/Preview/RecordsPreview.php',
                'modules/imports/core/src/Ui/ConversionPage.php',
                'modules/imports/core/src/Ui/Page/AreaChanges.php',
                'modules/imports/core/src/Ui/Page/AreaFindings.php',
                'modules/imports/core/src/Ui/Page/EntryNouns.php',
                'modules/imports/core/src/Ui/Page/ItemAccountsCard.php',
                'modules/imports/core/src/Ui/Page/NextStepNotice.php',
                'modules/imports/core/src/Ui/Page/PageActions.php',
                'modules/imports/core/src/Ui/Page/StepCards.php',
            ],
        ];
    }
}
