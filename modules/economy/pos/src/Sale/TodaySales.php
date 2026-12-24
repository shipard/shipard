<?php

declare(strict_types=1);

namespace Shipard\Module\Economy\Pos\Sale;

use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\MiniApp\MiniAppInputException;
use Shipard\Module\Economy\Pos\Texts;

/**
 * Dnešní prodeje kasy (#222 U42) — dokončené prodeje **této kasy** za
 * dnešek zdroje dat i s tím, co je dnes s jejich prodejkou (V pořádku,
 * stornovaná, v koši). Součty dne tu nejsou — to bude uzávěrka.
 *
 * Jeden dotaz nad dokončenými prodeji (index `idx_register_done`) se
 * stavem dokladu. Hranice dne jdou parametrem z času volajícího — v SQL
 * není funkce času (docs/time-zone.md).
 */
class TodaySales
{
    /** Nejvíc prodejů v odpovědi; víc jich kasa za den ukáže až v uzávěrce. */
    public const int LIMIT = 500;

    public const string RECEIPT_OK = 'ok';
    public const string RECEIPT_CANCELLED = 'cancelled';
    public const string RECEIPT_DELETED = 'deleted';
    /** Prodejka je rozpracovaná (Koncept, V opravě) — někdo ji v Shipardu upravuje. */
    public const string RECEIPT_EDITED = 'edited';
    /** Doklad už neexistuje. */
    public const string RECEIPT_MISSING = 'missing';

    private const int DOC_STATE_OK = 40;
    private const int DOC_STATE_CANCELLED = 30;
    private const int DOC_STATE_DELETED = 90;

    public function __construct(
        private readonly ?DataSourceConnection $db,
        private readonly Registers $registers,
        private readonly Texts $texts,
    ) {}

    /**
     * @return array{date: string, sales: list<array<string, mixed>>, more: bool}
     */
    public function of(int $registerId, \DateTimeImmutable $now): array
    {
        if ($this->registers->sellable($registerId) === null) {
            throw MiniAppInputException::field('register', 'register_unavailable', $this->texts->t(
                'sale.registerUnavailable',
                'This register cannot be used for selling right now.',
            ));
        }

        [$from, $to] = self::dayBounds($now);
        $rows = $this->rows($registerId, $from, $to, self::LIMIT + 1);

        return [
            'date'  => $now->format('Y-m-d'),
            'sales' => array_map(self::item(...), array_slice($rows, 0, self::LIMIT)),
            'more'  => count($rows) > self::LIMIT,
        ];
    }

    /**
     * Dnešek zdroje dat jako polootevřený interval `[00:00, zítra 00:00)`.
     *
     * @return array{0: string, 1: string}
     */
    public static function dayBounds(\DateTimeImmutable $now): array
    {
        $day = $now->setTime(0, 0);

        return [$day->format('Y-m-d H:i:s'), $day->modify('+1 day')->format('Y-m-d H:i:s')];
    }

    /**
     * Řádek dotazu → prodej pro obrazovku.
     *
     * @param array<string, mixed> $row
     * @return array{uuid: string, completedAt: ?string, docId: ?int, docNumber: ?string, amount: float, method: ?string, receipt: string}
     */
    public static function item(array $row): array
    {
        $exists = ($row['head_id'] ?? null) !== null;

        return [
            'uuid'        => (string) $row['sale_uuid'],
            'completedAt' => StoredSale::dateTime($row['completed_at'] ?? null),
            // Doklad, který už neexistuje, nejde otevřít ani vytisknout.
            'docId'       => $exists ? (int) $row['head_id'] : null,
            'docNumber'   => $exists && ($row['doc_number'] ?? '') !== '' ? (string) $row['doc_number'] : null,
            'amount'      => round((float) ($row['paid_amount'] ?? 0), 2),
            'method'      => ($row['payment_method'] ?? null) === null ? null : (string) $row['payment_method'],
            'receipt'     => self::receiptState($exists ? (int) $row['docState'] : null),
        ];
    }

    /** Co je dnes s prodejkou — podle stavu dokladu, `null` = doklad není. */
    public static function receiptState(?int $docState): string
    {
        return match ($docState) {
            null                      => self::RECEIPT_MISSING,
            self::DOC_STATE_OK        => self::RECEIPT_OK,
            self::DOC_STATE_CANCELLED => self::RECEIPT_CANCELLED,
            self::DOC_STATE_DELETED   => self::RECEIPT_DELETED,
            default                   => self::RECEIPT_EDITED,
        };
    }

    /**
     * @return list<array<string, mixed>>
     */
    protected function rows(int $registerId, string $from, string $to, int $limit): array
    {
        return $this->db?->fetchAll(
            'SELECT s.[sale_uuid], s.[payment_method], s.[paid_amount], s.[completed_at],'
            . ' h.[id] AS [head_id], h.[doc_number], h.[docState]'
            . ' FROM %n s LEFT JOIN [docs_core_heads] h ON h.[id] = s.[doc]'
            . ' WHERE s.[register] = %i AND s.[state] = %s AND s.[completed_at] >= %s AND s.[completed_at] < %s'
            . ' ORDER BY s.[completed_at] DESC, s.[id] DESC LIMIT %i',
            SaleStore::TABLE,
            $registerId,
            SaleState::DONE,
            $from,
            $to,
            $limit,
        ) ?? [];
    }
}
