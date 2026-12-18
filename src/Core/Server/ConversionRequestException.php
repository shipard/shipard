<?php

declare(strict_types=1);

namespace Shipard\Core\Server;

/**
 * Sekce `conversion` požadavku nemá platný tvar ({@see ConversionRequest}).
 * Nese cestu nálezu (`conversion.settings.remote`); zpráva ji má na začátku.
 */
final class ConversionRequestException extends \InvalidArgumentException
{
    public function __construct(
        public readonly string $path,
        string $problem,
    ) {
        parent::__construct($path . ' ' . $problem);
    }
}
