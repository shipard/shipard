<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Core\Time;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shipard\Core\Time\DataSourceTimeZone;
use Shipard\Core\Time\LocalDateTime;

/** Pole `date-time` výměnných formátů ↔ místní čas zdroje dat (#179 D6). */
class LocalDateTimeTest extends TestCase
{
    protected function setUp(): void
    {
        date_default_timezone_set('Europe/Prague');
    }

    protected function tearDown(): void
    {
        DataSourceTimeZone::server();
    }

    /** @return iterable<string, array{string, string}> */
    public static function inputs(): iterable
    {
        yield 'bez posunu je místní čas — zima' => ['2026-01-15T10:00:00', '2026-01-15 10:00:00'];
        yield 'bez posunu je místní čas — léto' => ['2026-07-01T10:00:00', '2026-07-01 10:00:00'];
        yield 'mezera místo T' => ['2026-07-01 10:00:00', '2026-07-01 10:00:00'];
        yield 'bez vteřin' => ['2026-07-01T10:00', '2026-07-01 10:00:00'];
        yield 'jen datum' => ['2026-07-01', '2026-07-01 00:00:00'];
        yield 'Z v zimě' => ['2026-01-15T10:00:00Z', '2026-01-15 11:00:00'];
        yield 'Z v létě' => ['2026-07-01T10:00:00Z', '2026-07-01 12:00:00'];
        yield 'posun shodný se zónou' => ['2026-07-01T10:00:00+02:00', '2026-07-01 10:00:00'];
        yield 'posun jiný než zóna' => ['2026-01-15T10:00:00+02:00', '2026-01-15 09:00:00'];
        yield 'posun bez dvojtečky' => ['2026-07-01T10:00:00-0500', '2026-07-01 17:00:00'];
        yield 'zlomky vteřin se zahodí' => ['2026-07-01T10:00:00.750Z', '2026-07-01 12:00:00'];
        yield 'převod přes půlnoc a rok' => ['2026-12-31T23:30:00Z', '2027-01-01 00:30:00'];
        yield 'okolní mezery' => [' 2026-07-01T10:00:00Z ', '2026-07-01 12:00:00'];
    }

    #[DataProvider('inputs')]
    public function testFromInput(string $input, string $expected): void
    {
        $this->assertSame($expected, LocalDateTime::fromInput($input));
    }

    /** @return iterable<string, array{string}> */
    public static function invalidInputs(): iterable
    {
        yield 'prázdné' => [''];
        yield 'slovo' => ['včera'];
        yield 'relativní výraz PHP' => ['tomorrow'];
        yield 'datum a slovo' => ['2026-07-01 tomorrow'];
        yield 'český zápis' => ['1. 7. 2026 10:00'];
        yield 'špatný měsíc' => ['2026-13-05 10:00:00'];
        yield 'neexistující den' => ['2026-02-30T10:00:00'];
        yield 'špatná hodina' => ['2026-07-01T25:00:00'];
        yield 'jméno zóny místo posunu' => ['2026-07-01T10:00:00 Europe/Prague'];
        yield 'zkratka zóny' => ['2026-07-01T10:00:00 CEST'];
        yield 'unixový čas' => ['@1782900000'];
    }

    #[DataProvider('invalidInputs')]
    public function testFromInputRejectsWhatIsNotIso8601(string $input): void
    {
        $this->expectException(\InvalidArgumentException::class);
        LocalDateTime::fromInput($input);
    }

    public function testToIsoCarriesTheOffsetOfThatMoment(): void
    {
        $this->assertSame('2026-01-15T10:00:00+01:00', LocalDateTime::toIso('2026-01-15 10:00:00'));
        $this->assertSame('2026-07-01T10:00:00+02:00', LocalDateTime::toIso('2026-07-01 10:00:00'));
        $this->assertSame('2026-07-01T00:00:00+02:00', LocalDateTime::toIso('2026-07-01'));
    }

