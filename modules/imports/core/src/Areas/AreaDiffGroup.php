<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas;

/**
 * Skupiny plánu převodu oblasti (#185 D68, D72, task U4) — co by Převést
 * udělalo s položkou mapy nebo s řádkem cílové tabulky.
 */
enum AreaDiffGroup: string
{
    /** Položka ve snímku bez schváleného rozhodnutí. */
    case ToDecide = 'toDecide';
    /** Schválené „založit“ bez řádku s původem. */
    case Create = 'create';
    /** Řádek s původem se liší v hodnotách konektoru. */
    case Update = 'update';
    /** Řádek s původem, jehož položka už není schválené „založit“ nebo ve snímku chybí. */
    case Archive = 'archive';
    /** Archivovaný řádek s původem, jehož položka je znovu schválené „založit“. */
    case Restore = 'restore';
    /** Schválené „založit“, které provést nejde — důvod nese položka plánu. */
    case Conflict = 'conflict';
    /** Řádek s původem odpovídá rozhodnutí. */
    case Unchanged = 'unchanged';

    /** Skupiny, které Převést zapisuje. */
    public static function operations(): array
    {
        return [self::Create, self::Update, self::Archive, self::Restore];
    }
}
