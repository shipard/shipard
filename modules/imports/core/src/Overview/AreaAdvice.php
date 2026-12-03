<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Overview;

use Shipard\Module\Imports\Core\Areas\AreaState;

/**
 * Rada pro oblast převodu (#185 D97) — co má člověk s oblastí v jejím stavu
 * udělat a kterou akcí. **Jediné místo tohoto rozhodnutí**: čte ho „Další
 * krok“ ({@see ConversionState::nextStep()}) pro oblast, na které převod
 * stojí, i karta kroku na stránce Převod dat pro první nedokončenou oblast
 * každého kroku.
 *
 * Rada je vlastnost jedné oblasti. Co plyne z celého plánu — víc hotových
 * oblastí k převedení radí Převést vše (D72) — přidává volající.
 */
enum AreaAdvice: string
{
    /** Nerozhodnutou oblast Úvodního nastavení umí zdroj dodat — převzít ji ze zdroje (D73). */
    case TakeSetup = 'takeSetup';
    /** Oblast nemá zvolený způsob plnění. */
    case ChooseMode = 'chooseMode';
    /** Mapa oblasti není aktuální. */
    case RefreshMaps = 'refreshMaps';
    /** Data z jiného způsobu (D89) — změnu způsobu promítne do dat jen Začít znovu. */
    case Restart = 'restart';
    /** Položky mapy nebo parametry oblasti čekají na rozhodnutí. */
    case Decide = 'decide';
    /** Cíl oblasti neodpovídá rozhodnutím. */
    case Convert = 'convert';
    /** Oblast je převedená — označit Hotovo. */
    case Lock = 'lock';

    /** Akce záznamu zdroje převodu (`recordActions` doplňku). */
    public const string ACTION_TAKE_SETUP = 'imports.core.takeSetupFromSource';
    public const string ACTION_REFRESH_MAPS = 'imports.core.refreshMaps';
    public const string ACTION_RESTART = 'imports.core.restart';
    /** Akce záznamu oblasti převodu. */
    public const string ACTION_MODE = 'imports.core.mode';
    public const string ACTION_CONVERT = 'imports.core.convert';
    public const string ACTION_LOCK = 'imports.core.lock';

    /**
     * @param int $takeSetup kolik nerozhodnutých oblastí kroku Úvodní
     *        nastavení umí zdroj dodat; mimo ten krok 0
     * @return self|null `null` = oblast je hotová, radit není co
     */
    public static function of(AreaState $state, int $takeSetup = 0): ?self
    {
        return match ($state) {
            // Úvodní nastavení, které zdroj umí dodat, jde převzít jednou akcí (D73).
            AreaState::Undecided => $takeSetup > 0 ? self::TakeSetup : self::ChooseMode,
            // Oblast ze zdroje bez mapy nebo s neaktuální mapou.
            AreaState::Stale => self::RefreshMaps,
            AreaState::Mismatch => self::Restart,
            AreaState::ToDecide => self::Decide,
            AreaState::ToConvert, AreaState::LockedToConvert => self::Convert,
            AreaState::Ready => self::Lock,
            AreaState::Done => null,
        };
    }

    /** Krok „Dalšího kroku“, kterým se rada hlásí u oblasti, na které převod stojí. */
    public function nextStep(): NextStep
    {
        return match ($this) {
            self::TakeSetup => NextStep::TakeSetup,
            self::ChooseMode => NextStep::ChooseMode,
            self::RefreshMaps => NextStep::RefreshMaps,
            self::Restart => NextStep::RestartForMode,
            self::Decide => NextStep::DecideArea,
            self::Convert => NextStep::ConvertArea,
            self::Lock => NextStep::LockArea,
        };
    }

    /**
     * Akce záznamu, která radu provede (globální id z `recordActions`).
     * `null` = rada se neprovádí akcí záznamu: rozhoduje se v položkách
     * mapy, parametry oblasti `settings` v Nastavení.
     */
    public function action(): ?string
    {
        return match ($this) {
            self::TakeSetup => self::ACTION_TAKE_SETUP,
            self::ChooseMode => self::ACTION_MODE,
            self::RefreshMaps => self::ACTION_REFRESH_MAPS,
            self::Restart => self::ACTION_RESTART,
            self::Decide => null,
            self::Convert => self::ACTION_CONVERT,
            self::Lock => self::ACTION_LOCK,
        };
    }

    /** Provádí se rada na zdroji převodu (ne na oblasti)? */
    public function onSource(): bool
    {
        return in_array($this, [self::TakeSetup, self::RefreshMaps, self::Restart], true);
    }
}
