<?php

declare(strict_types=1);

namespace Shipard\Module\Hosting\Core\AddressKeys;

use Shipard\Core\Database\DataSourceConnection;

/**
 * Vlastník `reserved` (#191 D29): rezervovaná jména z {@see ReservedNames}
 * jako řádky `kind = reserved`, `owner_id` 0. Zakládá je
 * {@see AddressKeysProvisioner}; tabulku nemá.
 */
final class ReservedKeyOwner implements AddressKeyOwner
{
    public function id(): string
    {
        return ReservedNames::OWNER;
    }

    public function expectedKeys(DataSourceConnection $db): iterable
    {
        foreach (ReservedNames::WEB_IDS as $name) {
            yield ['ownerId' => 0, 'kind' => AddressKeyShape::KIND_RESERVED, 'key' => $name];
        }
    }
}
