<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Economy\Pos;

use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\I18n\ConfigLocalizer;
use Shipard\Core\Utils\JsoncParser;
use Shipard\Module\Economy\Items\ItemVatRate;
use Shipard\Module\Economy\Items\VatGroupResolver;
use Shipard\Module\Economy\Pos\ButtonAvailability;
use Shipard\Module\Economy\Pos\Sale\Payables;
use Shipard\Module\Economy\Pos\Texts;
use Shipard\Module\World\Vat\VatRateResolver;
use Shipard\Tests\Unit\Module\Economy\Items\VatGroupsConfig;

/**
 * Podpora testů kasy: konfigurace ze skutečných zdrojových JSONC doplňku
 * (česky, jak je dá kompilace) nad testovací konfigurací DPH položek,
 * a prodejnost tlačítek nad položkami a daňovými skupinami v paměti.
 */
trait PosTestSupport
{
    use VatGroupsConfig;

    protected const string TODAY = '2026-12-24';

    /** Daňové skupiny: 2 = základní snížená (12 %), 5 = vlastní bez kódu, 6 = vlastní s kódem bez sazby. */
    protected const array VAT_GROUPS = [
        ['id' => 1, 'system_code' => 'standard'],
        ['id' => 2, 'system_code' => 'reduced'],
        ['id' => 5, 'system_code' => null],
        ['id' => 6, 'system_code' => null],
    ];

    protected const array VAT_GROUP_ROWS = [
        // Skupina 5 má kód jen do konce roku 2025 — dnes žádný.
        ['vat_group' => 5, 'country' => 'cz', 'valid_from' => null, 'valid_to' => '2025-12-31', 'vat_code' => 'cz-120'],
        // Skupina 6 má kód, který od roku 2024 nemá sazbu.
        ['vat_group' => 6, 'country' => 'cz', 'valid_from' => null, 'valid_to' => null, 'vat_code' => 'cz-311'],
    ];

    protected static function posJsonc(string $repoPath, string $language = 'cs'): array
    {
        return ConfigLocalizer::localize(JsoncParser::parseFile(dirname(__DIR__, 5) . '/' . $repoPath), $language);
    }

    /** @param array<string, mixed> $override cfgItem id → hodnota */
    protected function posConfig(array $override = []): ConfigRuntime
    {
        $module = 'modules/economy/pos/config/';
        return $this->vatGroupsConfig($override + [
            'economy.pos.receiptPrintModes'  => self::posJsonc($module . 'receiptPrintModes.jsonc'),
            'economy.pos.receiptWidths'      => self::posJsonc($module . 'receiptWidths.jsonc'),
            'economy.pos.buttonColors'       => self::posJsonc($module . 'buttonColors.jsonc'),
            'economy.pos.buttonAsks'         => self::posJsonc($module . 'buttonAsks.jsonc'),
            'economy.pos.saleStates'         => self::posJsonc($module . 'saleStates.jsonc'),
            'economy.pos.quickCash'          => self::posJsonc($module . 'quickCash.jsonc'),
            'economy.pos.paymentMethods'     => self::posJsonc($module . 'paymentMethods.jsonc'),
            'economy.pos.viewerDetailLabels' => self::posJsonc($module . 'viewerDetailLabels.jsonc'),
            'economy.pos.formTexts'          => self::posJsonc($module . 'formTexts.jsonc'),
            'economy.pos.texts'              => self::posJsonc($module . 'texts.jsonc'),
            'core.system.viewerDetailLabels' => self::posJsonc('modules/core/system/config/viewerDetailLabels.jsonc'),
            'core.system.docStatesArchive'   => self::posJsonc('modules/core/system/config/docStatesArchive.jsonc'),
        ]);
    }

    /**
     * Prodejnost nad položkami v paměti.
     *
     * @param array<int, array<string, mixed>> $items id → řádek položky (bez `id`)
     */
    protected function availability(array $items, bool $vatPayer = true, string $today = self::TODAY): FakeButtonAvailability
    {
        $db = $this->createMock(DataSourceConnection::class);
        $db->method('fetchAll')->willReturnCallback(
            static function (string $sql, mixed ...$params): array {
                $ids = array_map('intval', (array) $params[0]);
                $rows = str_contains($sql, 'vat_group_rows');
                return array_values(array_filter(
                    $rows ? self::VAT_GROUP_ROWS : self::VAT_GROUPS,
                    static fn(array $row): bool => in_array((int) $row[$rows ? 'vat_group' : 'id'], $ids, true),
                ));
            },
        );
        $rates = new VatRateResolver($this->posConfig());
        $groups = new VatGroupResolver($db, $rates);
        $availability = new FakeButtonAvailability(null, $groups, new ItemVatRate($groups, $rates), $vatPayer, 'cz', $today);
        $availability->stored = $items;
        return $availability;
    }

    /**
     * Částky k úhradě nad pravidly zaokrouhlení ze skutečné konfigurace
     * (způsoby úhrady dokladů, hotovost podle měny a země).
     *
     * @param array{id?: int, partner?: ?int}|null $terminal výchozí terminál pokladny, null = žádný
     */
    protected function payables(
        ?array $terminal = ['id' => 3, 'partner' => 8],
        string $currency = 'CZK',
        ?string $country = 'cz',
        bool $rounding = true,
    ): Payables {
        $config = $this->posConfig($rounding ? [
            'docs.core.paymentMethods' => self::posJsonc('modules/docs/core/config/paymentMethods.jsonc'),
            'world.base.cashRounding'  => self::posJsonc('modules/world/base/config/cashRounding.jsonc'),
        ] : []);

        return new Payables($config, $currency, $country, Texts::of($config), static fn (int $cashDesk): ?array => $terminal);
    }

    /**
     * Položka pro testy: živá, se základní skupinou a cenou s DPH.
     *
     * @param array<string, mixed> $override
     * @return array<string, mixed>
     */
    protected static function item(array $override = []): array
    {
        return $override + [
            'code' => 'KAVA', 'name' => 'Káva', 'vat_group' => 1,
            'sales_price_no_vat' => null, 'sales_price_with_vat' => '45.0000',
            'valid_from' => null, 'valid_to' => null, 'docState' => 40, 'unit_shortcut' => 'ks',
        ];
    }
}

/** Prodejnost s položkami v paměti; počítá dotazy na položky. */
final class FakeButtonAvailability extends ButtonAvailability
{
    /** @var array<int, array<string, mixed>> */
    public array $stored = [];
    /** @var list<list<int>> */
    public array $queries = [];

    protected function loadItems(array $ids): array
    {
        $this->queries[] = $ids;
        $out = [];
        foreach ($ids as $id) {
            if (isset($this->stored[$id])) {
                $out[] = ['id' => $id] + $this->stored[$id];
            }
        }
        return $out;
    }
}
