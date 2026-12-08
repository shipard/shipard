<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Docs\Core;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Document\ValidationResult;
use Shipard\Module\Docs\Core\NumberSeriesDocument;

/**
 * Kolize čísel číselných řad (#197 U7): řada v živém stavu nesmí po dosazení
 * kódu za `%C` dávat stejný vzorec jako jiná živá řada téhož typu dokladu.
 */
class NumberSeriesDocumentCollisionTest extends TestCase
{
    /** Výchozí řada z provisioneru: `%C` ve vzorci, kód v čísle prázdný. */
    private const DEFAULT_SERIES = [
        'id' => 1, 'name' => 'Faktury vydané', 'doc_type' => 'invno',
        'doc_number_code' => '', 'doc_number_pattern' => '%D%y%C%4',
        'reset_scope' => 'fiscal_year', 'docState' => 40,
    ];

    /**
     * Dokument nad řadami v paměti — šev čtení uloženého řádku a ostatních
     * živých řad typu.
     *
     * @param list<array<string, mixed>> $series
     */
    private function docWith(array $series): NumberSeriesDocument
    {
        return new class ($series) extends NumberSeriesDocument {
            /** @param list<array<string, mixed>> $series */
            public function __construct(private readonly array $series)
            {
            }

            protected function loadCurrent(int $id): ?array
            {
                foreach ($this->series as $row) {
                    if ((int) $row['id'] === $id) {
                        return $row;
                    }
                }
                return null;
            }

            protected function loadLiveSeriesOfType(string $docType, int $exceptId): array
            {
                return array_values(array_filter(
                    $this->series,
                    static fn(array $row): bool => $row['doc_type'] === $docType
                        && (int) $row['id'] !== $exceptId
                        && in_array((int) $row['docState'], NumberSeriesDocument::LIVE_STATES, true),
                ));
            }
        };
    }

    /** @return array<string, mixed> */
    private static function newSeries(array $overrides = []): array
    {
        return $overrides + [
            'name' => 'Druhá řada', 'doc_type' => 'invno',
            'doc_number_code' => '', 'doc_number_pattern' => '%D%y%C%4',
            'reset_scope' => 'fiscal_year',
        ];
    }

    /** @return list<string> `sloupec:kód` */
    private static function codes(ValidationResult $result): array
    {
        return array_map(
            static fn(array $e): string => $e['column'] . ':' . $e['code'],
            $result->toArray(),
        );
    }

    public function testDefaultSeriesWithEmptyCodeSaves(): void
    {
        $doc = $this->docWith([self::DEFAULT_SERIES]);

        $full = self::DEFAULT_SERIES;
        $this->assertSame([], self::codes($doc->validate($full)));

        // Částečné uložení: jen název, jen druh, jen odesílatel.
        foreach ([['name' => 'FV'], ['doc_kind_mode' => 'none'], ['email_from_name' => 'Fakturace']] as $change) {
            $data = ['id' => 1] + $change;
            $this->assertSame([], self::codes($doc->validate($data)), json_encode($change));
        }
    }

    public function testSamePatternWithEmptyCodeCollides(): void
    {
        $data = self::newSeries();
        $result = $this->docWith([self::DEFAULT_SERIES])->validate($data);

        $this->assertSame(['doc_number_code:number_collision'], self::codes($result));
        $this->assertStringContainsString('„Faktury vydané“', $result->toArray()[0]['message']);
    }

    public function testSeriesWithCodePasses(): void
    {
        $data = self::newSeries(['doc_number_code' => 'A']);
        $this->assertSame([], self::codes($this->docWith([self::DEFAULT_SERIES])->validate($data)));
    }

    public function testPatternWithoutPlaceholderCollidesWithEmptyCode(): void
    {
        $data = self::newSeries(['doc_number_pattern' => '%D%y%4']);
        $this->assertSame(
            ['doc_number_code:number_collision'],
            self::codes($this->docWith([self::DEFAULT_SERIES])->validate($data)),
        );
    }

    public function testCodeWrittenIntoPatternCollidesWithSameCode(): void
    {
        $other = ['id' => 2, 'name' => 'Řada A', 'doc_number_code' => 'A'] + self::DEFAULT_SERIES;
        $data = self::newSeries(['doc_number_pattern' => '%D%yA%4']);

        $this->assertSame(
            ['doc_number_code:number_collision'],
            self::codes($this->docWith([$other])->validate($data)),
        );
    }

    public function testOtherDocTypeArchivedAndDeletedSeriesDoNotCollide(): void
    {
        $doc = $this->docWith([
            ['id' => 1, 'doc_type' => 'invni'] + self::DEFAULT_SERIES,
            ['id' => 2, 'docState' => 70] + self::DEFAULT_SERIES,
            ['id' => 3, 'docState' => 90] + self::DEFAULT_SERIES,
        ]);
        $data = self::newSeries();

        $this->assertSame([], self::codes($doc->validate($data)));
    }

    public function testDraftAndEditedSeriesCollide(): void
    {
        foreach ([10, 80] as $state) {
            $data = self::newSeries();
            $this->assertSame(
                ['doc_number_code:number_collision'],
                self::codes($this->docWith([['docState' => $state] + self::DEFAULT_SERIES])->validate($data)),
                "stav {$state}",
            );
        }
    }

    public function testSeriesSavedToArchiveOrTrashIsNotChecked(): void
    {
        $doc = $this->docWith([
            self::DEFAULT_SERIES,
            ['id' => 2, 'name' => 'Kolidující'] + self::DEFAULT_SERIES,
        ]);

        foreach ([70, 90] as $state) {
            $data = ['id' => 2, 'docState' => $state];
            $this->assertSame([], self::codes($doc->validate($data)), "stav {$state}");
        }
        // Zpět do živého stavu už kolizi hlásí.
        $data = ['id' => 2, 'docState' => 40];
        $this->assertSame(['doc_number_code:number_collision'], self::codes($doc->validate($data)));
    }

    public function testCashDeskSeriesWithDifferentCodesPass(): void
    {
        $first = [
            'id' => 1, 'name' => 'Pokladna 1', 'doc_type' => 'cash',
            'doc_number_code' => 'P1', 'doc_number_pattern' => '%D%C%y%5',
            'reset_scope' => 'fiscal_year', 'docState' => 40,
        ];
        $doc = $this->docWith([$first]);

        $second = ['name' => 'Pokladna 2', 'doc_number_code' => 'P2'] + $first;
        unset($second['id']);
        $this->assertSame([], self::codes($doc->validate($second)));

        $same = ['name' => 'Pokladna 1b'] + $first;
        unset($same['id']);
        $this->assertSame(['doc_number_code:number_collision'], self::codes($doc->validate($same)));
    }

    public function testInvalidPatternIsReportedWithoutCollision(): void
    {
        $data = self::newSeries(['doc_number_pattern' => '']);
        $this->assertSame(
            ['doc_number_pattern:required'],
            self::codes($this->docWith([self::DEFAULT_SERIES])->validate($data)),
        );
    }
}
