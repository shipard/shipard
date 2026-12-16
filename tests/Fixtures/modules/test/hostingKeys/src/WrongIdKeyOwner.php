<?php

declare(strict_types=1);

namespace Shipard\Module\Test\HostingKeys;

use Shipard\Core\Database\DataSourceConnection;
use Shipard\Module\Hosting\Core\AddressKeys\AddressKeyOwner;

/** Fixture: vlastník, který hlásí jiné id, než pod jakým je deklarovaný. */
class WrongIdKeyOwner implements AddressKeyOwner
{
    public function id(): string
    {
        return 'somethingElse';
    }

    public function expectedKeys(DataSourceConnection $db): iterable
    {
        return [];
    }
}
