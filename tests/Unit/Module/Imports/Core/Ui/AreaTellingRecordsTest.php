<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Imports\Core\Ui;

use PHPUnit\Framework\TestCase;
use Shipard\Module\Imports\Core\Areas\Records\RecordCounts;
use Shipard\Module\Imports\Core\Areas\Records\RecordsRead;
use Shipard\Module\Imports\Core\Areas\Records\RecordState;
use Shipard\Module\Imports\Core\Ui\AreaTelling;
use Shipard\Tests\Unit\Module\Imports\Core\Ui\Page\PageFixture;

/**
 * Skupiny záznamů oblasti (#185 D118, task import-records U9) — tabulka,
 * kterou sdílí náhled na stránce Převod dat a detail oblasti.
 */
class AreaTellingRecordsTest extends TestCase
{
    public function testGroupsAreCountedAndGroupsThatAreNotConvertedSayWhy(): void
    {
        $records = PageFixture::records([
            [RecordState::Converted, 'FV', 2, 1],
            [RecordState::Ready, 'FV', 1],
            [RecordState::Unresolved, 'FP', 2],
        ]);

        [$groups, $heading, $left] = PageFixture::telling()->recordsBlocks($records);

        $this->assertSame('table', $groups['type']);
        // Sloupec „Nepřevádí se“ je jen tam, kde takové záznamy jsou.
        $this->assertSame(['group', 'total', 'converted', 'findings'], array_column($groups['columns'], 'id'));
        $this->assertSame(['Group', 'In the period', 'Converted', 'Findings'], array_column($groups['columns'], 'label'));
        $this->assertSame([
            // Převedený doklad s nálezem účtování se počítá mezi nálezy.
            ['group' => 'Invoices issued', 'total' => '3', 'converted' => '1', 'findings' => '1'],
            ['group' => 'Invoices received', 'total' => '2', 'converted' => '0', 'findings' => '2'],
        ], $groups['rows']);

        $this->assertSame(['type' => 'heading', 'text' => 'Not converted'], $heading);
        $this->assertSame(['group', 'total', 'reason'], array_column($left['columns'], 'id'));
        $this->assertSame([['group' => 'Cash', 'total' => '4', 'reason' => 'Cash documents are not converted yet.']], $left['rows']);
    }

    public function testSkippedRecordsGetTheirColumnAndGroupsAreNamedInTheLanguage(): void
    {
        $records = PageFixture::records([[RecordState::Converted, 'FV', 2], [RecordState::Skipped, 'FV', 1]]);

        $groups = (new AreaTelling(null, 'cs'))->recordsBlocks($records)[0];

        $this->assertSame(['group', 'total', 'converted', 'skipped', 'findings'], array_column($groups['columns'], 'id'));
        $this->assertSame(
            ['group' => 'Faktury vydané', 'total' => '3', 'converted' => '2', 'skipped' => '1', 'findings' => '0'],
            $groups['rows'][0],
        );
    }

    public function testSourceWithoutRecordsSaysSo(): void
    {
        $blocks = PageFixture::telling()->recordsBlocks(new RecordsRead(groups: [], counts: new RecordCounts([])));

        $this->assertSame(
            [['type' => 'hint', 'text' => 'The source has no records of this area in the converted period.']],
            $blocks,
        );
    }
}
