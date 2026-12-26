<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Docs\Core;

use Dibi\Connection;
use Dibi\Row;
use PHPUnit\Framework\TestCase;
use Shipard\Core\Document\ValidationResult;
use Shipard\Core\Utils\JsoncParser;
use Shipard\Tests\Fixtures\Core\Config\ConfigRuntimeFactory;
use Shipard\Tests\Fixtures\Module\Docs\Core\TestableDocsHeadsDocument;

/**
 * Varování `vat_code_group_changed` v `DocDocument::validate()` (#223
 * U37–U42, tasks/items-vat-groups-date-change.md): řádek prodeje v tuzemsku
 * nese kód DPH, který daňová skupina jeho položky dávala k jinému datu
 * sazby. Pravidlo samo testuje `DocRowDefaultsTest`; tady jde o zapojení do
 * dokladu — kontext z ukládaných dat, řádky z databáze, text zprávy, importní
 * mód a počet dotazů.
 *
 * Číselník je skutečný `vat-cz.jsonc`. Vlastní skupina 3 „Nápoje“ dává do
 * 31. 12. 2026 sníženou sazbu (`cz-121`) a od 1. 1. 2027 základní (`cz-120`)
 * — zboží přeřazené k Novému roku; skupina 4 má v roce 2026 mezeru.
 */
class DocDocumentVatGroupCodeTest extends TestCase
{
    private const CODE = 'vat_code_group_changed';

    private const ITEMS = [
        11 => ['name' => 'Kniha', 'vat_group' => 2],
        13 => ['name' => 'Káva', 'vat_group' => 3],
        14 => ['name' => 'Sezónní', 'vat_group' => 4],
        15 => ['name' => 'Bez skupiny', 'vat_group' => null],
    ];

    private const VAT_GROUPS = [
        2 => ['name' => 'Snížená sazba', 'system_code' => 'reduced'],
        3 => ['name' => 'Nápoje', 'system_code' => null],
        4 => ['name' => 'Sezónní zboží', 'system_code' => null],
    ];

    private const VAT_GROUP_ROWS = [
        ['vat_group' => 3, 'country' => 'cz', 'valid_from' => null, 'valid_to' => '2026-12-31', 'vat_code' => 'cz-121'],
        ['vat_group' => 3, 'country' => 'cz', 'valid_from' => '2027-01-01', 'valid_to' => null, 'vat_code' => 'cz-120'],
        ['vat_group' => 4, 'country' => 'cz', 'valid_from' => null, 'valid_to' => '2025-12-31', 'vat_code' => 'cz-121'],
        ['vat_group' => 4, 'country' => 'cz', 'valid_from' => '2027-01-01', 'valid_to' => null, 'vat_code' => 'cz-120'],
    ];

    /** @var list<array<string, mixed>> řádky dokladu v databázi */
    private array $dbRows = [];

    /** @var array<string, mixed>|null uložené DUZP a DPPD hlavičky */
    private ?array $storedDates = null;

    /** @var list<string> všechny dotazy, které validace položila */
    private array $queries = [];

