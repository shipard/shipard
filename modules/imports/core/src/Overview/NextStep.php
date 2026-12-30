<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Overview;

/**
 * Další krok převodu (#185 D40, task U2) — co má člověk u zdroje převodu
 * udělat teď. Pořadí případů je pořadí podmínek: platí první nesplněná
 * ({@see ConversionState::nextStep()}). Před nimi stojí úlohy na pozadí
 * (D61, D72, #196 D146): běžící úloha jakéhokoli druhu, nedokončená
 * přestavba nebo Začít od začátku a selhané nebo přerušené poslední načtení
 * snímku. Za obnovou map jde
 * plán kroků (D66, task U9): rada pro první nedokončenou oblast prvního
 * odemčeného kroku — u nerozhodnutých oblastí Úvodního nastavení, které
 * zdroj umí dodat, nejdřív rada převzít je ze zdroje (D73); u oblasti
 * záznamů Zkontrolovat, Převést a vyřešit nálezy (D118, D119). Stojí-li
 * převod na hotové oblasti, kterou je třeba znovu převést, a takových je
 * v plánu víc, radí Převést vše (D72).
 */
enum NextStep: string
{
    /** Pro zdroj právě běží úloha na pozadí — načtení snímku nebo přestavba. */
    case JobRunning = 'jobRunning';
    /** Poslední Přestavět z rozhodnutí selhalo nebo bylo přerušeno — zdroj dat může být neúplný. */
    case RebuildFailed = 'rebuildFailed';
    /** Poslední Začít od začátku selhalo nebo bylo přerušeno (#196 D146) — zdroj dat může být neúplný. */
    case StartOverFailed = 'startOverFailed';
    /** Poslední načtení snímku selhalo nebo bylo přerušeno a od té doby žádné neproběhlo. */
    case FetchFailed = 'fetchFailed';
    /** Zdroj převodu je zamčený — převod z něj skončil, plán se ho netýká. */
    case SourceLocked = 'sourceLocked';
    /** Zdroj nemá aktivní snímek. */
    case LoadSnapshot = 'loadSnapshot';
    /** Druh zdroje nemá ve zdroji dat konektor. */
    case EnableConnector = 'enableConnector';
    /** Snímek neprošel vymazáním tajemství (načtený před D39). */
    case ReloadSnapshot = 'reloadSnapshot';
    /** Není zvolený první převáděný rok. */
    case Setup = 'setup';
    /** Mapy nejsou obnovené pro aktivní snímek a převáděné období. */
    case RefreshMaps = 'refreshMaps';
    /**
     * Krok Úvodní nastavení má nerozhodnuté oblasti, které zdroj umí dodat —
     * Převzít úvodní nastavení ze zdroje (D73).
     */
    case TakeSetup = 'takeSetup';
    /** Oblast, na které převod stojí, nemá zvolený způsob plnění. */
    case ChooseMode = 'chooseMode';
    /**
     * Oblast má data z jiného způsobu (D89): neplní se ze zdroje, ale drží
     * řádky převedené z mapy — Přestavět z rozhodnutí.
     */
    case RebuildForMode = 'rebuildForMode';
    /** Mapa oblasti má nabízené návrhy — Schválit návrhy (#225 D11). */
    case ApproveProposals = 'approveProposals';
    /** Nabízené položky mapy oblasti nemají návrh — vybrat cíl (#225 D11). */
    case ChooseEntries = 'chooseEntries';
    /** Položky mapy oblasti čekají na rozhodnutí. */
    case DecideArea = 'decideArea';
    /** Schválené položky mapy oblasti míří na cíl, který neexistuje (#195 D152) — rozhodnout je znovu. */
    case TargetMissing = 'targetMissing';
    /** Totéž u hotové oblasti — odemknout ji a rozhodnout položky znovu. */
    case TargetMissingLocked = 'targetMissingLocked';
    /** Oblast stojí na konfliktu kódu položky mapy (#225 D12, D19) — vyřešit ho u položky. */
    case ResolveConflicts = 'resolveConflicts';
    /** Totéž u hotové oblasti — odemknout ji a konflikty vyřešit. */
    case ResolveConflictsLocked = 'resolveConflictsLocked';
    /** Oblasti bez zápisů zbývají nálezy, které převést nejdou (#225 D19) — ukázat je v plánu převodu. */
    case ShowFindings = 'showFindings';
    /** Totéž u hotové oblasti — odemknout ji. */
    case ShowFindingsLocked = 'showFindingsLocked';
    /** Cíl oblasti neodpovídá rozhodnutím — Převést. */
    case ConvertArea = 'convertArea';
    /** Víc hotových oblastí má cíl, který neodpovídá rozhodnutím (po přestavbě) — Převést vše. */
    case ConvertAll = 'convertAll';
    /** Oblast je převedená — označit Hotovo. */
    case LockArea = 'lockArea';
    /** Oblast záznamů ještě nikdo nezkontroloval — Zkontrolovat (D118). */
    case CheckRecords = 'checkRecords';
    /** Záznamy oblasti čekají na převod — Převést. */
    case ConvertRecords = 'convertRecords';
    /** V oblasti záznamů zbývají jen nálezy — řeší se tam, odkud pocházejí (D119). */
    case ResolveRecords = 'resolveRecords';
    /** Všechny kroky plánu jsou hotové. */
    case Done = 'done';

    /** Úroveň upozornění: kroky, bez kterých nejde nic dalšího, varují. */
    public function tone(): string
    {
        return match ($this) {
            self::RebuildFailed, self::StartOverFailed, self::FetchFailed, self::LoadSnapshot, self::EnableConnector, self::ReloadSnapshot, self::RebuildForMode,
            self::TargetMissing, self::TargetMissingLocked, self::ResolveConflicts, self::ResolveConflictsLocked,
            self::ShowFindings, self::ShowFindingsLocked, self::ResolveRecords => 'warning',
            self::Done => 'success',
            default => 'info',
        };
    }
}
