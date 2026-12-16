<?php

declare(strict_types=1);

namespace Shipard\Module\Hosting\Core\AddressKeys;

/**
 * Výsledek {@see AddressKeyAudit::check()}. Řádek registru je
 * `{id, key, kind, owner, owner_id}`, očekávaný klíč `{key, kind, owner,
 * owner_id}`.
 */
final readonly class AddressKeyAuditResult
{
    /**
     * @param list<array{key: string, kind: string, owner: string, owner_id: int}> $missing
     * @param list<array{id: int, key: string, kind: string, owner: string, owner_id: int}> $orphaned
     * @param list<array{row: array<string, mixed>, expected: array<string, mixed>}> $wrongOwner
     * @param list<array{row: array<string, mixed>, expected: array<string, mixed>}> $wrongKind
     * @param list<array{key: string, holders: list<array<string, mixed>>}> $conflicts
     */
    public function __construct(
        public int $expected,
        public array $missing,
        public array $orphaned,
        public array $wrongOwner,
        public array $wrongKind,
        public array $conflicts,
    ) {
    }

    public function isClean(): bool
    {
        return $this->missing === [] && $this->orphaned === [] && $this->wrongOwner === []
            && $this->wrongKind === [] && $this->conflicts === [];
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'clean' => $this->isClean(),
            'expected' => $this->expected,
            'missing' => $this->missing,
            'orphaned' => $this->orphaned,
            'wrongOwner' => $this->wrongOwner,
            'wrongKind' => $this->wrongKind,
            'conflicts' => $this->conflicts,
        ];
    }
}