    private function doc(): TestableDocsHeadsDocument
    {
        $this->queries = [];
        $db = $this->createMock(Connection::class);
        $db->method('fetch')->willReturnCallback(
            function (string $sql): ?Row {
                $this->queries[] = $sql;
                return match (true) {
                    str_contains($sql, 'docs_core_number_series') => null,
                    str_contains($sql, 'vat_registrations')       => new Row(['country' => 'cz']),
                    str_contains($sql, 'docs_core_heads')         => $this->storedDates !== null ? new Row($this->storedDates) : null,
                    default                                       => new Row(['id' => 1]),
                };
            },
        );
        $db->method('fetchAll')->willReturnCallback(
            function (string $sql, mixed ...$params): array {
                $this->queries[] = $sql;
                $ids = array_map('intval', (array) ($params[0] ?? []));
                $rows = match (true) {
                    str_contains($sql, 'docs_core_rows')      => $this->dbRows,
                    str_contains($sql, '`economy_items`')     => array_map(
                        static fn (int $id): array => ['id' => $id] + self::ITEMS[$id],
                        array_values(array_filter($ids, static fn (int $id): bool => isset(self::ITEMS[$id]))),
                    ),
                    str_contains($sql, 'vat_group_rows')      => array_values(array_filter(
                        self::VAT_GROUP_ROWS,
                        static fn (array $row): bool => in_array($row['vat_group'], $ids, true),
                    )),
                    str_contains($sql, 'economy_items_vat_groups') => array_map(
                        static fn (int $id): array => ['id' => $id] + self::VAT_GROUPS[$id],
                        array_values(array_filter($ids, static fn (int $id): bool => isset(self::VAT_GROUPS[$id]))),
                    ),
                    default => [],
                };
                return array_map(static fn (array $row): Row => new Row($row), $rows);
            },
        );

        $doc = new TestableDocsHeadsDocument();
        $doc->setDb($db);
        $doc->setConfig(ConfigRuntimeFactory::fromItems([
            'world.vat.cz'       => JsoncParser::parseFile(dirname(__DIR__, 5) . '/modules/world/vat/config/vat-cz.jsonc'),
            'docs.core.docTypes' => ['invno' => ['trade_dir' => 1], 'invni' => ['trade_dir' => 2]],
        ]));
        return $doc;
    }

    /** Faktura vydaná v Konceptu s DUZP `$date`. @param array<string, mixed> $extra */
    private function head(string $date, array $extra = []): array
    {
        return $extra + [
            'docState'         => 10,
            'doc_type'         => 'invno',
            'number_series'    => 1,
            'issue_date'       => '2027-01-05',
            'accounting_date'  => '2027-01-05',
            'vat_duzp'         => $date,
            'vat_dppd'         => $date,
            'vat_place'        => 0,
            'partner'          => 50,
            'vat_registration' => 1,
            'vat_mode'         => 1,
            'doc_currency'     => 'czk',
            'home_currency'    => 'czk',
        ];
    }

    /** @param array<string, mixed> $extra */
    private static function row(int $item, ?string $code, string $description, array $extra = []): array
    {
        return $extra + [
            'row_kind'        => 1,
            'item'            => $item,
            'description'     => $description,
            'quantity'        => 1,
            'unit_price'      => 100,
            'price_calc_mode' => 0,
            'total_price'     => 100,
            'vat_code'        => $code,
            'vat_pct'         => 21,
        ];
    }

    /** @return list<array{column: string, message: string, code: string}> */
    private static function warnings(ValidationResult $result, ?string $code = self::CODE): array
    {
        $warnings = array_map(static fn ($w): array => $w->toArray(), $result->getWarnings());
        return array_values(array_filter(
            $warnings,
            static fn (array $w): bool => $code === null || $w['code'] === $code,
        ));
    }

    /** @return list<string> kódy všech varování a chyb */
    private static function codes(ValidationResult $result): array
    {
        return array_column(
            array_map(static fn ($e): array => $e->toArray(), [...$result->getErrors(), ...$result->getWarnings()]),
            'code',
        );
    }

