<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Overview;

use Shipard\Module\Imports\Core\Areas\AreaState;
use Shipard\Module\Imports\Core\Areas\Records\RecordsRead;

/**
 * Rada pro oblast převodu (#185 D97) — co má člověk s oblastí v jejím stavu
 * udělat a kterou akcí. **Jediné místo tohoto rozhodnutí**: čte ho „Další
 * krok“ ({@see ConversionState::nextStep()}) pro oblast, na které převod
 * stojí, i karta kroku na stránce Převod dat pro první nedokončenou oblast
 * každého kroku.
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
    /** Položky mapy nebo parametry oblasti čekají na rozhodnutí. */
    case Decide = 'decide';
    /** Schválené položky mapy míří na cíl, který neexistuje (#195 D152) — rozhodnout je znovu. */
    case TargetMissing = 'targetMissing';
    /** Totéž u hotové oblasti — odemknout ji a rozhodnout položky znovu. */
    case TargetMissingLocked = 'targetMissingLocked';
    /** Převést nemá co dělat, zbývají jen konflikty položek mapy (#225 D12) — vyřešit je u položek. */
    case ResolveConflicts = 'resolveConflicts';
    /** Totéž u hotové oblasti — nejdřív ji odemknout. */
    case ResolveConflictsLocked = 'resolveConflictsLocked';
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

    /**
     * @param int $takeSetup kolik nerozhodnutých oblastí kroku Úvodní
     *        nastavení umí zdroj dodat; mimo ten krok 0
     * @param RecordsRead|null $records podklad stavu oblasti záznamů; jiná
     *        oblast ho nemá
     * @param int $targetMissing položky bez cíle, které čekají na nové
     *        rozhodnutí (#195 D152, {@see \Shipard\Module\Imports\Core\Areas\AreaStatus::targetMissingToDecide()})
     *        — volající je dává, až když Převést nemá co dělat
     * @param int $conflicts konflikty položek mapy, které drží oblast mimo
     *        vyrovnání samy (#225 D12, {@see \Shipard\Module\Imports\Core\Areas\AreaStatus::conflictsToResolve()})
     * @return self|null `null` = oblast je hotová, radit není co
     */
    public static function of(AreaState $state, int $takeSetup = 0, ?RecordsRead $records = null, int $targetMissing = 0, int $conflicts = 0): ?self
    {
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
        // Hotová oblast, kterou drží jen konflikty (#225 D12): Převést je nezmění — odemknout a vyřešit.
        if ($conflicts > 0 && $state === AreaState::LockedToConvert) {
            return self::ResolveConflictsLocked;
        }
        return match ($state) {
            // Úvodní nastavení, které zdroj umí dodat, jde převzít jednou akcí (D73).
            AreaState::Undecided => $takeSetup > 0 ? self::TakeSetup : self::ChooseMode,
            // Oblast ze zdroje bez mapy nebo s neaktuální mapou.
            AreaState::Stale => self::RefreshMaps,
            AreaState::Mismatch => self::Rebuild,
            AreaState::ToDecide => self::Decide,
            AreaState::Conflict => self::ResolveConflicts,
            AreaState::ToConvert, AreaState::LockedToConvert => self::Convert,
            AreaState::Ready => self::Lock,
            AreaState::Done => null,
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
            self::Decide => NextStep::DecideArea,
            self::TargetMissing => NextStep::TargetMissing,
            self::TargetMissingLocked => NextStep::TargetMissingLocked,
            self::ResolveConflicts => NextStep::ResolveConflicts,
            self::ResolveConflictsLocked => NextStep::ResolveConflictsLocked,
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
     * odkud pocházejí. Položky bez cíle u hotové oblasti nejdřív odemknout.
     */
    public function action(): ?string
    {
        return match ($this) {
            self::TakeSetup => self::ACTION_TAKE_SETUP,
            self::ChooseMode => self::ACTION_MODE,
            self::RefreshMaps => self::ACTION_REFRESH_MAPS,
            self::Rebuild => self::ACTION_REBUILD,
            self::Decide, self::TargetMissing, self::ResolveConflicts => null,
            self::TargetMissingLocked, self::ResolveConflictsLocked => self::ACTION_UNLOCK,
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
