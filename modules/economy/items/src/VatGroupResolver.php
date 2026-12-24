<?php

declare(strict_types=1);

namespace Shipard\Module\Economy\Items;

use Shipard\Core\Database\DataSourceConnection;
use Shipard\Module\World\Vat\VatRateResolver;

/**
 * Daňová skupina → kód DPH k zemi a datu (#223 D3, D11, D12) — **jediné
 * místo**, které skupinu na kód převádí; čte ho formulář položky, viewer
 * skupin a později doklady.
 *
 * Základní skupina (`system_code`) bere kód z konfigurace země
 * ({@see VatRateResolver::itemVatGroupCode()}), vlastní ze svých řádků
 * (meze platnosti včetně, prázdná = bez omezení). Skupina bez kódu k datu
 * dává důvod `noCode` — nic se nedosazuje. Stav skupiny nerozhoduje:
 * archivovaná skupina kód dává dál, položky ji drží.
 *
 * Skupinu a její řádky si instance pamatuje — opakovaný dotaz na tutéž
 * skupinu do databáze nesahá. Datum dává volající (#179 D4).
 */
class VatGroupResolver
{
    /** @var array<int, array{systemCode: ?string, rows: list<array{country: string, from: ?string, to: ?string, code: string}>}|null> */
    private array $groups = [];

    public function __construct(
        private readonly DataSourceConnection $db,
        private readonly VatRateResolver $rates,
    ) {}

    public function resolve(int $vatGroupId, string $country, string $date): VatGroupResolution
    {
        $this->preload([$vatGroupId]);
        $group = $this->groups[$vatGroupId] ?? null;
        if ($group === null) {
            return VatGroupResolution::none(VatGroupResolution::UNKNOWN_GROUP);
        }

        $country = strtolower($country);
        $date = substr($date, 0, 10);

        if ($group['systemCode'] !== null) {
            $code = $this->rates->itemVatGroupCode($country, $group['systemCode'], $date);
            return $code !== null ? VatGroupResolution::code($code) : VatGroupResolution::none(VatGroupResolution::NO_CODE);
        }

        foreach ($group['rows'] as $row) {
            if ($row['country'] !== $country) {
                continue;
            }
            if ($row['from'] !== null && $date < $row['from']) {
                continue;
            }
            if ($row['to'] !== null && $date > $row['to']) {
                continue;
            }
            return VatGroupResolution::code($row['code']);
        }
        return VatGroupResolution::none(VatGroupResolution::NO_CODE);
    }

    /**
     * Načte skupiny, které instance ještě nezná, dvěma dotazy — seznam
     * skupin tak nestojí dotaz na řádek.
     *
     * @param list<int> $vatGroupIds
     */
    public function preload(array $vatGroupIds): void
    {
        $missing = [];
        foreach ($vatGroupIds as $id) {
            $id = (int) $id;
            if ($id > 0 && !array_key_exists($id, $this->groups)) {
                $missing[$id] = true;
            }
        }
        if ($missing === []) {
            return;
        }
        $ids = array_keys($missing);
        foreach ($ids as $id) {
            $this->groups[$id] = null;
        }

        $custom = [];
        foreach ($this->db->fetchAll(
            'SELECT `id`, `system_code` FROM `' . VatGroupDocument::TABLE . '` WHERE `id` IN %in',
            $ids,
        ) as $row) {
            $systemCode = VatGroupCodeGenerator::systemCode($row);
            $this->groups[(int) $row['id']] = ['systemCode' => $systemCode, 'rows' => []];
            if ($systemCode === null) {
                $custom[] = (int) $row['id'];
            }
        }
        if ($custom === []) {
            return;
        }

        foreach ($this->db->fetchAll(
            'SELECT `vat_group`, `country`, `valid_from`, `valid_to`, `vat_code` FROM `' . VatGroupRowDocument::TABLE . '`'
            . ' WHERE `vat_group` IN %in ORDER BY `vat_group`, `country`, `valid_from`, `id`',
            $custom,
        ) as $row) {
            $this->groups[(int) $row['vat_group']]['rows'][] = [
                'country' => strtolower((string) $row['country']),
                'from'    => self::dateOrNull($row['valid_from'] ?? null),
                'to'      => self::dateOrNull($row['valid_to'] ?? null),
                'code'    => (string) $row['vat_code'],
            ];
        }
    }

    private static function dateOrNull(mixed $value): ?string
    {
        $text = trim((string) ($value ?? ''));
        return $text === '' ? null : substr($text, 0, 10);
    }
}
