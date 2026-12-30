<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Overview;

use Shipard\Module\Imports\Core\Areas\AreaState;
use Shipard\Module\Imports\Core\Areas\AreaStatus;
use Shipard\Module\Imports\Core\Areas\Records\RecordsRead;

/**
 * Rada pro oblast převodu (#185 D97) — co má člověk s oblastí v jejím stavu
 * udělat a kterou akcí. **Jediné místo tohoto rozhodnutí**: čte ho „Další
 * krok“ ({@see ConversionState::nextStep()}) pro oblast, na které převod
 * stojí, i karta kroku na stránce Převod dat pro první nedokončenou oblast
 * každého kroku.
 *
 * Pořadí u oblasti s mapou (#225 D11): Schválit návrhy → Rozhodnout
 * (K výběru) → Převést → Hotovo. Oblast, jejíž výchozí data ještě nejsou
 * doplněná, má první Převést — počty nabízených položek pro ni dává
 * {@see AreaStatus} nulové.
 *
 * Rada je vlastnost jedné oblasti. Co plyne z celého plánu — víc hotových
 * oblastí k převedení radí Převést vše (D72) — přidává volající.
 *
 * Oblast záznamů (D113) se nerozhoduje po položkách a její převod je úloha
 * na pozadí — radu pro ni dávají výsledky po záznamech ({@see ofRecords()}):
 * nejdřív Zkontrolovat, pak Převést a nakonec vyřešit nálezy, které Převést
 * nevyřeší.
 */
enum AreaAdvice: string
{
    /** Nerozhodnutou oblast Úvodního nastavení umí zdroj dodat — převzít ji ze zdroje (D73). */
    case TakeSetup = 'takeSetup';
    /** Oblast nemá zvolený způsob plnění. */
    case ChooseMode = 'chooseMode';
    /** Mapa oblasti není aktuální. */
    case RefreshMaps = 'refreshMaps';
    /** Data z jiného způsobu (D89) — změnu způsobu promítne do dat jen Přestavět z rozhodnutí. */
    case Rebuild = 'rebuild';
    /** Mapa oblasti má nabízené návrhy — schválit je jedním tlačítkem (#225 D11). */
    case ApproveProposals = 'approveProposals';
    /** Nabízené položky mapy nemají návrh — vybrat cíl na záložce „K výběru“ (#225 D11). */
    case Choose = 'choose';
    /** Položky mapy nebo parametry oblasti čekají na rozhodnutí. */
    case Decide = 'decide';
    /** Schválené položky mapy míří na cíl, který neexistuje (#195 D152) — rozhodnout je znovu. */
    case TargetMissing = 'targetMissing';
    /** Totéž u hotové oblasti — odemknout ji a rozhodnout položky znovu. */
    case TargetMissingLocked = 'targetMissingLocked';
    /** Převést nemá co zapsat a zbývá konflikt kódu položky mapy (#225 D12, D19) — vyřešit ho u položky. */
    case ResolveConflicts = 'resolveConflicts';
    /** Totéž u hotové oblasti — nejdřív ji odemknout. */
    case ResolveConflictsLocked = 'resolveConflictsLocked';
    /** Převést nemá co zapsat a zbývají nálezy, které převést nejdou (#225 D19) — ukázat je v plánu převodu. */
    case ShowFindings = 'showFindings';
    /** Totéž u hotové oblasti — nejdřív ji odemknout. */
    case ShowFindingsLocked = 'showFindingsLocked';
    /** Cíl oblasti neodpovídá rozhodnutím. */
    case Convert = 'convert';
    /** Oblast je převedená — označit Hotovo. */
    case Lock = 'lock';
    /** Oblast záznamů ještě nikdo nezkontroloval ani nepřeváděl — Zkontrolovat (D118). */
    case CheckRecords = 'checkRecords';
    /** Záznamy oblasti čekají na převod — Převést jako úloha na pozadí. */
    case ConvertRecords = 'convertRecords';
    /** Zbývají jen záznamy s nálezem — Převést je nevyřeší (D119). */
    case ResolveRecords = 'resolveRecords';

    /** Akce záznamu zdroje převodu (`recordActions` doplňku). */
    public const string ACTION_TAKE_SETUP = 'imports.core.takeSetupFromSource';
    public const string ACTION_REFRESH_MAPS = 'imports.core.refreshMaps';
    public const string ACTION_REBUILD = 'imports.core.rebuild';
    /** Akce záznamu oblasti převodu. */
    public const string ACTION_MODE = 'imports.core.mode';
    public const string ACTION_CONVERT = 'imports.core.convert';
    public const string ACTION_LOCK = 'imports.core.lock';
    public const string ACTION_UNLOCK = 'imports.core.unlock';
    public const string ACTION_CHECK_RECORDS = 'imports.core.checkRecords';
    public const string ACTION_APPROVE_PROPOSED = 'imports.core.approveProposed';