    /**
     * Hlavní případ: faktura vystavená v lednu, uživatel na hlavičce vrátí
     * DUZP do prosince. Řádky v payloadu nejsou (spravuje je sub-formulář)
     * a DPPD v payloadu je ještě staré — kontext se bere z ukládaných dat,
     * ve kterých DPPD už následuje DUZP.
     */
    public function testChangingTaxPointOnTheHeadWarnsAboutRowsFromTheDatabase(): void
    {
        $this->storedDates = ['vat_duzp' => '2027-01-05', 'vat_dppd' => '2027-01-05'];
        $this->dbRows = [
            ['row_kind' => 0, 'description' => 'Dodáváme vám'],
            self::row(13, 'cz-120', 'Káva'),
            self::row(15, 'cz-120', 'Doprava'),
        ];
        $data = $this->head('2026-12-20', ['id' => 42, 'vat_dppd' => '2027-01-05']);

        $result = $this->doc()->validate($data);

        $this->assertTrue($result->isValid());
        $this->assertSame([[
            'column'  => 'rows.1.vat_code',
            'message' => 'Řádek 2 (Káva): daňová skupina Nápoje dává k 20.12.2026 kód Tuzemsko/Výstup/Snížená,'
                . ' řádek má Tuzemsko/Výstup/Základní. Zkontroluj ho.',
            'code'    => self::CODE,
        ]], self::warnings($result));
        $this->assertSame('2026-12-20', $data['vat_dppd'], 'DPPD následuje DUZP už ve validaci');
    }

    /** Směr zpět: prosincový řádek s lednovým DUZP. Řádky z payloadu mají index payloadu. */
    public function testRowsFromThePayloadAreCheckedInBothDirections(): void
    {
        $data = $this->head('2027-01-05', ['rows' => [
            self::row(13, 'cz-121', 'Káva'),
            self::row(13, 'cz-120', 'Čaj'),
            self::row(13, 'cz-121', str_repeat('Dlouhý název zboží ', 4)),
        ]]);

        $warnings = self::warnings($this->doc()->validate($data));

        $this->assertSame(['rows.0.vat_code', 'rows.2.vat_code'], array_column($warnings, 'column'));
        $this->assertSame(
            'Řádek 1 (Káva): daňová skupina Nápoje dává k 05.01.2027 kód Tuzemsko/Výstup/Základní,'
            . ' řádek má Tuzemsko/Výstup/Snížená. Zkontroluj ho.',
            $warnings[0]['message'],
        );
        $this->assertStringStartsWith('Řádek 3 (Dlouhý název zboží Dlouhý název zboží D…): ', $warnings[1]['message']);
    }

    /** Skupina k datu kód nemá a řádek nese kód některého jejího období. */
    public function testGapInValiditySaysTheGroupHasNoCode(): void
    {
        $data = $this->head('2026-06-10', ['rows' => [self::row(14, 'cz-121', '')]]);

        $this->assertSame(
            ['Řádek 1: daňová skupina Sezónní zboží nemá k 10.06.2026 kód DPH, řádek má Tuzemsko/Výstup/Snížená. Zkontroluj ho.'],
            array_column(self::warnings($this->doc()->validate($data)), 'message'),
        );
    }

    /** U39: i při potvrzení jen varování — starý kód může být záměr a doklad jde potvrdit. */
    public function testConfirmationPassesWithTheWarning(): void
    {
        $data = $this->head('2026-12-20', ['docState' => 40, 'rows' => [self::row(13, 'cz-120', 'Káva')]]);

        $result = $this->doc()->validate($data);

        $this->assertSame([], array_map(static fn ($e): array => $e->toArray(), $result->getErrors()));
        $this->assertTrue($result->isValid());
        $this->assertCount(1, self::warnings($result));
    }

    /** U39: převzatý doklad je fakt — importní mód nález nehlásí. */
    public function testImportModeIsSilent(): void
    {
        $data = $this->head('2026-12-20', [
            'rows'          => [self::row(13, 'cz-120', 'Káva')],
            '_importNumber' => ['doc_number' => 'FV-1', 'sequence_number' => 1],
        ]);

        $this->assertNotContains(self::CODE, self::codes($this->doc()->validate($data)));
    }

    public function testFixedCodeAndManuallyChosenCodeHaveNoWarning(): void
    {
        $rows = [
            self::row(13, 'cz-121', 'Káva — opravený kód'),
            self::row(13, 'cz-124', 'Káva — kód, který skupina nedává'),
            self::row(15, 'cz-121', 'Položka bez skupiny'),
            ['row_kind' => 1, 'description' => 'Řádek bez položky', 'vat_code' => 'cz-120', 'total_price' => 100],
            ['row_kind' => 0, 'item' => 13, 'vat_code' => 'cz-120', 'description' => 'Textový řádek'],
            self::row(13, 'cz-120', 'Řádek kontace', ['acc_side' => 1]),
        ];
        $data = $this->head('2026-12-20', ['rows' => $rows]);

        $this->assertSame([], self::warnings($this->doc()->validate($data)));
    }

