<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Economy\Items;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Document\ValidationResult;
use Shipard\Module\Economy\Items\VatGroupRowDocument;

/**
 * Řádek vlastní daňové skupiny (#223 D3, U1, U5): kód jen z nabídky země,
 * platnost bez překryvu v rámci skupiny a země, základní skupina bez řádků.
 */
class VatGroupRowDocumentTest extends TestCase
{
    use VatGroupsConfig;

    private const GROUPS = [
        1 => ['id' => 1, 'system_code' => 'standard'],
        5 => ['id' => 5, 'system_code' => null],
    ];

    /**
     * Dokument nad řádky v paměti.
     *
     * @param list<array<string, mixed>> $rows řádky `economy_items_vat_group_rows`
     */
    private function docWith(array $rows = []): VatGroupRowDocument
    {
        $doc = new class ($rows, self::GROUPS) extends VatGroupRowDocument {
            /**
             * @param list<array<string, mixed>> $rows
             * @param array<int, array<string, mixed>> $groups
             */
            public function __construct(private readonly array $rows, private readonly array $groups) {}

            protected function loadRow(int $id): ?array
            {
                foreach ($this->rows as $row) {
                    if ((int) $row['id'] === $id) {
                        return $row;
                    }
                }
                return null;
            }

            protected function loadGroup(int $groupId): ?array
            {
                return $this->groups[$groupId] ?? null;
            }

            protected function siblingRows(int $groupId, string $country, int $exceptId): array
            {
                return array_values(array_filter(
                    $this->rows,
                    static fn(array $row): bool => (int) $row['vat_group'] === $groupId
                        && $row['country'] === $country
                        && (int) $row['id'] !== $exceptId,
                ));
            }
        };
        $doc->setConfig($this->vatGroupsConfig());
        return $doc;
    }

    /** @param array<string, mixed> $overrides */
    private static function row(array $overrides = []): array
    {
        return $overrides + [
            'vat_group'  => 5,
            'country'    => 'cz',
            'vat_code'   => 'cz-121',
            'valid_from' => null,
            'valid_to'   => null,
        ];
    }

    /** @return list<string> kódy chyb sloupce */
    private static function errors(ValidationResult $result, string $column): array
    {
        return array_values(array_map(
            static fn(array $e): string => (string) $e['code'],
            array_filter($result->toArray(), static fn(array $e): bool => $e['column'] === $column),
        ));
    }

    public function testRowOfCustomGroupIsValid(): void
    {
        $data = self::row(['valid_from' => '2024-01-01']);
        $this->assertTrue($this->docWith()->validate($data)->isValid());
    }

    public function testRowOfBaseGroupIsRefused(): void
    {
        $data = self::row(['vat_group' => 1]);
        $this->assertSame(['system_group'], self::errors($this->docWith()->validate($data), '_form'));
    }

    public function testRowNeedsExistingGroupAndCannotMove(): void
    {
        $data = self::row(['vat_group' => 99]);
        $this->assertSame(['invalid'], self::errors($this->docWith()->validate($data), 'vat_group'));

        $data = self::row(['vat_group' => null]);
        $this->assertSame(['required'], self::errors($this->docWith()->validate($data), 'vat_group'));

        $doc = $this->docWith([self::row(['id' => 7, 'vat_group' => 5])]);
        $data = ['id' => 7, 'vat_group' => 6];
        $this->assertSame(['invalid'], self::errors($doc->validate($data), 'vat_group'));
    }

    public function testCodeOutsideTheOfferIsRefused(): void
    {
        foreach (['cz-220', 'cz-150', 'cz-999'] as $code) {
            $data = self::row(['vat_code' => $code]);
            $this->assertSame(['invalid_value'], self::errors($this->docWith()->validate($data), 'vat_code'), $code);
        }

        $data = self::row(['vat_code' => 'cz-000']);
        $this->assertTrue($this->docWith()->validate($data)->isValid(), 'Mimo DPH v nabídce je');

        $data = self::row(['vat_code' => '']);
        $this->assertSame(['required'], self::errors($this->docWith()->validate($data), 'vat_code'));
    }

    public function testCountryWithoutVatConfigurationIsRefused(): void
    {
        $data = self::row(['country' => 'sk']);
        $this->assertSame(['invalid_value'], self::errors($this->docWith()->validate($data), 'country'));
    }

