<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Connector;

/**
 * Jedna položka nabídky přenosů konektoru (#185 D51): druh přenosu
 * z registru `importTransports` a parametry, se kterými ho zdroj tohoto
 * druhu podporuje. Parametry vykládá přenos
 * (`Transport\ImportTransport::checkOffer()`), tady se jen nesou.
 */
final readonly class TransportOffer
{
    /**
     * @param array<string, mixed> $params
     * @throws \InvalidArgumentException když druh přenosu není identifikátor
     */
    public function __construct(
        public string $type,
        public array $params = [],
    ) {
        if (preg_match('/^[a-z][a-zA-Z0-9]*\z/', $type) !== 1) {
            throw new \InvalidArgumentException("Transport offer type '{$type}' must be an identifier");
        }
    }
}
