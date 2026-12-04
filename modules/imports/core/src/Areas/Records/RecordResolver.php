<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas\Records;

use Shipard\Module\Core\Exchange\Schema\SchemaFingerprint;
use Shipard\Module\Imports\Core\Areas\Records\Format\RecordFormat;

/**
 * Z pokynu konektoru udělá pokyn pro aplikátor formátu (#185 D113, task
 * import-records U3):
 *
 * 1. **odkazy** `{map, key}` nahradí id záznamů cíle ({@see RecordReferences})
 *    — záznam s odkazem na „nepřevádět“ oblasti ze `skipWhenNotConverted` se
 *    nepřevádí, s jiným nevyřešeným odkazem nevznikne,
 * 2. doplní **původ** — `source.kind` = druh původu převodu, `source.ref`
 *    = klíč záznamu ve zdroji (klíč idempotence aplikátoru),
 * 3. nechá formát pokyn **dokončit** (pořadí čísla dokladu, D111),
 * 4. spočítá **otisk** — SHA-256 kanonického JSON vyhodnoceného pokynu
 *    (klíče objektů seřazené), takže stejný pokyn dá stejný otisk bez
 *    ohledu na pořadí klíčů u konektoru.
 *
 * Otisk se počítá z vyhodnoceného pokynu: změna rozhodnutí v odkazované
 * mapě změní id v pokynu, a tím i otisk (D116).
 */
final class RecordResolver
{
    /** @param string $lineageKind druh původu záznamů z převodu (`import.<druh zdroje>`) */
    public function __construct(
        private readonly RecordReferences $references,
        private readonly RecordFormat $format,
        private readonly string $lineageKind,
    ) {
    }

    /**
     * @param string $key klíč záznamu ve zdroji
     * @param array<string, mixed> $payload pokyn konektoru (bez `source`)
     */
    public function resolve(string $key, array $payload): ResolvedRecord
    {
        $resolved = $this->references->resolve($payload);
        if ($resolved->skipped !== null) {
            return new ResolvedRecord(null, skipped: $resolved->skipped);
        }
        if ($resolved->unresolved !== []) {
            return new ResolvedRecord(null, unresolved: $resolved->unresolved);
        }
        $payload = $resolved->payload;
        $payload['source'] = ['kind' => $this->lineageKind, 'ref' => $key];
        [$payload, $notes] = $this->format->finish($payload);
        return new ResolvedRecord($payload, self::fingerprint($payload), notes: $notes);
    }

    /** @param array<string, mixed> $payload */
    public static function fingerprint(array $payload): string
    {
        return (string) SchemaFingerprint::of($payload);
    }
}
