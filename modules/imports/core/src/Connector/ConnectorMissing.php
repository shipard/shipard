<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Connector;

/**
 * Druh zdroje převodu nemá ve zdroji dat konektor (#185 task U1) — modul
 * s konektorem není zapnutý, nebo pro tento druh žádný není. Mapy bez něj
 * obnovit nejdou.
 */
final class ConnectorMissing extends \RuntimeException
{
    public static function forKind(string $kind): self
    {
        return new self(
            "Import source kind '{$kind}' has no connector in this data source"
            . ' — enable the module that declares it (shpd-ds ds-module enable <id>).',
        );
    }
}
