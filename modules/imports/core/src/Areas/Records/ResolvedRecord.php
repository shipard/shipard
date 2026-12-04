<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas\Records;

use Shipard\Module\Imports\Core\Areas\UnresolvedReference;

/**
 * Záznam konektoru po vyhodnocení ({@see RecordResolver}): pokyn pro
 * aplikátor formátu s otiskem — nebo důvod, proč pokyn nevznikne.
 */
final readonly class ResolvedRecord
{
    /**
     * @param array<string, mixed>|null $payload pokyn pro aplikátor; `null` u přeskočeného a nevyřešeného záznamu
     * @param string|null $fingerprint otisk vyhodnoceného pokynu
     * @param list<UnresolvedReference> $unresolved odkazy, které vyřešit nejdou
     * @param array{area: string, key: string, label: string}|null $skipped
     *        záznam se nepřevádí: odkazovaná oblast, klíč položky a její popis
     * @param list<array{code: string, path: string, message: string}> $notes poznámky formátu (číslo mimo vzorec řady)
     */
    public function __construct(
        public ?array $payload,
        public ?string $fingerprint = null,
        public array $unresolved = [],
        public ?array $skipped = null,
        public array $notes = [],
    ) {
    }
}
