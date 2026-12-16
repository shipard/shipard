<?php

declare(strict_types=1);

namespace Shipard\Module\Test\HostingKeys;

use Shipard\Core\Database\DataSourceConnection;
use Shipard\Module\Hosting\Core\AddressKeys\AddressKeyOwner;

/** Fixture: vlastník adresních klíčů s pevným seznamem klíčů (nastavitelný statickou vlastností). */
class FixtureKeyOwner implements AddressKeyOwner
{
    /** @var list<array{ownerId: int, kind: string, key: string}> */
    public static array $keys = [];

    public function id(): string
    {
        return 'fixture';
    }

    public function expectedKeys(DataSourceConnection $db): iterable
    {
        return self::$keys;
    }
}
