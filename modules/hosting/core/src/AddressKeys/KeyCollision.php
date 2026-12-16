<?php

declare(strict_types=1);

namespace Shipard\Module\Hosting\Core\AddressKeys;

/** Klíč obsazený jiným řádkem registru — výsledek {@see AddressKeyRegistry::collisions()}. */
final readonly class KeyCollision
{
    public function __construct(
        public string $key,
        public string $kind,
        public string $owner,
        public int $ownerId,
    ) {
    }

    public function isReserved(): bool
    {
        return $this->owner === ReservedNames::OWNER;
    }
}
