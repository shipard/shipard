<?php

declare(strict_types=1);

namespace Shipard\Module\Hosting\Core\AddressKeys;

use Shipard\Core\Module\ModuleProvisionContext;
use Shipard\Core\Module\ModuleProvisioner;

/**
 * Naplnění registru adresních klíčů (#191 D29): rezervovaná jména
 * ({@see ReservedKeyOwner}) a klíče řádků tabulky DS mimo koš
 * ({@see DataSourcesKeyOwner}) — přes {@see AddressKeyRegistry::claim()},
 * idempotentně, nic nemaže. Deklarovaný v `provisioners` modulu, takže
 * `ds-upgrade` ho volá vždy; první běh po nasazení registru převezme
 * klíče existujících zdrojů dat.
 *
 * Rezervované jméno držené jiným vlastníkem (historický `web_id` `home`)
 * se nerezervuje a počítá se jako `existing`. Klíč zdroje dat držený
 * jiným řádkem je rozbitý registr — výjimka ukončí `ds-upgrade` chybou;
 * co se děje, ukáže `shpd-ds hosting-address-keys check`.
 */
final class AddressKeysProvisioner implements ModuleProvisioner
{
    public const string LABEL_RESERVED = 'reserved address keys';
    public const string LABEL_DATA_SOURCES = 'data source address keys';

    public function provision(ModuleProvisionContext $context): array
    {
        $registry = new AddressKeyRegistry($context->db);
        $result = [];

        // Klíče zdrojů dat dřív než rezervovaná jména: historický `web_id`
        // (`home` z doby před blocklistem) zůstane zdroji dat a rezervace
        // se počítá jako `existing`.
        $dataSources = ['created' => 0, 'existing' => 0];
        foreach ((new DataSourcesKeyOwner())->expectedKeys($context->db) as $item) {
            $outcome = $registry->claim(DataSourcesKeyOwner::ID, $item['ownerId'], $item['kind'], $item['key']);
            if ($outcome === AddressKeyRegistry::CLAIM_TAKEN) {
                $holder = $registry->collisions(DataSourcesKeyOwner::ID, $item['ownerId'], [$item['key']])[0] ?? null;
                throw new \RuntimeException(sprintf(
                    "address key '%s' of data source row %d is held by %s — run `shpd-ds hosting-address-keys check`",
                    $item['key'],
                    $item['ownerId'],
                    $holder === null ? 'another row' : "{$holder->owner} row {$holder->ownerId}",
                ));
            }
            $dataSources[$outcome === AddressKeyRegistry::CLAIM_CREATED ? 'created' : 'existing']++;
        }
        $result[self::LABEL_DATA_SOURCES] = $dataSources;

        $reserved = ['created' => 0, 'existing' => 0];
        foreach ((new ReservedKeyOwner())->expectedKeys($context->db) as $item) {
            $outcome = $registry->claim(ReservedNames::OWNER, $item['ownerId'], $item['kind'], $item['key']);
            $reserved[$outcome === AddressKeyRegistry::CLAIM_CREATED ? 'created' : 'existing']++;
        }
        $result[self::LABEL_RESERVED] = $reserved;

        return $result;
    }
}
