<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Overview;

/**
 * Další krok převodu (#185 D40, task U2) — co má člověk u zdroje převodu
 * udělat teď. Pořadí případů je pořadí podmínek: platí první nesplněná
 * ({@see ConversionState::nextStep()}). Před nimi stojí úlohy na pozadí
 * (D61, D72): běžící úloha jakéhokoli druhu, nedokončené Začít znovu
 * a selhané nebo přerušené poslední načtení snímku.
 */
enum NextStep: string
{
    /** Pro zdroj právě běží úloha na pozadí — načtení snímku nebo Začít znovu. */
    case JobRunning = 'jobRunning';
    /** Poslední Začít znovu selhalo nebo bylo přerušeno — zdroj dat může být neúplný. */
    case RestartFailed = 'restartFailed';
    /** Poslední načtení snímku selhalo nebo bylo přerušeno a od té doby žádné neproběhlo. */
    case FetchFailed = 'fetchFailed';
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
    /** Položky map čekají na rozhodnutí. */
    case Decide = 'decide';
    /** Mapy jsou rozhodnuté. */
    case Done = 'done';

    /** Úroveň upozornění: kroky, bez kterých nejde nic dalšího, varují. */
    public function tone(): string
    {
        return match ($this) {
            self::RestartFailed, self::FetchFailed, self::LoadSnapshot, self::EnableConnector, self::ReloadSnapshot => 'warning',
            self::Done => 'success',
            default => 'info',
        };
    }
}
