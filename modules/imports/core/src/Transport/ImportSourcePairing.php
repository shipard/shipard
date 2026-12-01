<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Transport;

use Shipard\Module\Imports\Core\Raw\SourceCode;

/**
 * Párování jednoho zdroje převodu se vzdáleným zdrojem (#185 D54): druh
 * přenosu a jeho nastavení tak, jak jsou v `main.json`.
 */
final readonly class ImportSourcePairing
{
    /** @param array<string, string> $settings nastavení přenosu (bez klíče `transport`) */
    public function __construct(
        public SourceCode $source,
        public string $transport,
        public array $settings,
    ) {
    }
}
