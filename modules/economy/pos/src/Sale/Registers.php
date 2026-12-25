<?php

declare(strict_types=1);

namespace Shipard\Module\Economy\Pos\Sale;

use Shipard\Core\Database\DataSourceConnection;
use Shipard\Module\Economy\Pos\ButtonDocument;
use Shipard\Module\Economy\Pos\GroupDocument;
use Shipard\Module\Economy\Pos\RegisterDocument;

/**
 * Čtení kas pro prodej (#222 U8, U24): kasa prodává **V pořádku
 * i V opravě** — úprava tlačítek provoz nezastaví. Kasa v Konceptu, archivu
 * a koši se neotevře.
 */
class Registers
{
    public function __construct(private readonly ?DataSourceConnection $db = null) {}

    /**
     * Kasa, na které jde prodávat, nebo `null`.
     *
     * @return array<string, mixed>|null
     */
    public function sellable(int $id): ?array
    {
        return $this->db?->fetchRow(
            'SELECT r.[id], r.[name], r.[cash_desk], r.[pay_cash], r.[pay_card], r.[show_payment_buttons],'
            . ' r.[allow_item_search], r.[allow_price_change], r.[receipt_print], r.[receipt_width], r.[open_drawer], r.[docState]'
            . ' FROM %n r WHERE r.[id] = %i AND r.[docState] IN %in',
            RegisterDocument::TABLE,
            $id,
            RegisterDocument::SELLING_STATES,
        );
    }

    /**
     * Kasy, na kterých jde prodávat, v pořadí seznamu.
     *
     * @return list<array<string, mixed>>
     */
    public function sellableList(): array
    {
        return $this->db?->fetchAll(
            'SELECT r.[id], r.[name], r.[cash_desk], d.[name] AS cash_desk_name'
            . ' FROM %n r LEFT JOIN [economy_codebooks_cash_desks] d ON d.[id] = r.[cash_desk]'
            . ' WHERE r.[docState] IN %in ORDER BY r.[sort_order], r.[name], r.[id]',
            RegisterDocument::TABLE,
            RegisterDocument::SELLING_STATES,
        ) ?? [];
    }

    /**
     * Skupiny kasy v pořadí záložek.
     *
     * @return list<array<string, mixed>>
     */
    public function groups(int $registerId): array
    {
        return $this->db?->fetchAll(
            'SELECT [id], [name] FROM %n WHERE [register] = %i ORDER BY [order_pos], [id]',
            GroupDocument::TABLE,
            $registerId,
        ) ?? [];
    }

    /**
     * Tlačítka kasy v pořadí skupin a tlačítek.
     *
     * @return list<array<string, mixed>>
     */
    public function buttons(int $registerId): array
    {
        return $this->db?->fetchAll(
            'SELECT b.[id], b.[button_group], b.[item], b.[label], b.[color], b.[ask]'
            . ' FROM %n b JOIN %n g ON g.[id] = b.[button_group]'
            . ' WHERE g.[register] = %i ORDER BY g.[order_pos], g.[id], b.[order_pos], b.[id]',
            ButtonDocument::TABLE,
            GroupDocument::TABLE,
            $registerId,
        ) ?? [];
    }
}
