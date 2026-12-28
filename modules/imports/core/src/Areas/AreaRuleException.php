<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas;

/**
 * Porušené pravidlo oblasti převodu (#185 D67): způsob, zámek, Převést.
 * `rule` je stabilní kód — akce podle něj skládá text v jazyce uživatele
 * (`area.rule.<kód>` v katalogu textů), zpráva výjimky je anglicky pro log
 * a konzoli.
 */
final class AreaRuleException extends \RuntimeException
{
    public const UNKNOWN_AREA = 'unknownArea';
    public const LOCKED = 'locked';
    /** Způsob: oblast je v rozsahu převodu vždy (`scope.always`) — nepřevádět nejde. */
    public const NOT_OPTIONAL = 'notOptional';
    /** Způsob: oblast potřebují převáděné oblasti (parametr `areas`, #225 D2) — nepřevádět nejde. */
    public const NEEDED_BY = 'neededBy';
    public const NO_MAP = 'noMap';
    /** Způsob: oblast zdroj převodu neplní (`fromSource: false`). */
    public const NOT_FROM_SOURCE = 'notFromSource';
    /** Způsob: zdroj dodává oblasti jen hodnoty navíc k výchozím datům (`sourceMode: false`, D137). */
    public const NO_SOURCE_MODE = 'noSourceMode';
    /** Způsob: oblast záznamů plní jen zdroj převodu (D113). */
    public const RECORDS_FROM_SOURCE_ONLY = 'recordsFromSourceOnly';
    /** Způsob: oblast nemá výchozí data Shipardu (plnič `standard`). */
    public const NO_STANDARD = 'noStandard';
    /** Převést: oblast není ve způsobu „ze zdroje“ ani „výchozí Shipardu“. */
    public const NOT_SOURCE = 'notSource';
    /** Převést: mapa oblasti chybí nebo není aktuální. */
    public const STALE = 'stale';
    /** Převést a Hotovo: oblast má data z jiného způsobu (stav `mismatch`, D89). */
    public const MISMATCH = 'mismatch';
    /** Způsob a Převést: konektor zdroje parametry oblasti `settings` nenavrhuje (= `SettingsRead::NO_SOURCE`). */
    public const NO_SETTINGS_SOURCE = 'noSettingsSource';
    /** Převést: návrhy parametrů nejdou ze zdroje přečíst (= `SettingsRead::UNAVAILABLE`). */
    public const SETTINGS_UNAVAILABLE = 'settingsUnavailable';
    /** Převést: konektor zdroje záznamy oblasti `records` nedodává (= `RecordsRead::NOT_SUPPORTED`). */
    public const RECORDS_NOT_SUPPORTED = 'recordsNotSupported';
    /** Převést: záznamy oblasti nejdou ze zdroje přečíst (= `RecordsRead::UNAVAILABLE`). */
    public const RECORDS_UNAVAILABLE = 'recordsUnavailable';
    /** Převést oblast a Převést vše: oblast záznamů převádí vlastní běh ({@see Records\RecordConverter}), ne převod oblastí. */
    public const RECORDS_BY_JOB = 'recordsByJob';
    /** Převést a Hotovo: krok oblasti čeká na předchozí kroky. */
    public const STEP_LOCKED = 'stepLocked';
    /** Hotovo: oblast není připravená (čeká na způsob, rozhodnutí nebo Převést). */
    public const NOT_READY = 'notReady';
    /** Odemknout: oblast zamčená není. */
    public const NOT_LOCKED = 'notLocked';
    /** Odemknout: v navazujících krocích je zamčená oblast (parametr `areas`). */
    public const DEPENDENT_LOCKED = 'dependentLocked';
    /** Úvodní nastavení: první převáděný rok nejde změnit, dokud je zamčená oblast, o které rozhoduje. */
    public const FIRST_YEAR_LOCKED = 'firstYearLocked';

    /** @param array<string, scalar> $params parametry textu */
    public function __construct(public readonly string $rule, string $message, public readonly array $params = [])
    {
        parent::__construct($message);
    }
}