    /**
     * @param int $takeSetup kolik nerozhodnutých oblastí kroku Úvodní
     *        nastavení umí zdroj dodat; mimo ten krok 0
     * @param RecordsRead|null $records podklad stavu oblasti záznamů; jiná
     *        oblast ho nemá
     * @param int $targetMissing položky bez cíle, které čekají na nové
     *        rozhodnutí (#195 D152, {@see \Shipard\Module\Imports\Core\Areas\AreaStatus::targetMissingToDecide()})
     *        — volající je dává, až když Převést nemá co dělat
     * @param int $conflicts konflikty kódu položek mapy, na kterých oblast
     *        stojí (#225 D12, D19, {@see \Shipard\Module\Imports\Core\Areas\AreaStatus::conflictsToResolve()})
     * @param int $proposals nabízené návrhy mapy ke schválení (#225 D11,
     *        {@see \Shipard\Module\Imports\Core\Areas\AreaStatus::proposalsToApprove()})
     * @param int $toChoose nabízené položky mapy bez návrhu
     *        ({@see \Shipard\Module\Imports\Core\Areas\AreaStatus::offeredToChoose()})
     * @param int $findings nálezy, které nejdou převést a na kterých oblast
     *        stojí (#225 D19, {@see \Shipard\Module\Imports\Core\Areas\AreaStatus::findingsToShow()})
     * @return self|null `null` = oblast je hotová, radit není co
     */
    public static function of(
        AreaState $state,
        int $takeSetup = 0,
        ?RecordsRead $records = null,
        int $targetMissing = 0,
        int $conflicts = 0,
        int $proposals = 0,
        int $toChoose = 0,
        int $findings = 0,
    ): ?self {
        if ($records !== null && in_array($state, [AreaState::ToConvert, AreaState::LockedToConvert], true)) {
            return self::ofRecords($records, $state === AreaState::LockedToConvert);
        }
        // Schválené „zmapovat“ bez cíle (#195 D152): Převést je nevyřeší — rozhodnout znovu,
        // u hotové oblasti po odemčení. Jen ve stavech, které ten nález dává ({@see AreaState::of()}).
        if ($targetMissing > 0 && $state === AreaState::ToDecide) {
            return self::TargetMissing;
        }
        if ($targetMissing > 0 && $state === AreaState::LockedToConvert) {
            return self::TargetMissingLocked;
        }
        // Hotová oblast, která stojí na konfliktu (#225 D12): Převést ho nezmění — odemknout a vyřešit.
        if ($conflicts > 0 && $state === AreaState::LockedToConvert) {
            return self::ResolveConflictsLocked;
        }
        // Hotová oblast, které bez zápisů zbývají jiné nálezy (#225 D19) — odemknout.
        if ($findings > 0 && $state === AreaState::LockedToConvert) {
            return self::ShowFindingsLocked;
        }
        // Co zbývá rozhodnout, jde před Převést i Hotovo (#225 D11): nejdřív návrhy, pak položky bez návrhu.
        if (in_array($state, [AreaState::ToDecide, AreaState::ToConvert, AreaState::Ready], true)) {
            if ($proposals > 0) {
                return self::ApproveProposals;
            }
            if ($toChoose > 0) {
                return self::Choose;
            }
        }
        return match ($state) {
            // Úvodní nastavení, které zdroj umí dodat, jde převzít jednou akcí (D73).
            AreaState::Undecided => $takeSetup > 0 ? self::TakeSetup : self::ChooseMode,
            // Oblast ze zdroje bez mapy nebo s neaktuální mapou.
            AreaState::Stale => self::RefreshMaps,
            AreaState::Mismatch => self::Rebuild,
            AreaState::ToDecide => self::Decide,
            AreaState::Conflict => self::ResolveConflicts,
            AreaState::Findings => self::ShowFindings,
            AreaState::ToConvert, AreaState::LockedToConvert => self::Convert,
            AreaState::Ready => self::Lock,
            AreaState::Done => null,
        };
    }

