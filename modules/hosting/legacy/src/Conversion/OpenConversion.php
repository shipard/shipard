<?php

declare(strict_types=1);

namespace Shipard\Module\Hosting\Legacy\Conversion;

use Shipard\Core\Database\DataSourceConnection;

/**
 * Otevřený převod starého zdroje dat (#191 D38, docs/hosting.md §5.3d):
 * sloupec `conversion_ds` ukazuje na řádek zdrojů dat hostingu, který není
 * v koši. **Jediné místo, které to říká** — čte ho akce Zahájit převod
 * i viewer. Nový zdroj dat v koši převod neotevírá: akce je zase dostupná
 * a nový převod vazbu přepíše.
 */
final class OpenConversion
{
    /** Tabulka zdrojů dat hostingu — cíl vazby. */
    public const string TARGET_TABLE = 'hosting_core_data_sources';

    /** Viewer, ve kterém se nový zdroj dat otevírá. */
    public const string TARGET_VIEWER = 'hosting.core.dataSources';

    private const int TRASH = 90;

    private function __construct()
    {
    }

    /**
     * Nové zdroje dat otevřených převodů jedním dotazem: id řádku hostingu
     * → řádek (`id`, `ds_id`, `name`, `web_id`, `lifecycle`,
     * `provision_error`, `server`, `conversion`). Řádky v koši
     * a neexistující ve výsledku nejsou.
     *
     * @param iterable<mixed> $targetIds hodnoty sloupce `conversion_ds`
     * @return array<int, array<string, mixed>>
     */
    public static function targets(DataSourceConnection $db, iterable $targetIds): array
    {
        $ids = [];
        foreach ($targetIds as $id) {
            if ((int) $id > 0) {
                $ids[(int) $id] = true;
            }
        }
        if ($ids === []) {
            return [];
        }
        $rows = $db->fetchAll(
            'SELECT `id`, `ds_id`, `name`, `web_id`, `lifecycle`, `provision_error`, `server`, `conversion`'
            . ' FROM `' . self::TARGET_TABLE . '` WHERE `id` IN %in AND `docState` <> %i',
            array_keys($ids),
            self::TRASH,
        );
        $targets = [];
        foreach ($rows as $row) {
            $targets[(int) $row['id']] = (array) $row;
        }
        return $targets;
    }

    /**
     * Nový zdroj dat otevřeného převodu řádku; null = převod otevřený není.
     *
     * @param array<string, mixed> $legacyRow řádek se sloupcem `conversion_ds`
     * @return array<string, mixed>|null
     */
    public static function of(DataSourceConnection $db, array $legacyRow): ?array
    {
        $targetId = (int) ($legacyRow['conversion_ds'] ?? 0);
        return self::targets($db, [$targetId])[$targetId] ?? null;
    }
}