    /** U38: řádek bez kódu hlásí jen `vat_code_missing`, kód bez sazby k datu jen `vat_rate_missing`. */
    public function testMissingCodeAndCodeWithoutRateAreNotReportedTwice(): void
    {
        $noCode = $this->head('2026-06-10', ['rows' => [self::row(14, null, 'Sezónní')]]);
        $this->assertSame(['vat_code_missing'], self::codes($this->doc()->validate($noCode)));

        // Snížená sazba v roce 2020: základní skupina kód nemá, `cz-121` nemá sazbu.
        $noRate = $this->head('2020-05-05', ['issue_date' => '2020-05-05', 'rows' => [self::row(11, 'cz-121', 'Kniha')]]);
        $this->assertSame(['vat_rate_missing'], self::codes($this->doc()->validate($noRate)));
    }

    public function testDocumentsOutsideDomesticSaleAreNotChecked(): void
    {
        $rows = [self::row(13, 'cz-120', 'Káva')];
        $cases = [
            'přijatý doklad' => ['doc_type' => 'invni'],
            'plnění do EU'   => ['vat_place' => 1],
            'doklad Bez DPH' => ['vat_mode' => 0],
        ];
        foreach ($cases as $label => $extra) {
            $data = $this->head('2026-12-20', $extra + ['rows' => $rows]);
            $this->assertNotContains(self::CODE, self::codes($this->doc()->validate($data)), $label);
            $this->assertSame(
                [],
                array_values(array_filter($this->queries, static fn (string $sql): bool => str_contains($sql, 'economy_items'))),
                $label . ': položky ani skupiny se nenačítají',
            );
        }
    }

    public function testDocumentWithoutItemRowsLoadsNoItems(): void
    {
        $data = $this->head('2026-12-20', ['rows' => [
            ['row_kind' => 1, 'description' => 'Služba', 'vat_code' => 'cz-120', 'total_price' => 100],
            ['row_kind' => 0, 'description' => 'Text'],
        ]]);

        $this->assertSame([], self::warnings($this->doc()->validate($data)));
        $this->assertSame(
            [],
            array_values(array_filter($this->queries, static fn (string $sql): bool => str_contains($sql, 'economy_items'))),
        );
    }

    /** Položky a skupiny se načítají hromadně — počet dotazů na počtu řádků nezávisí. */
    public function testNumberOfQueriesDoesNotDependOnTheNumberOfRows(): void
    {
        $this->storedDates = ['vat_duzp' => '2027-01-05', 'vat_dppd' => '2027-01-05'];
        $counts = [];
        foreach ([1, 20] as $count) {
            $this->dbRows = [];
            for ($i = 0; $i < $count; $i++) {
                $this->dbRows[] = self::row([13, 14, 11, 15][$i % 4], 'cz-120', 'Řádek ' . ($i + 1));
            }
            $data = $this->head('2026-12-20', ['id' => 42]);

            $result = $this->doc()->validate($data);

            $this->assertNotSame([], self::warnings($result), "{$count} řádků");
            $counts[$count] = count($this->queries);
            $onItems = array_values(array_filter(
                $this->queries,
                static fn (string $sql): bool => str_contains($sql, 'economy_items'),
            ));
            $this->assertCount(3, $onItems, 'položky, skupiny a řádky vlastních skupin');
        }

        $this->assertSame($counts[1], $counts[20]);
        $data = $this->head('2026-12-20', ['id' => 42]);
        $this->assertCount(10, self::warnings($this->doc()->validate($data)), 'řádky skupin 3 a 4');
    }
}
