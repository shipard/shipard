<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Ui\Page;

use Shipard\Core\Feed\FeedTexts;
use Shipard\Module\Imports\Core\Areas\EntryNoun;
use Shipard\Module\Imports\Core\Ui\AreaTelling;

/**
 * Jak rady a Další krok stránky Převod dat pojmenují, co se v oblasti
 * rozhoduje (#225 D21): jménem z plánu oblasti (`entryNoun` — „14 účtů“),
 * bez něj obecně („14 hodnot“). Jediné místo — „položky mapy“ texty rad
 * neříkají.
 */
final class EntryNouns
{
    public static function of(FeedTexts $texts, AreaTelling $telling, ?EntryNoun $noun, int $count): string
    {
        return $noun?->withCount($count, $telling->language())
            ?? $texts->t('entries.noun', '{count, plural, one {# value} other {# values}}', ['count' => $count]);
    }
}
