<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas\Records\Format;

/**
 * Formát záznamů oblasti `records` (#185 D113) — to, co o ukládání záznamu
 * ví jen jeho výměnný formát: jak se pozná záznam, který v cíli už je, co
 * se v pokynu dopočítá po vyhodnocení odkazů a kdo pokyn uloží nebo
 * zkontroluje. Převod záznamů ({@see \Shipard\Module\Imports\Core\Areas\Records\RecordConverter})
 * o konkrétním formátu neví.
 *
 * Instance žije jeden běh převodu a smí si držet paměť (číselné řady,
 * aplikátor); {@see release()} ji po dávce záznamů uvolní.
 */
interface RecordFormat
{
    /**
     * Živé záznamy cílové tabulky s původem z převodu — stejné pravidlo
     * „živý“ jako idempotence formátu (u dokladů: koš se nepočítá).
     *
     * @param string $lineageKind druh původu (`import.<druh zdroje>`)
     * @return array<string, array{id: int, label: string, date: ?string}>
     *         klíč záznamu ve zdroji → záznam; víc živých = nejnovější
     */
    public function existing(string $lineageKind): array;

    /**
     * Dokončí pokyn po vyhodnocení odkazů a doplnění původu — to, co jde
     * říct až s id záznamů cíle (u dokladů pořadí čísla podle vzorce řady,
     * D111).
     *
     * @param array<string, mixed> $payload
     * @return array{0: array<string, mixed>, 1: list<array{code: string, path: string, message: string}>}
     *         pokyn a poznámky k němu
     */
    public function finish(array $payload): array;

    /**
     * Uloží záznam — ve vlastní transakci formátu. Výjimku nechytá, to
     * dělá převod.
     *
     * @param array<string, mixed> $payload dokončený pokyn
     */
    public function apply(array $payload): RecordOutcome;

    /**
     * Zkontroluje pokyn bez zápisu.
     *
     * @param array<string, mixed> $payload dokončený pokyn
     */
    public function check(array $payload): RecordOutcome;

    /** Uvolní paměť, kterou formát drží kvůli ukládání (aplikátor a jeho resolvery). */
    public function release(): void;
}
