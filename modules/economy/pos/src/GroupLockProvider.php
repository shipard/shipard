<?php

declare(strict_types=1);

namespace Shipard\Module\Economy\Pos;

use Shipard\Core\Document\AbstractParentStateLockProvider;

/**
 * Zámek skupiny tlačítek podle stavu kasy (`documentLockProviders` nad
 * `economy_pos_groups`, #222 U8): skupiny vlastní stavy nemají a mění se
 * jen u kasy v Konceptu a V opravě. Kasa V pořádku, v archivu a v koši je
 * celá jen ke čtení — uložení, smazání i přesun skupiny jádro odmítne.
 */
class GroupLockProvider extends AbstractParentStateLockProvider
{
    public const string SOURCE = 'pos_register_state';

    /** tableId `economy_pos_registers` */
    public const int SUBJECT_TABLE_ID = 501;

    protected function parentTable(): string
    {
        return RegisterDocument::TABLE;
    }

    protected function parentColumn(): string
    {
        return GroupDocument::REGISTER_COLUMN;
    }

    protected function docStatesCfgItem(): string
    {
        return RegisterDocument::DOC_STATES_CFG_ITEM;
    }

    protected function subjectTableId(): int
    {
        return self::SUBJECT_TABLE_ID;
    }

    protected function source(): string
    {
        return self::SOURCE;
    }

    protected function lockTitle(string $label): string
    {
        return "Kasa {$label} je jen ke čtení — skupiny a tlačítka uprav přes V opravě.";
    }

    protected function lockMessage(string $stateName): string
    {
        return "Skupiny a tlačítka se řídí stavem kasy ({$stateName}): dej kasu V opravě, uprav je"
            . ' a vrať ji V pořádku. Prodej na kase V opravě běží dál.';
    }
}
