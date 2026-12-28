<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Imports\Core\Connector;

use PHPUnit\Framework\TestCase;
use Shipard\Module\Imports\Core\Connector\ImportPeriod;

/**
 * Období zdroje převodu (#185 D33, D73, #225 D6): skládají se z řádku
 * zdroje na jednom místě — používané období pro statistiku a návrhy map,
 * období záznamů pro doklady a návrhy parametrů.
 */
class ImportPeriodTest extends TestCase
{
    private const SNAPSHOT = '2026-11-30 08:15:00';

    /** @return array{?string, ?string} začátek používaného období a období záznamů */
    private static function starts(array $source): array
    {
        return [ImportPeriod::ofUsage($source, self::SNAPSHOT)->from, ImportPeriod::ofRecords($source, self::SNAPSHOT)->from];
    }

    /** Zdroj, kterému rozsah nikdo nevybral, má obě období od prvního převáděného roku — jako dřív. */
    public function testSourceWithoutAScopeHasBothPeriodsFromItsFirstConvertedYear(): void
    {
        $period = ImportPeriod::ofUsage(['convert_from' => '2023-04-01'], self::SNAPSHOT);
        $this->assertSame(['2023-04-01', '2026-11-30', false], [$period->from, $period->to, $period->isWholeHistory()]);
        $this->assertEquals($period, ImportPeriod::ofRecords(['convert_from' => '2023-04-01'], self::SNAPSHOT));

        // Databázová vrstva vrací datum i jako objekt.
        $this->assertSame(['2023-04-01', '2023-04-01'], self::starts(['convert_from' => new \DateTimeImmutable('2023-04-01')]));
        // `usage_from` se bez vybraného rozsahu nečte.
        $this->assertSame(['2023-04-01', '2023-04-01'], self::starts(['convert_from' => '2023-04-01', 'usage_from' => '2020-01-01', 'scope' => null]));
    }

    public function testSourceWithoutFirstYearCoversTheWholeHistory(): void
    {
        foreach ([[], ['convert_from' => null], ['convert_from' => '']] as $source) {
            foreach ([ImportPeriod::ofUsage($source, self::SNAPSHOT), ImportPeriod::ofRecords($source, self::SNAPSHOT)] as $period) {
                $this->assertSame([null, '2026-11-30', true], [$period->from, $period->to, $period->isWholeHistory()]);
                $this->assertSame('0001-01-01', $period->fromOrMin());
            }
        }
    }

    /** S vybraným rozsahem jsou to dvě data: používané od `usage_from`, záznamy od prvního roku. */
    public function testSourceWithAScopeHasTwoPeriods(): void
    {
        $withDocuments = ['scope' => '["persons","documents"]', 'convert_from' => '2024-01-01', 'usage_from' => '2021-01-01'];
        $this->assertSame(['2021-01-01', '2024-01-01'], self::starts($withDocuments));
        // Používané za celou historii, doklady od prvního roku.
        $this->assertSame([null, '2024-01-01'], self::starts(['usage_from' => null] + $withDocuments));
        // Doklady v rozsahu, první rok ještě nezvolený — záznamy za celou historii.
        $this->assertSame(['2021-01-01', null], self::starts(['convert_from' => null] + $withDocuments));

        // Bez dokladů v rozsahu běží i období záznamů (návrhy parametrů) od používaného.
        $withoutDocuments = ['scope' => ['persons', 'items'], 'convert_from' => null, 'usage_from' => new \DateTimeImmutable('2022-01-01')];
        $this->assertSame(['2022-01-01', '2022-01-01'], self::starts($withoutDocuments));
        $this->assertSame([null, null], self::starts(['usage_from' => null] + $withoutDocuments));
        // První rok, který by na zdroji bez dokladů zůstal, se nečte.
        $this->assertSame(['2022-01-01', '2022-01-01'], self::starts(['convert_from' => '2019-01-01'] + $withoutDocuments));
        // Prázdný rozsah je vybraný rozsah — jen oblasti, které se převádějí vždy.
        $this->assertSame([null, null], self::starts(['scope' => '[]', 'convert_from' => '2024-01-01']));
    }
}
