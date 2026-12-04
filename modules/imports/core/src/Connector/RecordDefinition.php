<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Connector;

/**
 * Oblast záznamů, kterou konektor plní (#185 D113, task import-records U2).
 * Formát musí souhlasit s plánem převodu — hlídá {@see RecordSourceRules}.
 */
final readonly class RecordDefinition
{
    /**
     * @param string $area id oblasti plánu druhu `records` (`documents`)
     * @param string $format formát pokynů, které konektor dodává (`shpd.docs.document.v1`)
     */
    public function __construct(
        public string $area,
        public string $format,
    ) {
        if ($area === '' || $format === '') {
            throw new \InvalidArgumentException('Record definition: area and format must not be empty');
        }
    }
}
