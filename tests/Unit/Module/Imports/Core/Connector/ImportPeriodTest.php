<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Imports\Core\Connector;

use PHPUnit\Framework\TestCase;
use Shipard\Module\Imports\Core\Connector\ImportPeriod;

/**
 * Převáděné období zdroje převodu (#185 D33, D73): skládá se z řádku zdroje
 * na jednom místě — mapy i návrhy parametrů ho mají stejné.
 */
class ImportPeriodTest extends TestCase
{
    public function testPeriodOfASourceStartsWithItsFirstConvertedYear(): void
    {
        $period = ImportPeriod::ofSource(['convert_from' => '2023-04-01'], '2026-11-30 08:15:00');
        $this->assertSame(['2023-04-01', '2026-11-30', false], [$period->from, $period->to, $period->isWholeHistory()]);

        // Databázová vrstva vrací datum i jako objekt.
        $period = ImportPeriod::ofSource(['convert_from' => new \DateTimeImmutable('2023-04-01')], '2026-11-30');
        $this->assertSame('2023-04-01', $period->from);
    }

    public function testSourceWithoutFirstYearCoversTheWholeHistory(): void
    {
        foreach ([[], ['convert_from' => null], ['convert_from' => '']] as $source) {
            $period = ImportPeriod::ofSource($source, '2026-11-30 08:15:00');
            $this->assertSame([null, '2026-11-30', true], [$period->from, $period->to, $period->isWholeHistory()]);
            $this->assertSame('0001-01-01', $period->fromOrMin());
        }
    }
}
