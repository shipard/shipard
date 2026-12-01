<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Transport;

/**
 * `raw-fetch` selhal dřív, než nový snímek začal platit (#185 task U7):
 * balík se nepovedlo vyrobit, stáhnout nebo načíst. Dosavadní aktivní
 * snímek zůstal beze změny a lokální balík je smazaný.
 */
final class RawFetchFailed extends \RuntimeException
{
    /**
     * @param string $step krok, který selhal: `package` | `load`
     * @param list<string> $problems jednotlivé nálezy (neplatný balík)
     */
    public function __construct(
        public readonly string $step,
        string $message,
        public readonly array $problems = [],
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
