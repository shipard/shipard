<?php

declare(strict_types=1);

namespace Shipard\Module\Economy\Items;

use Dibi\Connection;
use Shipard\Core\Database\RecordCode;

/**
 * Kód daňové skupiny — přirozený klíč záznamu (#223):
 *
 * - **základní skupina** (`system_code` není prázdný) má kód pevný, rovný
 *   systémovému kódu (`standard`, `reduced`, …),
 * - **vlastní skupina** dostane kód z názvu: bez diakritiky, malými
 *   písmeny, ostatní znaky jako pomlčka (`knihy`); obsazený kód dostane
 *   příponu `-2`, `-3`, … Název bez použitelného znaku dá `group`.
 *
 * Obsazený je i kód skupiny v koši — unikátní index platí pro všechny
 * řádky — a systémový kód kterékoli jiné skupiny. Jedno pravidlo pro
 * formulář i `VatGroupDocument` (vzor `ItemKindCodeGenerator`).
 */
final class VatGroupCodeGenerator
{
    public const TABLE = 'economy_items_vat_groups';
    public const MAX_LENGTH = 25;

    private const DELETED = 90;
    /** Základ kódu skupiny, jejíž název nenese použitelný znak. */
    private const FALLBACK_BASE = 'group';

    public function __construct(
        private readonly Connection $db,
    ) {}

    /**
     * Kód pro skupinu — novou (bez `id`) i existující bez kódu.
     *
     * @param array<string, mixed> $group `name`, `system_code`, u existující skupiny `id`
     */
    public function generate(array $group): string
    {
        $systemCode = self::systemCode($group);
        if ($systemCode !== null) {
            return $systemCode;
        }
        return self::compose((string) ($group['name'] ?? ''), $this->takenKeys((int) ($group['id'] ?? 0)));
    }

    /** Systémový kód skupiny; `null` = skupina není základní. */
    public static function systemCode(array $group): ?string
    {
        $systemCode = trim((string) ($group['system_code'] ?? ''));
        return $systemCode === '' ? null : $systemCode;
    }

    /**
     * Čisté pravidlo kódu vlastní skupiny.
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
     * Kdo kód už má — jiná skupina než `$exceptId`, i v koši. Porovnává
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
     * Základní skupina, které kód patří jako její systémový kód — jiná
     * skupina než `$exceptId`.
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
     * Kódy a systémové kódy všech ostatních skupin včetně koše.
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