    /**
     * Rada pro oblast ze stavu plánu — totéž co {@see of()} s tím, co oblast o sobě ví.
     *
     * @param int $takeSetup kolik nerozhodnutých oblastí kroku Úvodní nastavení umí zdroj dodat
     */
    public static function ofArea(AreaStatus $area, int $takeSetup = 0): ?self
    {
        return self::of(
            $area->state,
            $takeSetup,
            $area->records,
            $area->targetMissingToDecide(),
            $area->conflictsToResolve(),
            $area->proposalsToApprove(),
            $area->offeredToChoose(),
            $area->findingsToShow(),
        );
    }

    /**
     * Vedlejší rada vedle hlavní (#225 D11): dokud se radí rozhodovat
     * položky, na které převod nečeká, jde oblast převést nebo označit
     * Hotovo i bez nich.
     *
     * @return self|null {@see Convert} nebo {@see Lock}; `null` = vedlejší rada není
     */
    public function besides(AreaState $state): ?self
    {
        if (!in_array($this, [self::ApproveProposals, self::Choose], true)) {
            return null;
        }
        return match ($state) {
            AreaState::ToConvert => self::Convert,
            AreaState::Ready => self::Lock,
            default => null,
        };
    }

    /**
     * Rada pro oblast záznamů, která není vyrovnaná.
     *
     * @param bool $locked oblast je označená Hotovo (po přestavbě) —
     *        záznamy se staví znovu z rozhodnutí, kontrola se neradí
     */
    private static function ofRecords(RecordsRead $records, bool $locked): self
    {
        return match (true) {
            // Bez jediného výsledku: nejdřív kontrola bez zápisu řekne, co Převést udělá.
            !$locked && $records->counts->total() === 0 => self::CheckRecords,
            // Co šlo převést, je převedené — zbylé nálezy další Převést nezmění.
            $records->toConvert() === 0 && $records->findings() > 0 => self::ResolveRecords,
            default => self::ConvertRecords,
        };
    }

    /** Krok „Dalšího kroku“, kterým se rada hlásí u oblasti, na které převod stojí. */
    public function nextStep(): NextStep
    {
        return match ($this) {
            self::TakeSetup => NextStep::TakeSetup,
            self::ChooseMode => NextStep::ChooseMode,
            self::RefreshMaps => NextStep::RefreshMaps,
            self::Rebuild => NextStep::RebuildForMode,
            self::ApproveProposals => NextStep::ApproveProposals,
            self::Choose => NextStep::ChooseEntries,
            self::Decide => NextStep::DecideArea,
            self::TargetMissing => NextStep::TargetMissing,
            self::TargetMissingLocked => NextStep::TargetMissingLocked,
            self::ResolveConflicts => NextStep::ResolveConflicts,
            self::ResolveConflictsLocked => NextStep::ResolveConflictsLocked,
            self::ShowFindings => NextStep::ShowFindings,
            self::ShowFindingsLocked => NextStep::ShowFindingsLocked,
            self::Convert => NextStep::ConvertArea,
            self::Lock => NextStep::LockArea,
            self::CheckRecords => NextStep::CheckRecords,
            self::ConvertRecords => NextStep::ConvertRecords,
            self::ResolveRecords => NextStep::ResolveRecords,
        };
    }

    /**
     * Akce záznamu, která radu provede (globální id z `recordActions`).
     * `null` = rada se neprovádí akcí záznamu: rozhoduje se v položkách
     * mapy, parametry oblasti `settings` v Nastavení, nálezy záznamů tam,
     * odkud pocházejí, nálezy, které nejdou převést, ukáže plán převodu
     * oblasti. Hotovou oblast s nálezem nejdřív odemknout.
     */
    public function action(): ?string
    {
        return match ($this) {
            self::TakeSetup => self::ACTION_TAKE_SETUP,
            self::ChooseMode => self::ACTION_MODE,
            self::RefreshMaps => self::ACTION_REFRESH_MAPS,
            self::Rebuild => self::ACTION_REBUILD,
            self::ApproveProposals => self::ACTION_APPROVE_PROPOSED,
            self::Choose, self::Decide, self::TargetMissing, self::ResolveConflicts, self::ShowFindings => null,
            self::TargetMissingLocked, self::ResolveConflictsLocked, self::ShowFindingsLocked => self::ACTION_UNLOCK,
            self::Convert => self::ACTION_CONVERT,
            self::Lock => self::ACTION_LOCK,
            self::CheckRecords => self::ACTION_CHECK_RECORDS,
            self::ConvertRecords => self::ACTION_CONVERT,
            self::ResolveRecords => null,
        };
    }

    /** Provádí se rada na zdroji převodu (ne na oblasti)? */
    public function onSource(): bool
    {
        return in_array($this, [self::TakeSetup, self::RefreshMaps, self::Rebuild], true);
    }
}