    public function testToIsoTakesTheWallTimeOfADatabaseObject(): void
    {
        // Databázová vrstva vrací objekt; jeho zóna nerozhoduje, čas stěny ano.
        $fromDb = new \DateTimeImmutable('2026-07-01 10:00:00', new \DateTimeZone('UTC'));

        $this->assertSame('2026-07-01T10:00:00+02:00', LocalDateTime::toIso($fromDb));
    }

    public function testToIsoOfNothingIsNull(): void
    {
        $this->assertNull(LocalDateTime::toIso(null));
        $this->assertNull(LocalDateTime::toIso(''));
        $this->assertNull(LocalDateTime::toIso('0000-00-00 00:00:00'));
        $this->assertNull(LocalDateTime::toIso('nesmysl'));
    }

    public function testRoundTripKeepsTheStoredValue(): void
    {
        foreach (['2026-01-15 10:00:00', '2026-07-01 23:59:59', '2027-01-01 00:30:00'] as $stored) {
            $this->assertSame($stored, LocalDateTime::fromInput((string) LocalDateTime::toIso($stored)), $stored);
        }
    }

    public function testFollowsTheZoneOfTheProcess(): void
    {
        date_default_timezone_set('UTC');
        $this->assertSame('2026-07-01 10:00:00', LocalDateTime::fromInput('2026-07-01T12:00:00+02:00'));
        $this->assertSame('2026-07-01T10:00:00+00:00', LocalDateTime::toIso('2026-07-01 10:00:00'));

        date_default_timezone_set('America/New_York');
        $this->assertSame('2026-07-01 06:00:00', LocalDateTime::fromInput('2026-07-01T12:00:00+02:00'));
        $this->assertSame('2026-07-01T06:00:00-04:00', LocalDateTime::toIso('2026-07-01 06:00:00'));
    }

    /** Známá mez: dvojznačná hodina bez posunu = zimní čas, neexistující hodina o hodinu dál. */
    public function testDaylightSavingEdges(): void
    {
        $this->assertSame('2026-10-25T02:30:00+01:00', LocalDateTime::toIso('2026-10-25 02:30:00'));
        // S posunem je i dvojznačná hodina jednoznačná — obě se uloží stejně.
        $this->assertSame('2026-10-25 02:30:00', LocalDateTime::fromInput('2026-10-25T02:30:00+02:00'));
        $this->assertSame('2026-10-25 02:30:00', LocalDateTime::fromInput('2026-10-25T02:30:00+01:00'));

        $this->assertSame('2026-03-29T03:30:00+02:00', LocalDateTime::toIso('2026-03-29 02:30:00'));
    }

    /** Okamžik v jakékoli zóně → místní čas zdroje dat; tentýž okamžik. */
    public function testAtGivesTheMomentInTheZoneOfTheDataSource(): void
    {
        $instant = new \DateTimeImmutable('2026-12-31T23:30:00Z');

        $local = LocalDateTime::at($instant);
        $this->assertSame('2027-01-01 00:30:00', $local->format('Y-m-d H:i:s'));
        $this->assertSame('Europe/Prague', $local->getTimezone()->getName());
        $this->assertEquals($instant, $local);

        $this->assertSame('2026-07-02 00:15:00', LocalDateTime::at(new \DateTime('2026-07-01 18:15:00', new \DateTimeZone('America/New_York')))->format('Y-m-d H:i:s'));

        date_default_timezone_set('UTC');
        $this->assertSame('2026-12-31 23:30:00', LocalDateTime::at($instant)->format('Y-m-d H:i:s'));
    }

    public function testAtWithoutAMomentIsNow(): void
    {
        $before = time();
        $now = LocalDateTime::at();
        $this->assertGreaterThanOrEqual($before, $now->getTimestamp());
        $this->assertLessThanOrEqual(time(), $now->getTimestamp());
        $this->assertSame('Europe/Prague', $now->getTimezone()->getName());
    }

    public function testNowIsoHasTheOffsetOfTheZone(): void
    {
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\+0[12]:00$/', LocalDateTime::nowIso());

        date_default_timezone_set('UTC');
        $this->assertStringEndsWith('+00:00', LocalDateTime::nowIso());
    }
}
