<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Transport;

/**
 * Druh přenosu snímku cizího systému do surové vrstvy (#185 D50, task U1) —
 * vyměnitelný mechanismus, který řeší jen to, **jak** se balík a přílohy
 * dostanou ze zdroje. Pořadí kroků (balík → načtení → přílohy → kontrola)
 * řídí {@see RawFetcher} a je pro všechny přenosy stejné (D28, D49).
 *
 * Registruje se polem `importTransports` v `module.jsonc` (`{id, class}`);
 * třída vzniká bez argumentů konstruktoru. Rozhraní dnes pokrývá přenosy
 * typu „stáhni“ — rozšíří se až s prvním jiným druhem.
 *
 * Metody `check*` vracejí seznam problémů; prázdný seznam = v pořádku.
 */
interface ImportTransport
{
    /**
     * Parametry, se kterými přenos nabízí konektor
     * (`Connector\TransportOffer::$params`).
     *
     * @param array<string, mixed> $params
     * @return list<string>
     */
    public function checkOffer(array $params): array;

    /**
     * Nastavení párování zdroje dat se vzdáleným zdrojem (`importSources`
     * v `main.json` bez klíče `transport`).
     *
     * @param array<string, string> $settings
     * @return list<string>
     */
    public function checkSettings(array $settings): array;

    /**
     * Spojení se zdrojem a povolení — nic nemění, na zdroji ani tady.
     * Nedostupný zdroj je problém ve výsledku, ne výjimka.
     */
    public function check(FetchContext $context): TransportCheck;

    /**
     * Nechá vyrobit balík a dostane ho do `$targetDir` (existující prázdný
     * adresář jen pro vlastníka). Selže-li stažení po vyrobení balíku,
     * přenos ho na zdroji uklidí sám.
     *
     * Průběh hlásí řádky a — umí-li to — staženými bajty.
     *
     * @throws TransportFailed
     */
    public function fetchPackage(FetchContext $context, string $targetDir, FetchProgress $progress): FetchedPackage;

    /**
     * Uklidí stažený balík na zdroji. Lokální kopii maže volající.
     *
     * @throws TransportFailed
     */
    public function cleanupPackage(FetchContext $context, FetchedPackage $package): void;

    /**
     * Dostane přílohy zdroje do `$attDir` (`raw/<kód>/att/`). Nic tam
     * nemaže a existující soubor nepřepisuje na místě — změněný soubor
     * musí dostat nový inode (`docs/raw-layer.md` kap. 7).
     *
     * Celek pro průběh je v {@see FetchContext::$attachmentsBytes}.
     *
     * @throws TransportFailed
     */
    public function syncAttachments(FetchContext $context, string $attDir, FetchProgress $progress): void;
}
