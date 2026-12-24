<?php

declare(strict_types=1);

namespace Shipard\Module\Economy\Pos\Sale;

use Shipard\Module\Core\Exchange\Common\ApplyResult;

/**
 * Co úhrada potřebuje od dokladů (#222 U33): uložit pokyn prodejky,
 * zamknout souběh podle jejího původu, transakci kolem prodejky a dokončení
 * prodeje a přečíst, co prodejka skutečně spočítala.
 *
 * Rozhraní je tu kvůli testům {@see SalePayment} bez databáze; nad zdrojem
 * dat ho plní {@see ApplierSaleDocuments}.
 */
interface SaleDocuments
{
    /**
     * Zámek souběžných úhrad téhož prodeje — drží se od chvíle před
     * transakcí do jejího commitu. `false` = totéž právě ukládá jiné volání.
     *
     * @param array<string, mixed> $instruction
     */
    public function lock(array $instruction): bool;

    /** @param array<string, mixed> $instruction */
    public function unlock(array $instruction): void;

    /**
     * Transakce úhrady: výjimka z `$work` vrátí všechno, co v ní vzniklo.
     *
     * @template T
     * @param \Closure(): T $work
     * @return T
     */
    public function transaction(\Closure $work): mixed;

    /**
     * Uloží pokyn prodejky. Neúspěch je výsledek, ne výjimka — a nic po něm
     * nezůstane.
     *
     * @param array<string, mixed> $instruction
     */
    public function apply(array $instruction): ApplyResult;

    /**
     * Číslo a celková částka uložené prodejky.
     *
     * @return array{number: ?string, total: float}|null null = doklad není
     */
    public function head(int $docId): ?array;
}
