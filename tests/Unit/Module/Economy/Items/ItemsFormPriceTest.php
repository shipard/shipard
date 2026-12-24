<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Economy\Items;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Form\FormDefinition;
use Shipard\Module\Economy\Items\ItemsForm;

/**
 * Sekce Cena formuláře položky (#223 D4, D6, D12, U6, U8, U13): daňová
 * skupina s dnešní sazbou, dopočtená druhá cena jen v nápovědě (data
 * formuláře se nemění), nesoulad obou cen jako upozornění a neplátce bez
 * nových polí.
 */
class ItemsFormPriceTest extends TestCase
{
    use VatGroupsConfig;

    private const GROUPS = [
        ['id' => 1, 'name' => 'Základní sazba', 'system_code' => 'standard', 'docState' => 40],
        ['id' => 2, 'name' => 'Snížená sazba', 'system_code' => 'reduced', 'docState' => 40],
        ['id' => 5, 'name' => 'Knihy', 'system_code' => null, 'docState' => 40],
        ['id' => 6, 'name' => 'Stará skupina', 'system_code' => null, 'docState' => 70],
    ];

    private const ROWS = [
        // Vlastní skupina s kódem bez konce platnosti, který dnes nemá sazbu (U13).
        ['vat_group' => 5, 'country' => 'cz', 'valid_from' => null, 'valid_to' => null, 'vat_code' => 'cz-311'],
        ['vat_group' => 6, 'country' => 'cz', 'valid_from' => null, 'valid_to' => null, 'vat_code' => 'cz-124'],
    ];

    /** @param bool|null $vatAgenda `false` = neplátce, `null` = nenastaveno */
    private function form(?bool $vatAgenda = true, string $today = '2026-12-24'): ItemsForm
    {
        $db = $this->createMock(DataSourceConnection::class);
        $db->method('fetchSingle')->willReturnCallback(
            static function (string $sql, mixed ...$params) use ($vatAgenda): mixed {
                if (str_contains($sql, 'core_system_settings') && ($params[0] ?? null) === 'economy.vatAgenda') {
                    return $vatAgenda !== null ? json_encode($vatAgenda) : null;
                }
                return null;
            },
        );
        $db->method('fetchAll')->willReturnCallback(
            static function (string $sql, mixed ...$params): array {
                if (str_contains($sql, 'economy_items_vat_group_rows')) {
                    $ids = array_map('intval', (array) $params[0]);
                    return array_values(array_filter(self::ROWS, static fn(array $r): bool => in_array($r['vat_group'], $ids, true)));
                }
                if (str_contains($sql, 'economy_items_vat_groups') && str_contains($sql, 'docState')) {
                    // Nabídka formuláře: živé skupiny a skupina, kterou položka nese.
                    $states = (array) $params[0];
                    $current = (int) $params[1];
                    return array_values(array_filter(
                        self::GROUPS,
                        static fn(array $g): bool => in_array($g['docState'], $states, true) || $g['id'] === $current,
                    ));
                }
                if (str_contains($sql, 'economy_items_vat_groups')) {
                    $ids = array_map('intval', (array) $params[0]);
                    return array_values(array_filter(self::GROUPS, static fn(array $g): bool => in_array($g['id'], $ids, true)));
                }
                return [];
            },
        );

        $form = new class ('economy_items') extends ItemsForm {
            public string $fixedToday = '';

            protected function today(): string
            {
                return $this->fixedToday;
            }
        };
        $form->fixedToday = $today;
        $form->setDb($db);
        $form->setConfig($this->vatGroupsConfig());
        return $form;
    }

    /**
     * Prvky sekce Cena podle sloupce (+ `_notices` = texty hlášek).
     *
     * @return array<string, mixed>
     */
    private static function priceSection(FormDefinition $definition): array
    {
        foreach ($definition->toArray()['tabs'][0]['sections'] as $section) {
            if (($section['title'] ?? null) !== 'Cena') {
                continue;
            }
            $found = ['_notices' => []];
            $walk = static function (array $node) use (&$walk, &$found): void {
                if (isset($node['column']) && is_string($node['column'])) {
                    $found[$node['column']] = $node;
                }
                if (($node['type'] ?? null) === 'notice' && isset($node['text'])) {
                    $found['_notices'][] = ['tone' => $node['tone'] ?? null, 'text' => $node['text']];
                }
                foreach ($node as $child) {
                    if (is_array($child)) {
                        $walk($child);
                    }
                }
            };
            $walk($section);
            return $found;
        }
        self::fail('Formulář nemá sekci Cena.');
    }

