<?php

declare(strict_types=1);

namespace Shipard\Module\Economy\Pos\Sale;

/**
 * Stav prodeje kasy (#222 U13) — sloupec `economy_pos_sales.state`,
 * číselník `economy.pos.saleStates`.
 */
final class SaleState
{
    /** Rozpracovaný — jde ukládat a zrušit. */
    public const string OPEN = 'open';

    /** Dokončený úhradou — nese prodejku; uložit, zrušit ani smazat úklidem nejde. */
    public const string DONE = 'done';

    public const string CFG_ITEM = 'economy.pos.saleStates';
}
