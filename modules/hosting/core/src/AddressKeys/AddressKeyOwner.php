<?php

declare(strict_types=1);

namespace Shipard\Module\Hosting\Core\AddressKeys;

use Shipard\Core\Database\DataSourceConnection;

/**
 * Vlastník adresních klíčů (#191 D29) — evidence, jejíž řádky drží klíče
 * v registru `hosting_core_address_keys`. Deklaruje se polem
 * `hostingAddressKeyOwners` v `module.jsonc` (`{id, class}` → cfgItem
 * `hosting.core.addressKeyOwners`); třída bez argumentů konstruktoru.
 *
 * Vlastník jen říká, které klíče **mají** být obsazené — pro kontrolu
 * a obnovu (`shpd-ds hosting-address-keys check | rebuild`). Zápis do
 * registru dělá dokument vlastníka přes {@see AddressKeyRegistry}.
 */
interface AddressKeyOwner
{
    /** Id vlastníka = hodnota sloupce `owner` registru; shodné s deklarací. */
    public function id(): string;

    /**
     * Klíče, které mají být obsazené — řádky mimo koš.
     *
     * @return iterable<array{ownerId: int, kind: string, key: string}>
     */
    public function expectedKeys(DataSourceConnection $db): iterable;
}
