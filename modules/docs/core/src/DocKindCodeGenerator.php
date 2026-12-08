<?php

declare(strict_types=1);

namespace Shipard\Module\Docs\Core;

use Dibi\Connection;
use Shipard\Core\Database\RecordCode;

/**
 * Kód druhu dokladu — přirozený klíč záznamu (#197 D7, U3). Kód se skládá
 * z názvu: bez diakritiky, malými písmeny, mezery a ostatní znaky jako
 * pomlčka (`Zálohy na energie` → `zalohy-na-energie`); obsazený kód dostane
 * příponu `-2`, `-3`, … Název bez použitelného znaku dá `kind`.
 *
 * Obsazený je i kód druhu v koši — unikátní index platí pro všechny řádky.
 * Jedno pravidlo pro formulář i `DocKindDocument`.
 */
final class DocKindCodeGenerator
{
    public const TABLE = 'docs_core_kinds';
    public const MAX_LENGTH = 40;

    private const DELETED = 90;
    /** Základ kódu druhu, jehož název nenese použitelný znak. */
    private const FALLBACK_BASE = 'kind';

    public function __construct(
        private readonly Connection $db,
    ) {}

    /**
     * Kód pro druh — nový (bez `id`) i existující bez kódu.
     *
     * @param array<string, mixed> $kind `name`, u existujícího druhu `id`
     */
    public function generate(array $kind): string
    {
        return self::compose((string) ($kind['name'] ?? ''), $this->takenKeys((int) ($kind['id'] ?? 0)));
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
     * Kdo kód už má — jiný druh než `$exceptId`, i v koši. Porovnává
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
     * Kódy všech ostatních druhů včetně koše.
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
