<?php

declare(strict_types=1);

namespace Shipard\Module\Economy\Pos;

use Dibi\Connection;
use Shipard\Core\Database\RecordCode;

/**
 * Kód kasy — přirozený klíč záznamu (#224 U1). Kód se skládá z názvu: bez
 * diakritiky, malými písmeny, mezery a ostatní znaky jako pomlčka
 * (`Hlavní kasa` → `hlavni-kasa`); obsazený kód dostane příponu `-2`,
 * `-3`, … Název bez použitelného znaku dá `register`.
 *
 * Obsazený je i kód kasy v koši — unikátní index platí pro všechny řádky.
 * Jedno pravidlo pro formulář, `RegisterDocument` i doplnění kódu starým
 * kasám ({@see RegisterCodeBackfill}).
 */
final class RegisterCodeGenerator
{
    public const TABLE = RegisterDocument::TABLE;
    public const MAX_LENGTH = 40;

    private const DELETED = 90;
    /** Základ kódu kasy, jejíž název nenese použitelný znak. */
    private const FALLBACK_BASE = 'register';

    public function __construct(
        private readonly Connection $db,
    ) {}

    /**
     * Kód pro kasu — novou (bez `id`) i existující bez kódu.
     *
     * @param array<string, mixed> $register `name`, u existující kasy `id`
     * @param array<string, true> $alsoTaken kódy obsazené nad rámec toho,
     *        co je vidět v databázi (souběžný zápis, {@see RecordCode::key()})
     */
    public function generate(array $register, array $alsoTaken = []): string
    {
        return self::compose(
            (string) ($register['name'] ?? ''),
            $this->takenKeys((int) ($register['id'] ?? 0)) + $alsoTaken,
        );
    }

    /**
     * Čisté pravidlo kódu.
     *
     * @param array<string, true> $taken obsazené kódy ({@see RecordCode::key()})
     */
    public static function compose(string $name, array $taken): string
    {
        $slug = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower(RecordCode::asciiFold($name))), '-');
        $base = RecordCode::base($slug);
        if ($base === '') {
            $base = self::FALLBACK_BASE;
        }
        return RecordCode::unique($base, $taken, self::MAX_LENGTH);
    }

    /**
     * Kdo kód už má — jiná kasa než `$exceptId`, i v koši. Porovnává
     * databáze (kolace sloupce nerozlišuje velikost písmen).
     *
     * @return array{id: int, name: string, deleted: bool}|null
     */
    public function holder(string $code, int $exceptId = 0): ?array
    {
        $row = $this->db->fetch(
            'SELECT [id], [name], [docState] FROM %n WHERE [code] = %s AND [id] <> %i ORDER BY [id] LIMIT 1',
            self::TABLE,
            $code,
            $exceptId,
        );
        if ($row === null) {
            return null;
        }
        return [
            'id'      => (int) $row['id'],
            'name'    => (string) ($row['name'] ?? ''),
            'deleted' => (int) ($row['docState'] ?? 0) === self::DELETED,
        ];
    }

    /**
     * Kódy všech ostatních kas včetně koše.
     *
     * @return array<string, true>
     */
    private function takenKeys(int $exceptId): array
    {
        $taken = [];
        $rows = $this->db->fetchAll(
            "SELECT [code] FROM %n WHERE [code] IS NOT NULL AND [code] <> '' AND [id] <> %i",
            self::TABLE,
            $exceptId,
        );
        foreach ($rows as $row) {
            $taken[RecordCode::key((string) $row['code'])] = true;
        }
        return $taken;
    }
}
