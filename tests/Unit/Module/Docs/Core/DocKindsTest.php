<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Docs\Core;

use PHPUnit\Framework\TestCase;
use Shipard\Module\Docs\Core\DocKinds;

/** Čtení druhů dokladů (#197 D7, U1, U2, U4, U5): nabídka, režim řady, výchozí druh. */
class DocKindsTest extends TestCase
{
    use DocKindsDbTrait;

    public function testOptionsOfferLiveKindsOfTheType(): void
    {
        $options = DocKinds::options($this->kindsDb(), 'invno', null);

        $this->assertSame([14, 11], array_column($options, 'value'), 'živé druhy typu podle názvu');
    }

    /** U5: aktuální hodnota záznamu zůstává v nabídce, i když je archivovaná nebo jiného typu. */
    public function testOptionsKeepCurrentValueOutsideTheOffer(): void
    {
        $db = $this->kindsDb();

        $this->assertSame([14, 11, 12], array_column(DocKinds::options($db, 'invno', 12), 'value'));
        $this->assertSame([14, 11, 21], array_column(DocKinds::options($db, 'invno', 21), 'value'));
        $this->assertSame([14, 11], array_column(DocKinds::options($db, 'invno', 11), 'value'), 'živá hodnota jen jednou');
        $this->assertSame([14, 11], array_column(DocKinds::options($db, 'invno', 999), 'value'), 'neexistující druh');
    }

    public function testHasLive(): void
    {
        $db = $this->kindsDb();

        $this->assertTrue(DocKinds::hasLive($db, 'invno'));
        $this->assertFalse(DocKinds::hasLive($db, 'cash'));
        $this->assertFalse(DocKinds::hasLive($db, ''));
        $this->assertFalse(DocKinds::hasLive(null, 'invno'));
    }

    public function testModeFallsBackToChoose(): void
    {
        $this->assertSame('none', DocKinds::mode('none'));
        $this->assertSame('fixed', DocKinds::mode('fixed'));
        $this->assertSame('choose', DocKinds::mode(null));
        $this->assertSame('choose', DocKinds::mode(''));
        $this->assertSame('choose', DocKinds::mode('cokoli'));
    }

    public function testSeriesKindByMode(): void
    {
        $db = $this->kindsDb(series: [
            1 => ['doc_kind_mode' => 'fixed', 'doc_kind' => 11],
            2 => ['doc_kind_mode' => 'choose', 'doc_kind' => null],
            3 => ['doc_kind_mode' => 'none', 'doc_kind' => 11],
            4 => ['doc_kind_mode' => null, 'doc_kind' => 14],
        ]);

        $this->assertSame(['mode' => 'fixed', 'kind' => 11], DocKinds::ofSeries($db, 1));
        $this->assertSame(['mode' => 'choose', 'kind' => null], DocKinds::ofSeries($db, 2));
        $this->assertSame(['mode' => 'none', 'kind' => null], DocKinds::ofSeries($db, 3), 'bez druhu = žádný výchozí druh');
        $this->assertSame(['mode' => 'choose', 'kind' => 14], DocKinds::ofSeries($db, 4), 'řádek bez režimu');
        $this->assertNull(DocKinds::ofSeries($db, 99));
    }

    /** U4: druh původního dokladu má přednost před řadou. */
    public function testDefaultPrefersCorrectedDocumentOverSeries(): void
    {
        $db = $this->kindsDb(
            series: [1 => ['doc_kind_mode' => 'fixed', 'doc_kind' => 11]],
            heads: [50 => ['doc_kind' => 14], 51 => ['doc_kind' => null]],
        );

        $this->assertSame(11, DocKinds::defaultFor($db, ['number_series' => 1]));
        $this->assertSame(14, DocKinds::defaultFor($db, ['number_series' => 1, 'corrective' => 1, 'corrected_doc' => 50]));
        $this->assertSame(
            11,
            DocKinds::defaultFor($db, ['number_series' => 1, 'corrective' => 1, 'corrected_doc' => 51]),
            'původní doklad bez druhu → řada',
        );
        $this->assertSame(
            11,
            DocKinds::defaultFor($db, ['number_series' => 1, 'corrective' => 0, 'corrected_doc' => 50]),
            'bez příznaku opravného dokladu odkaz nerozhoduje',
        );
        $this->assertNull(DocKinds::defaultFor($db, []));
    }
}
