<?php

declare(strict_types=1);

namespace Shipard\Module\Economy\Pos\Dataset\E2e;

use Shipard\Core\Database\DataSourceConnection;
use Shipard\Module\Economy\Pos\Sale\SaleDocumentBuilder;

/**
 * Přečte ze zdroje dat {@see SalesSnapshot} pro ověření průchodu kasy. Jen
 * čte; bere **všechny** prodejky z kasy mimo koš a všechny prodeje kasy —
 * co mezi ně nepatří, je nález kontrol, ne věc čtečky.
 */
final class SalesSnapshotReader
{
    private const int STATE_TRASH = 90;

    public function __construct(private readonly DataSourceConnection $db) {}

    public function read(): SalesSnapshot
    {
        $receipts = [];
        foreach ($this->db->fetchAll(
            'SELECT [id], [doc_number], [docState], [accounting_state], [total_amount], [payment_method],'
            . ' [cash_desk], [payment_terminal], [partner_balance], [source_ref]'
            . ' FROM [docs_core_heads] WHERE [source_kind] = %s AND [docState] <> %i ORDER BY [id]',
            SaleDocumentBuilder::SOURCE_KIND,
            self::STATE_TRASH,
        ) as $row) {
            $receipts[(int) $row['id']] = [
                'id'              => (int) $row['id'],
                'number'          => (string) ($row['doc_number'] ?? ''),
                'docState'        => (int) $row['docState'],
                'accountingState' => (int) ($row['accounting_state'] ?? 0),
                'total'           => (float) $row['total_amount'],
                'method'          => (int) $row['payment_method'],
                'cashDesk'        => self::id($row['cash_desk'] ?? null),
                'terminal'        => self::id($row['payment_terminal'] ?? null),
                'balancePartner'  => self::id($row['partner_balance'] ?? null),
                'sourceRef'       => isset($row['source_ref']) ? (string) $row['source_ref'] : null,
            ];
        }

        $rows = [];
        $journal = [];
        if ($receipts !== []) {
            $ids = array_keys($receipts);
            foreach ($this->db->fetchAll(
                'SELECT r.[doc_head], i.[code], r.[quantity], r.[unit_price]'
                . ' FROM [docs_core_rows] r LEFT JOIN [economy_items] i ON i.[id] = r.[item]'
                . ' WHERE r.[doc_head] IN %in ORDER BY r.[doc_head], r.[order_pos], r.[id]',
                $ids,
            ) as $row) {
                $rows[(int) $row['doc_head']][] = [
                    'item'     => isset($row['code']) ? (string) $row['code'] : null,
                    'quantity' => (float) $row['quantity'],
                    'price'    => (float) $row['unit_price'],
                ];
            }
            foreach ($this->db->fetchAll(
                'SELECT [doc_head], COUNT(*) AS [n], SUM([is_error]) AS [errors], SUM([money_dr]) AS [dr], SUM([money_cr]) AS [cr]'
                . ' FROM [economy_accounting_journal] WHERE [doc_head] IN %in GROUP BY [doc_head]',
                $ids,
            ) as $row) {
                $journal[(int) $row['doc_head']] = [
                    'rows'   => (int) $row['n'],
                    'errors' => (int) $row['errors'],
                    'debit'  => (float) $row['dr'],
                    'credit' => (float) $row['cr'],
                ];
            }
        }

        $sales = [];
        foreach ($this->db->fetchAll(
            'SELECT s.[sale_uuid], g.[code], s.[state], s.[doc], s.[payment_method], s.[paid_amount]'
            . ' FROM [economy_pos_sales] s LEFT JOIN [economy_pos_registers] g ON g.[id] = s.[register] ORDER BY s.[id]',
        ) as $row) {
            $sales[] = [
                'uuid'     => (string) $row['sale_uuid'],
                'register' => isset($row['code']) ? (string) $row['code'] : null,
                'state'    => (string) $row['state'],
                'doc'      => self::id($row['doc'] ?? null),
                'method'   => isset($row['payment_method']) ? (string) $row['payment_method'] : null,
                'paid'     => isset($row['paid_amount']) ? (float) $row['paid_amount'] : null,
            ];
        }

        $registers = [];
        foreach ($this->db->fetchAll('SELECT [code], [cash_desk] FROM [economy_pos_registers] WHERE [code] IS NOT NULL') as $row) {
            $registers[(string) $row['code']] = (int) $row['cash_desk'];
        }
        $terminals = [];
        foreach ($this->db->fetchAll('SELECT [id], [partner] FROM [economy_codebooks_payment_terminals]') as $row) {
            $terminals[(int) $row['id']] = self::id($row['partner'] ?? null);
        }

        return new SalesSnapshot($receipts, $rows, $journal, $sales, $registers, $terminals);
    }

    private static function id(mixed $value): ?int
    {
        return $value !== null && (int) $value > 0 ? (int) $value : null;
    }
}