    /** @param array<string, mixed> $data */
    private function section(array $data, ?bool $vatAgenda = true, string $today = '2026-12-24'): array
    {
        return self::priceSection($this->form($vatAgenda, $today)->buildFormDefinition($data, false));
    }

    public function testPriceWithVatShowsComputedPriceWithoutVatInTheHint(): void
    {
        $section = $this->section(['id' => 3, 'vat_group' => 2, 'sales_price_with_vat' => '35.00']);

        $this->assertSame('Today: cz-121 — 12 %.', $section['vat_group']['hint']);
        $this->assertSame('Computed: 31,25 at 12 % — shown only, not saved.', $section['sales_price_no_vat']['hint']);
        $this->assertNull($section['sales_price_with_vat']['hint'] ?? null);
        $this->assertSame([], $section['_notices']);
        $this->assertSame('reload', $section['vat_group']['triggers']);
        $this->assertSame('reload', $section['sales_price_no_vat']['triggers']);
        $this->assertSame('reload', $section['sales_price_with_vat']['triggers']);
    }

    public function testPriceWithoutVatShowsComputedPriceWithVat(): void
    {
        $section = $this->section(['vat_group' => 1, 'sales_price_no_vat' => '28.9256']);

        $this->assertSame('Today: cz-120 — 21 %.', $section['vat_group']['hint']);
        $this->assertSame('Computed: 35,00 at 21 % — shown only, not saved.', $section['sales_price_with_vat']['hint']);
        $this->assertNull($section['sales_price_no_vat']['hint'] ?? null);
    }

    public function testComputedPriceNeverEntersTheFormData(): void
    {
        $data = ['id' => 3, 'name' => 'Kniha', 'vat_group' => 2, 'sales_price_no_vat' => null, 'sales_price_with_vat' => '35.00'];

        foreach (['vat_group', 'sales_price_with_vat', 'sales_price_no_vat'] as $changed) {
            $result = $this->form()->recalculate($changed, $data);
            $this->assertSame($data, $result->data, "přepočet po změně {$changed} data nemění");
            $this->assertSame(
                'Computed: 31,25 at 12 % — shown only, not saved.',
                self::priceSection($result->formDefinition)['sales_price_no_vat']['hint'],
            );
        }
    }

    public function testWithoutGroupTheStandardRateIsUsed(): void
    {
        $section = $this->section(['sales_price_with_vat' => '121']);

        $this->assertSame('Without a group the prices are converted at the standard rate (21 %).', $section['vat_group']['hint']);
        $this->assertSame('Computed: 100,00 at 21 % — shown only, not saved.', $section['sales_price_no_vat']['hint']);
        $this->assertFalse($section['vat_group']['required'] ?? false, 'skupina je nepovinná (D4)');
    }

    public function testGroupWithoutCodeTodayComputesNothingAndSaysWhy(): void
    {
        // Snížená sazba má v letech 2015–2023 mezeru (U3).
        $section = $this->section(['vat_group' => 2, 'sales_price_with_vat' => '35.00'], today: '2020-06-01');

        $this->assertSame('The group has no VAT code today — the prices are not converted.', $section['vat_group']['hint']);
        $this->assertNull($section['sales_price_no_vat']['hint'] ?? null);
        $this->assertNull($section['sales_price_with_vat']['hint'] ?? null);
    }

