<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas\Preview;

/**
 * Registr druhů náhledu oblasti (#185 D99) — co plán převodu smí jmenovat
 * v `preview.kind`. Druh psaný pro jednu cílovou tabulku ji jmenuje
 * v {@see TABLES}. Obsah náhledu skládá třída druhu
 * ({@see \Shipard\Module\Imports\Core\Ui\Preview\AreaPreviews}).
 */
final class PreviewKinds
{
    /** Parametry oblasti `settings` — tabulka parametrů jako v detailu oblasti. */
    public const PARAMETERS = 'parameters';
    /** Řádky cílové tabulky ve sloupcích z deklarace. */
    public const TABLE = 'table';
    /** Vlastní firma — vlastnosti osoby s příznakem vlastní firmy. */
    public const OWN_PERSON = 'ownPerson';
    /** Osoby — souhrn počtů místo řádků. */
    public const PERSONS = 'persons';
    /** Účty — strom osnovy se starými účty zdroje. */
    public const ACCOUNTS = 'accounts';
    /** Položky — souhrn počtů podle typu položky místo řádků. */
    public const ITEMS = 'items';
    /** Oblast záznamů — skupiny záznamů zdroje s počty a výsledky převodu (D118). */
    public const RECORDS = 'records';

    /** Druhy, které plán zná. */
    public const IDS = [self::PARAMETERS, self::TABLE, self::OWN_PERSON, self::PERSONS, self::ACCOUNTS, self::ITEMS, self::RECORDS];

    /** @var array<string, string> druh → cílová tabulka, pro kterou je napsaný */
    public const TABLES = [
        self::OWN_PERSON => 'base_persons_persons',
        self::PERSONS    => 'base_persons_persons',
        self::ACCOUNTS   => 'economy_accounting_accounts',
        self::ITEMS      => 'economy_items',
    ];
}
