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
    /**
     * Řádek s původem, jehož položka už není schválené „založit“ nebo ve
     * snímku chybí — a živý řádek položky, kterou zdroj vede v archivu
     * (D142; ten nese i změny hodnot).
     */
    case Archive = 'archive';
    /**
     * Archivovaný řádek s původem, jehož položka je znovu schválené
     * „založit“; u položky držené v archivu (D142) jen řádek v koši — vrací
     * se do archivu.
     */
    case Restore = 'restore';
    /** Schválené „založit“, které provést nejde — důvod nese položka plánu. */
    case Conflict = 'conflict';
    /** Řádek s původem odpovídá rozhodnutí. */
    case Unchanged = 'unchanged';
    /** Závislý řádek ze zdroje, ke kterému pod nadřazeným záznamem není řádek s původem (etapa 3b). */
    case ChildCreate = 'childCreate';
    /** Závislý řádek s původem se liší v hodnotách konektoru. */
    case ChildUpdate = 'childUpdate';
    /** Závislý řádek s původem, který zdroj už nedodává — nález, převod ho nemaže. */
    case ChildGone = 'childGone';
    /** Schválené „založit“, které konektor zablokoval — nález s jeho textem. */
    case Blocked = 'blocked';
    /** Schválené „založit“ s odkazem, který nejde vyřešit na záznam cíle — nález, řádek se nezapisuje (D103). */
    case Unresolved = 'unresolved';
    /** Závislý řádek ze zdroje s odkazem, který nejde vyřešit — nález, řádek se nezapisuje. */
    case ChildUnresolved = 'childUnresolved';
    /**
     * Schválené „zmapovat“, jehož cíl v cílové tabulce není (nebo není
     * jednoznačný) — nález, Převést ho nevyřeší; položku je třeba rozhodnout
     * znovu (#195 D151).
     */
    case TargetMissing = 'targetMissing';

    /**
     * Skupiny, které Převést zapisuje — v pořadí zápisu.
     *
     * @return list<self>
     */
    public static function operations(): array
    {
        return [self::Create, self::Update, self::Archive, self::Restore, self::ChildUpdate, self::ChildCreate];
    }

    /**
     * Nálezy plánu: Převést je nevyřeší a oblast s nimi není vyrovnaná.
     *
     * @return list<self>
     */
    public static function findings(): array
    {
        return [self::Conflict, self::ChildGone, self::Blocked, self::Unresolved, self::ChildUnresolved, self::TargetMissing];
    }

    /**
     * Skupiny závislých řádků.
     *
     * @return list<self>
     */
    public static function children(): array
    {
        return [self::ChildCreate, self::ChildUpdate, self::ChildGone, self::ChildUnresolved];
    }

    public function isChild(): bool
    {
        return in_array($this, self::children(), true);
    }
}
