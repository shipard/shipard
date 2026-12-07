<?php

declare(strict_types=1);

namespace Shipard\Module\Core\Units;

use Dibi\Connection;
use Shipard\Core\Database\RecordCode;

/**
 * Kód jednotky — přirozený klíč záznamu (#185 D138):
 *
 * - **systémová jednotka** (`system_code` není prázdný) má kód pevný, rovný
 *   systémovému kódu (`pcs`, `hr`, `kg`),
 * - **ostatní jednotky** dostanou kód ze zkratky (prázdná → název): bez
 *   diakritiky, malými písmeny, tečka a podtržítko zůstávají, ostatní znaky
 *   jako pomlčka (`bm`, `os-hod`, `m2`); obsazený kód dostane příponu `-2`,
 *   `-3`, … Zkratka ani název bez použitelného znaku dají `unit`.
 *
 * Obsazený je i kód jednotky v koši — unikátní index platí pro všechny
 * řádky — a systémový kód kterékoli jiné jednotky: systémová jednotka,
 * která kód ještě nemá, o něj nesmí přijít. Jedno pravidlo pro formulář,
 * `UnitDocument` i doplnění existujících jednotek při `ds-upgrade`.
 */
final class UnitCodeGenerator
{
    public const TABLE = 'core_units';
    public const MAX_LENGTH = 25;

    private const DELETED = 90;
    /** Základ kódu jednotky, jejíž zkratka ani název nenesou použitelný znak. */
    private const FALLBACK_BASE = 'unit';

    public function __construct(
        private readonly Connection $db,
    ) {}

    /**
     * Kód pro jednotku — novou (bez `id`) i existující bez kódu.
     *
     * @param array<string, mixed> $unit `shortcut`, `name`, `system_code`, u existující jednotky `id`
     * @param array<string, true> $alsoTaken kódy obsazené nad rámec toho,
     *        co je vidět v databázi (souběžný zápis, {@see RecordCode::key()})
     */
    public function generate(array $unit, array $alsoTaken = []): string
    {
        $systemCode = self::systemCode($unit);
        if ($systemCode !== null) {
            return $systemCode;
        }
        return self::compose(
            (string) ($unit['shortcut'] ?? ''),
            (string) ($unit['name'] ?? ''),
            $this->takenKeys((int) ($unit['id'] ?? 0)) + $alsoTaken,
        );
    }

    /** Systémový kód jednotky; `null` = jednotka není systémová. */
    public static function systemCode(array $unit): ?string
    {
        $systemCode = trim((string) ($unit['system_code'] ?? ''));
        return $systemCode === '' ? null : $systemCode;
    }

    /**
     * Čisté pravidlo kódu jednotky, která není systémová.
     *
     * @param array<string, true> $taken obsazené kódy ({@see RecordCode::key()})
     */
    public static function compose(string $shortcut, string $name, array $taken): string
    {
        $base = self::slug($shortcut);
        if ($base === '') {
            $base = self::slug($name);
        }
        if ($base === '') {
            $base = self::FALLBACK_BASE;
        }
        return RecordCode::unique($base, $taken, self::MAX_LENGTH);
    }

    /**
     * Kdo kód už má — jiná jednotka než `$exceptId`, i v koši. Porovnává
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
     * Systémová jednotka, které kód patří jako její systémový kód — jiná
     * jednotka než `$exceptId`. Kód si taková jednotka ponese, i když ho
     * zatím nemá.
     *
     * @return array{id: int, name: string}|null
     */
    public function systemHolder(string $code, int $exceptId = 0): ?array
    {
        $row = $this->db->fetch(
            'SELECT [id], [name] FROM %n WHERE [system_code] = %s AND [id] <> %i ORDER BY [id] LIMIT 1',
            self::TABLE,
            $code,
            $exceptId,
        );
        return $row === null ? null : ['id' => (int) $row['id'], 'name' => (string) ($row['name'] ?? '')];
    }

    /**
     * Základ kódu z textu: bez diakritiky, malými písmeny, cokoli mimo
     * písmena, číslice, tečku a podtržítko jako pomlčka; oddělovače na
     * okrajích pryč (`ks.` → `ks`).
     */
    private static function slug(string $text): string
    {
        $slug = (string) preg_replace('/[^a-z0-9._]+/', '-', strtolower(RecordCode::asciiFold($text)));
        return RecordCode::base(trim($slug, '-._'));
    }

    /**
     * Kódy a systémové kódy všech ostatních jednotek včetně koše.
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
        $rows = $this->db->fetchAll(
            "SELECT [system_code] FROM %n WHERE [system_code] IS NOT NULL AND [system_code] <> '' AND [id] <> %i",
            self::TABLE,
            $exceptId,
        );
        foreach ($rows as $row) {
            $taken[RecordCode::key((string) $row['system_code'])] = true;
        }
        return $taken;
    }
}
