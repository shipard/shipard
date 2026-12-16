<?php

declare(strict_types=1);

namespace Shipard\Core\Auth;

/**
 * Výsledek {@see UserIdentities::link()}: účet se připojil, už připojený
 * byl (k témuž uživateli — nic se nezapsalo), nebo patří jinému uživateli
 * (nic se nezapsalo). `identityId` a `userId` popisují řádek identity, jak
 * po volání existuje — u `takenByOther` tedy cizího vlastníka.
 */
final readonly class LinkResult
{
    public const string LINKED = 'linked';
    public const string ALREADY_LINKED = 'alreadyLinked';
    public const string TAKEN_BY_OTHER = 'takenByOther';

    public function __construct(
        public string $status,
        public int $identityId,
        public int $userId,
    ) {}

    public function isLinked(): bool
    {
        return $this->status === self::LINKED;
    }

    public function isAlreadyLinked(): bool
    {
        return $this->status === self::ALREADY_LINKED;
    }

    public function isTakenByOther(): bool
    {
        return $this->status === self::TAKEN_BY_OTHER;
    }
}