    public function testCodeWithoutRateTodayComputesNothingAndSaysWhy(): void
    {
        $section = $this->section(['vat_group' => 5, 'sales_price_no_vat' => '100']);

        $this->assertSame('VAT code cz-311 has no rate today — the prices are not converted.', $section['vat_group']['hint']);
        $this->assertNull($section['sales_price_with_vat']['hint'] ?? null);

        $before = $this->section(['vat_group' => 5, 'sales_price_no_vat' => '100'], today: '2023-12-31');
        $this->assertSame('Computed: 110,00 at 10 % — shown only, not saved.', $before['sales_price_with_vat']['hint']);
    }

    public function testBothPricesThatDisagreeGiveAWarningOnly(): void
    {
        $section = $this->section(['vat_group' => 1, 'sales_price_no_vat' => '100', 'sales_price_with_vat' => '120']);

        $this->assertSame([[
            'tone' => 'warning',
            'text' => 'The two prices do not match at 21 %: the price without VAT gives 121,00 with VAT. Both are saved as entered.',
        ]], $section['_notices']);
        $this->assertNull($section['sales_price_no_vat']['hint'] ?? null);
        $this->assertNull($section['sales_price_with_vat']['hint'] ?? null);

        foreach ([['100', '121'], ['28.93', '35'], ['28.9256', '35.00']] as [$noVat, $withVat]) {
            $ok = $this->section(['vat_group' => 1, 'sales_price_no_vat' => $noVat, 'sales_price_with_vat' => $withVat]);
            $this->assertSame([], $ok['_notices'], "{$noVat} a {$withVat} si odpovídají");
        }
    }

    public function testGroupOfferHoldsLiveGroupsAndTheArchivedOneTheItemCarries(): void
    {
        $labels = static fn(array $section): array => array_column($section['vat_group']['options'], 'label');

        $this->assertSame(['Základní sazba', 'Snížená sazba', 'Knihy'], $labels($this->section([])));
        $this->assertSame(
            ['Základní sazba', 'Snížená sazba', 'Knihy', 'Stará skupina'],
            $labels($this->section(['vat_group' => 6])),
        );
    }

    public function testNonPayerSeesNeitherTheGroupNorThePriceWithVat(): void
    {
        $section = $this->section(['sales_price_no_vat' => '100'], vatAgenda: false);

        $this->assertTrue($section['vat_group']['hidden']);
        $this->assertTrue($section['sales_price_with_vat']['hidden']);
        $this->assertFalse($section['sales_price_no_vat']['hidden'] ?? false);
        $this->assertNull($section['sales_price_no_vat']['hint'] ?? null);
        $this->assertNull($section['vat_group']['hint'] ?? null);
        $this->assertNull($section['sales_price_no_vat']['triggers'] ?? null, 'jediná cena nic nepřepočítává');
        $this->assertSame([], $section['_notices']);
    }

    public function testNonPayerSeesFieldsThatAlreadyHoldAValue(): void
    {
        $section = $this->section(['vat_group' => 2, 'sales_price_with_vat' => '35'], vatAgenda: false);
        $this->assertFalse($section['vat_group']['hidden'] ?? false);
        $this->assertFalse($section['sales_price_with_vat']['hidden'] ?? false);
        $this->assertSame('Computed: 31,25 at 12 % — shown only, not saved.', $section['sales_price_no_vat']['hint']);

        $onlyGroup = $this->section(['vat_group' => 2, 'sales_price_no_vat' => '100'], vatAgenda: false);
        $this->assertFalse($onlyGroup['vat_group']['hidden'] ?? false);
        $this->assertTrue($onlyGroup['sales_price_with_vat']['hidden']);
        $this->assertNull($onlyGroup['sales_price_with_vat']['hint'] ?? null, 'skrytému poli se nic nedopočítává');

        $onlyPrice = $this->section(['sales_price_with_vat' => '0'], vatAgenda: false);
        $this->assertTrue($onlyPrice['vat_group']['hidden']);
        $this->assertFalse($onlyPrice['sales_price_with_vat']['hidden'] ?? false, 'nula je hodnota');
    }

    public function testUnsetVatAgendaShowsTheFields(): void
    {
        $section = $this->section([], vatAgenda: null);

        $this->assertFalse($section['vat_group']['hidden'] ?? false);
        $this->assertFalse($section['sales_price_with_vat']['hidden'] ?? false);
    }
}
