<?php

declare(strict_types=1);

namespace Shipard\Core\MiniApp;

/**
 * Vlastní endpointy miniaplikace (#184 U4, D6): miniaplikace mluví se
 * serverem jen přes operace své třídy — modul ji deklaruje klíčem `api`
 * u položky `miniApps` v `module.jsonc`. Jádro má jeden endpoint
 * `GET|POST /_ui/mini-apps/{id}/op/{operace}`.
 *
 * Třída se vytváří bez argumentů konstruktoru. Operace a jejich metodu
 * vyjmenovává {@see operations()}: `GET` čte (vstup = query parametry),
 * `POST` zapisuje (vstup = JSON tělo). Zdroj dat jen ke čtení operaci
 * `POST` nepustí vůbec — odmítne ji už politika před controllerem.
 *
 * Chybu vstupu hlásí {@see MiniAppInputException} (422 s `details[]`).
 * Jiná výjimka a výsledek, který nejde poslat jako JSON, se zalogují
 * a odpověď je 500 bez podrobností ({@see MiniAppRunner}) — třída proto
 * chybu databáze nechytá.
 */
interface MiniAppApi
{
    /**
     * Operace třídy a metoda, kterou se volají.
     *
     * @return array<string, 'GET'|'POST'> jméno operace (`[a-z][a-zA-Z0-9]*`) → metoda
     */
    public function operations(): array;

    /**
     * Provede operaci vyjmenovanou v {@see operations()}.
     *
     * @param array<string, mixed> $input query parametry (`GET`), nebo JSON tělo (`POST`)
     * @return array<string, mixed> data odpovědi, serializovatelná do JSON
     * @throws MiniAppInputException vstup není platný
     */
    public function run(string $operation, array $input, MiniAppContext $ctx): array;
}
