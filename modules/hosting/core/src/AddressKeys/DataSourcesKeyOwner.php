<?php

declare(strict_types=1);

namespace Shipard\Module\Hosting\Core\AddressKeys;

use Shipard\Core\Database\DataSourceConnection;

/**
 * Vlastník `dataSources` (#191 D29): tabulka `hosting_core_data_sources`
 * drží `ds_id` (`dsId`) a vyplněný `web_id` (`webId`) každého řádku mimo
 * koš. Zápis dělá {@see \Shipard\Module\Hosting\Core\HostingDataSourceDocument}.
 */
final class DataSourcesKeyOwner implements AddressKeyOwner
{
    public const string ID = 'dataSources';
    public const string TABLE = 'hosting_core_data_sources';

    public function id(): string
    {
        return self::ID;
    }

    public function expectedKeys(DataSourceConnection $db): iterable
    {
        $rows = $db->fetchAll(
            'SELECT `id`, `ds_id`, `web_id` FROM `' . self::TABLE . '` WHERE `docState` <> 90 ORDER BY `id`',
        );
        foreach ($rows as $row) {
            foreach (self::keysOf($row) as $item) {
                yield ['ownerId' => (int) $row['id']] + $item;
            }
        }
    }

    /**
     * Klíče jednoho řádku DS — sdílené s dokumentem.
     *
     * @param array<string, mixed> $row s `ds_id` a `web_id`
     * @return list<array{kind: string, key: string}>
     */
    public static function keysOf(array $row): array
    {
        $keys = [];
        $dsId = AddressKeyShape::normalize((string) ($row['ds_id'] ?? ''));
        if ($dsId !== '') {
            $keys[] = ['kind' => AddressKeyShape::KIND_DS_ID, 'key' => $dsId];
        }
        $webId = AddressKeyShape::normalize((string) ($row['web_id'] ?? ''));
        if ($webId !== '') {
            $keys[] = ['kind' => AddressKeyShape::KIND_WEB_ID, 'key' => $webId];
        }
        return $keys;
    }
}
