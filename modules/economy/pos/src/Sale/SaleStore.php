<?php

declare(strict_types=1);

namespace Shipard\Module\Economy\Pos\Sale;

use Dibi\UniqueConstraintViolationException;
use Shipard\Core\Database\DataSourceConnection;

/**
 * Jediný zápis do `economy_pos_sales` (#222 U13–U15, U18, U21).
 *
 * Souběh dvou oken řeší databáze, ne zámek v PHP: první uložení hlídá
 * unikátní UUID, další uložení je **jeden podmíněný `UPDATE`** s revizí,
 * ze které okno vychází. Kdo prohrál, pozná to z návratové hodnoty a stav
 * si přečte znovu. Čas jde parametrem (#179 D4).
 *
 * Dokončení prodeje úhradou ({@see complete()}, U33) je stejný podmíněný
 * zápis; volá se uvnitř transakce, ve které vznikla prodejka, nad řádkem
 * zamčeným přes {@see findForUpdate()}.
 */
class SaleStore
{
    public const string TABLE = 'economy_pos_sales';

    public function __construct(private readonly ?DataSourceConnection $db = null) {}

    private const string SELECT = 'SELECT s.[sale_uuid], s.[register], s.[state], s.[sale_rows], s.[revision], s.[total],'
        . ' s.[doc], s.[payment_method], s.[paid_amount], s.[completed_at], h.[doc_number]'
        . ' FROM %n s LEFT JOIN [docs_core_heads] h ON h.[id] = s.[doc] WHERE s.[sale_uuid] = %s';

    public function find(string $uuid): ?StoredSale
    {
        $row = $this->db?->fetchRow(self::SELECT, self::TABLE, $uuid);
        return $row !== null ? StoredSale::fromRow($row) : null;
    }

    /**
     * Prodej se zámkem řádku — jen uvnitř transakce úhrady (U33). Souběžné
     * uložení téhož prodeje počká na její konec a pak najde prodej dokončený.
     */
    public function findForUpdate(string $uuid): ?StoredSale
    {
        $row = $this->db?->fetchRow(self::SELECT . ' FOR UPDATE', self::TABLE, $uuid);
        return $row !== null ? StoredSale::fromRow($row) : null;
    }

    /**
     * Dokončení prodeje úhradou: jen rozpracovaný prodej v revizi, kterou
     * úhrada viděla. `false` = prodej mezitím někdo změnil nebo dokončil.
     */
    public function complete(string $uuid, int $revision, int $docId, string $method, float $paidAmount, \DateTimeImmutable $now): bool
    {
        if ($this->db === null) {
            return false;
        }
        $this->db->execute(
            'UPDATE %n SET [state] = %s, [doc] = %i, [payment_method] = %s, [paid_amount] = %f,'
            . ' [completed_at] = %dt, [updated_at] = %dt'
            . ' WHERE [sale_uuid] = %s AND [revision] = %i AND [state] = %s',
            self::TABLE,
            SaleState::DONE,
            $docId,
            $method,
            $paidAmount,
            $now,
            $now,
            $uuid,
            $revision,
            SaleState::OPEN,
        );
        return $this->db->getAffectedRows() === 1;
    }

    /**
     * První uložení prodeje. `false` = prodej s tímto UUID mezitím založilo
     * jiné okno.
     *
     * @param list<array<string, mixed>> $rows
     */
    public function insert(string $uuid, int $register, ?int $userId, array $rows, float $total, \DateTimeImmutable $now): bool
    {
        try {
            $this->db?->insertRow(self::TABLE, [
                'sale_uuid'  => $uuid,
                'register'   => $register,
                'created_by' => $userId,
                'state'      => SaleState::OPEN,
                'sale_rows'  => self::encode($rows),
                'revision'   => 1,
                'total'      => $total,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        } catch (UniqueConstraintViolationException) {
            return false;
        }
        return true;
    }

    /**
     * Další uložení: zapíše jen nad revizí, ze které okno vychází, a jen
     * rozpracovaný prodej. `false` = na serveru je jiná revize, prodej je
     * dokončený nebo zmizel.
     *
     * @param list<array<string, mixed>> $rows
     */
    public function update(string $uuid, int $baseRevision, array $rows, float $total, \DateTimeImmutable $now): bool
    {
        if ($this->db === null) {
            return false;
        }
        $this->db->execute(
            'UPDATE %n SET [sale_rows] = %s, [total] = %f, [revision] = %i, [updated_at] = %dt'
            . ' WHERE [sale_uuid] = %s AND [revision] = %i AND [state] = %s',
            self::TABLE,
            self::encode($rows),
            $total,
            $baseRevision + 1,
            $now,
            $uuid,
            $baseRevision,
            SaleState::OPEN,
        );
        return $this->db->getAffectedRows() === 1;
    }

    /** Zrušení rozpracovaného prodeje (U21). `false` = nic rozpracovaného s tímto UUID není. */
    public function delete(string $uuid): bool
    {
        if ($this->db === null) {
            return false;
        }
        $this->db->execute('DELETE FROM %n WHERE [sale_uuid] = %s AND [state] = %s', self::TABLE, $uuid, SaleState::OPEN);
        return $this->db->getAffectedRows() === 1;
    }

    /** Úklid (U18): rozpracované prodeje beze změny od daného okamžiku. Na dokončené nesahá (U43). */
    public function prune(\DateTimeImmutable $olderThan): int
    {
        if ($this->db === null) {
            return 0;
        }
        $this->db->execute(
            'DELETE FROM %n WHERE [state] = %s AND [updated_at] < %dt',
            self::TABLE,
            SaleState::OPEN,
            $olderThan,
        );
        return $this->db->getAffectedRows();
    }

    /** @param list<array<string, mixed>> $rows */
    private static function encode(array $rows): string
    {
        // Sloupec JSON chce řetězec — pole by Dibi rozepsalo do SQL.
        return json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }
}
