<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas\Records;

use Shipard\Module\Imports\Core\Areas\UnresolvedReference;

/**
 * Pokyn záznamu po vyhodnocení odkazů převodu ({@see RecordReferences}).
 *
 * Tři výsledky: pokyn s id místo odkazů; pokyn, který nevznikne, protože
 * některý odkaz vyřešit nejde (`$unresolved`); a záznam, který se nepřevádí,
 * protože odkazuje na položku „nepřevádět“ oblasti ze `skipWhenNotConverted`
 * (`$skipped`).
 */
final readonly class ResolvedReferences
{
    /**
     * @param array<string, mixed> $payload pokyn; nevyřešený odkaz v něm zůstává, jak ho dal konektor
     * @param list<UnresolvedReference> $unresolved odkazy, které vyřešit nejdou — `column` je cesta v pokynu
     * @param array{area: string, key: string, label: string}|null $skipped
     *        odkazovaná oblast, klíč položky a její popis ve zdroji
     */
    public function __construct(
        public array $payload,
        public array $unresolved = [],
        public ?array $skipped = null,
    ) {
    }
}
