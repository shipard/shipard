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
 */
class SaleStore
{
    public const string TABLE = 'economy_pos_sales';

    public function __construct(private readonly ?DataSourceConnection $db = null) {}

    public function find(string $uuid): ?StoredSale
    {
        $row = $this->db?->fetchRow(
            'SELECT [sale_uuid], [register], [state], [sale_rows], [revision], [total] FROM %n WHERE [sale_uuid] = %s',
            self::TABLE,
            $uuid,
        );
        return $row !== null ? StoredSale::fromRow($row) : null;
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

    /** Úklid (U18): rozpracované prodeje beze změny od daného okamžiku. Na dokončené nesahá. */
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
