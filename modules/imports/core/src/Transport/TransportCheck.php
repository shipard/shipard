<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Transport;

/**
 * Výsledek kontroly přenosu (#185 task U1): spojení a povolení ověřené bez
 * jakékoli změny. Prázdný seznam problémů = přenos může běžet.
 */
final readonly class TransportCheck
{
    /**
     * @param list<string> $problems proč přenos běžet nemůže
     * @param list<string> $info informace pro člověka (verze protistrany…)
     * @param bool|null $sourceSynthetic zdroj má na své straně příznak
     *        syntetických dat; `null` = přenos to neví
     */
    public function __construct(
        public array $problems = [],
        public array $info = [],
        public ?bool $sourceSynthetic = null,
    ) {
    }

    public function ok(): bool
    {
        return $this->problems === [];
    }
}