    public function testNewRowWithoutCountryGetsTheCountryOfTheDataSource(): void
    {
        $dsConfig = $this->createMock(\Shipard\Core\Config\DataSourceConfig::class);
        $dsConfig->method('getCountry')->willReturn('cz');
        $doc = $this->docWith();
        $doc->setDsConfig($dsConfig);

        $data = ['vat_group' => 5, 'vat_code' => 'cz-120'];
        $this->assertTrue($doc->validate($data)->isValid());
        $this->assertSame('cz', $data['country']);

        $data = ['vat_group' => 5, 'vat_code' => 'cz-120'];
        $this->assertSame(['required'], self::errors($this->docWith()->validate($data), 'country'));
    }

    public function testValidFromMustNotFollowValidTo(): void
    {
        $data = self::row(['valid_from' => '2024-01-02', 'valid_to' => '2024-01-01']);
        $this->assertSame(['invalid_value'], self::errors($this->docWith()->validate($data), 'valid_to'));

        $data = self::row(['valid_from' => '2024-01-01', 'valid_to' => '2024-01-01']);
        $this->assertTrue($this->docWith()->validate($data)->isValid(), 'jednodenní platnost');
    }

    public function testOverlappingRowsOfTheSameGroupAndCountryAreRefused(): void
    {
        $doc = $this->docWith([
            self::row(['id' => 1, 'vat_code' => 'cz-311', 'valid_to' => '2023-12-31']),
            self::row(['id' => 2, 'vat_code' => 'cz-124', 'valid_from' => '2024-01-01', 'valid_to' => '2024-12-31']),
        ]);

        // Bez mezí = pořád; překrývá oba.
        $data = self::row();
        $this->assertSame(['overlap'], self::errors($doc->validate($data), 'valid_from'));

        // Zasahuje poslední den prvního řádku.
        $data = self::row(['valid_from' => '2023-12-31', 'valid_to' => '2023-12-31']);
        $this->assertSame(['overlap'], self::errors($doc->validate($data), 'valid_from'));

        // Otevřený konec proti řádku s koncem.
        $data = self::row(['valid_from' => '2024-06-01']);
        $this->assertSame(['overlap'], self::errors($doc->validate($data), 'valid_from'));

        // Otevřený začátek proti řádku bez začátku.
        $data = self::row(['valid_to' => '2010-01-01']);
        $this->assertSame(['overlap'], self::errors($doc->validate($data), 'valid_from'));
    }

    public function testAdjoiningIntervalsAndGapsPass(): void
    {
        $doc = $this->docWith([
            self::row(['id' => 1, 'vat_code' => 'cz-311', 'valid_to' => '2023-12-31']),
            self::row(['id' => 2, 'vat_code' => 'cz-124', 'valid_from' => '2025-01-01']),
        ]);

        $data = self::row(['valid_from' => '2024-01-01', 'valid_to' => '2024-12-31']);
        $this->assertTrue($doc->validate($data)->isValid(), 'navazující intervaly se nepřekrývají');

        $data = self::row(['valid_from' => '2024-03-01', 'valid_to' => '2024-03-31']);
        $this->assertTrue($doc->validate($data)->isValid(), 'mezera mezi řádky je dovolená');
    }

    public function testRowDoesNotOverlapItselfNorAnotherGroupOrCountry(): void
    {
        $doc = $this->docWith([
            self::row(['id' => 1]),
            self::row(['id' => 2, 'vat_group' => 6]),
            self::row(['id' => 3, 'country' => 'sk']),
        ]);

        $data = ['id' => 1, 'vat_code' => 'cz-120'];
        $this->assertTrue($doc->validate($data)->isValid(), 'úprava vlastního řádku');
    }

    public function testDatesAndCodeAreNormalizedOnSave(): void
    {
        $data = ['country' => ' CZ ', 'vat_code' => ' cz-121 ', 'valid_from' => '', 'valid_to' => '2024-12-31T00:00:00'];
        $this->docWith()->beforeSave($data);

        $this->assertSame(
            ['country' => 'cz', 'vat_code' => 'cz-121', 'valid_from' => null, 'valid_to' => '2024-12-31'],
            $data,
        );
    }
}
