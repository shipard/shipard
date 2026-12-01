<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Transport;

/**
 * {@see FetchProgress} složený z funkcí (#185 task U3): příkaz dá výpis
 * řádků, úloha na pozadí k tomu zápis fáze a průběhu. Bez funkcí nedělá
 * nic — tichý běh (kontrola spojení z aplikace, testy).
 */
final readonly class CallbackFetchProgress implements FetchProgress
{
    /**
     * @param (\Closure(string $message): void)|null $onMessage
     * @param (\Closure(string $phase): void)|null $onPhase
     * @param (\Closure(int $done, ?int $total): void)|null $onBytes
     */
    public function __construct(
        private ?\Closure $onMessage = null,
        private ?\Closure $onPhase = null,
        private ?\Closure $onBytes = null,
    ) {
    }

    public function message(string $message): void
    {
        if ($this->onMessage !== null) {
            ($this->onMessage)($message);
        }
    }

    public function phase(string $phase): void
    {
        if ($this->onPhase !== null) {
            ($this->onPhase)($phase);
        }
    }

    public function bytes(int $done, ?int $total): void
    {
        if ($this->onBytes !== null) {
            ($this->onBytes)($done, $total);
        }
    }
}
