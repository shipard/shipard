<?php

declare(strict_types=1);

namespace Shipard\Module\Hosting\Legacy;

use Shipard\Core\Database\DataSourceConnection;
use Shipard\Module\Hosting\Core\AddressKeys\AddressKeyOwner;

/**
 * Vlastník `legacyDataSources` registru adresních klíčů (#191 D29): řádky
 * `hosting_legacy_data_sources` mimo koš drží `source_id`, `web_id`
 * a aliasy. Zápis dělá {@see LegacyDataSourceDocument}.
 */
final class LegacyKeyOwner implements AddressKeyOwner
{
    public function id(): string
    {
        return LegacyKeys::OWNER;
    }

    public function expectedKeys(DataSourceConnection $db): iterable
    {
        $rows = $db->fetchAll(
            'SELECT `id`, `source_id`, `web_id`, `aliases` FROM `' . LegacyKeys::TABLE . '` WHERE `docState` <> 90 ORDER BY `id`',
        );
        foreach ($rows as $row) {
            foreach (LegacyKeys::keysOf((array) $row) as $item) {
                yield ['ownerId' => (int) $row['id']] + $item;
            }
        }
    }
}
