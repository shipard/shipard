<?php

declare(strict_types=1);

namespace Shipard\Module\Economy\Pos\Dataset;

use Shipard\Module\Economy\Pos\RegisterDocument;

/**
 * Obálka kasy v datové sadě (`shpd.dataset.posRegister.v1`, #224 U6) —
 * jediné místo, které ví, jak se pole obálky jmenují ve sloupcích tabulek
 * a jak se zapisuje stav. Čte ho export i nahrání.
 */
final class RegisterEnvelope
{
    public const string FORMAT = 'shpd.dataset.posRegister.v1';

    public const string CASH_DESKS_TABLE = 'economy_codebooks_cash_desks';
    public const string ITEMS_TABLE = 'economy_items';

    /**
     * Pole `register` → sloupec kasy. Pokladna (`cashDesk` — kód) a stav
     * (`state`) se překládají zvlášť.
     *
     * @var array<string, string>
     */
    public const array REGISTER_FIELDS = [
        'code'               => 'code',
        'name'               => 'name',
        'notice'             => 'notice',
        'sortOrder'          => 'sort_order',
        'payCash'            => 'pay_cash',
        'payCard'            => 'pay_card',
        'showPaymentButtons' => 'show_payment_buttons',
        'allowItemSearch'    => 'allow_item_search',
        'allowPriceChange'   => 'allow_price_change',
        'receiptPrint'       => 'receipt_print',
        'receiptWidth'       => 'receipt_width',
        'openDrawer'         => 'open_drawer',
    ];

    /**
     * Pole tlačítka → sloupec. Položka (`item` — kód) se překládá zvlášť.
     *
     * @var array<string, string>
     */
    public const array BUTTON_FIELDS = [
        'label' => 'label',
        'color' => 'color',
        'ask'   => 'ask',
    ];

    public const string STATE_DRAFT = 'draft';
    public const string STATE_CONFIRMED = 'confirmed';
    public const string STATE_ARCHIVED = 'archived';

    /** @var array<string, int> stav obálky → stav kasy */
    public const array STATES = [
        self::STATE_DRAFT     => RegisterDocument::STATE_DRAFT,
        self::STATE_CONFIRMED => RegisterDocument::STATE_CONFIRMED,
        self::STATE_ARCHIVED  => RegisterDocument::STATE_ARCHIVE,
    ];

    /**
     * Stav kasy slovem obálky. V opravě se přenáší jako V pořádku — kasa
     * v ní prodává dál a rozpracovanost úprav sada nenese.
     */
    public static function stateName(int $docState): string
    {
        return match ($docState) {
            RegisterDocument::STATE_CONFIRMED, RegisterDocument::STATE_EDIT => self::STATE_CONFIRMED,
            RegisterDocument::STATE_ARCHIVE => self::STATE_ARCHIVED,
            default => self::STATE_DRAFT,
        };
    }
}
