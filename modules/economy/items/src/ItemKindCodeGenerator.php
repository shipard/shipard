<?php

declare(strict_types=1);

namespace Shipard\Module\Economy\Items;

use Dibi\Connection;
use Shipard\Core\Database\RecordCode;

/**
 * Kód druhu položky — přirozený klíč záznamu (#185 D105):
 *
 * - **systémový druh** (`system_code` není prázdný) má kód pevný, rovný
 *   systémovému kódu (`service`, `stock`, `accounting`, `other`),
 * - **ostatní druhy** dostanou kód z názvu: bez diakritiky, malými
 *   písmeny, mezery a ostatní znaky jako pomlčka (`konzultace-it`);
 *   obsazený kód dostane příponu `-2`, `-3`, … Název bez použitelného znaku
 *   dá `kind`.
 *
 * Obsazený je i kód druhu v koši — unikátní index platí pro všechny řádky —
 * a systémový kód kteréhokoli jiného druhu: systémový druh, který kód ještě
 * nemá, o něj nesmí přijít. Jedno pravidlo pro formulář,
 * `ItemKindDocument` i doplnění existujících druhů při `ds-upgrade`.
 */
final class ItemKindCodeGenerator
{
    public const TABLE = 'economy_items_kinds';
    public const MAX_LENGTH = 25;

    private const DELETED = 90;
    /** Základ kódu druhu, jehož název nenese použitelný znak. */
    private const FALLBACK_BASE = 'kind';

    public function __construct(
        private readonly Connection $db,
    ) {}

    /**
     * Kód pro druh — nový (bez `id`) i existující bez kódu.
     *
     * @param array<string, mixed> $kind `name`, `system_code`, u existujícího druhu `id`
     * @param array<string, true> $alsoTaken kódy obsazené nad rámec toho,
     *        co je vidět v databázi (souběžný zápis, {@see RecordCode::key()})
     */
    public function generate(array $kind, array $alsoTaken = []): string
    {
        $systemCode = self::systemCode($kind);
        if ($systemCode !== null) {
            return $systemCode;
        }
        return self::compose((string) ($kind['name'] ?? ''), $this->takenKeys((int) ($kind['id'] ?? 0)) + $alsoTaken);
    }

    /** Systémový kód druhu; `null` = druh není systémový. */
    public static function systemCode(array $kind): ?string
    {
        $systemCode = trim((string) ($kind['system_code'] ?? ''));
        return $systemCode === '' ? null : $systemCode;
    }

    /**
     * Čisté pravidlo kódu druhu, který není systémový.
     *
     * @param array<string, true> $taken obsazené kódy ({@see RecordCode::key()})
     */
    public static function compose(string $name, array $taken): string
    {
        $slug = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower(self::asciiFold($name))), '-');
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
     * Systémový druh, kterému kód patří jako jeho systémový kód — jiný druh
     * než `$exceptId`. Kód si takový druh ponese, i když ho zatím nemá.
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
     * Kódy a systémové kódy všech ostatních druhů včetně koše.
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

    /**
     * Název bez diakritiky. Znaménka odstraní rozklad Unicode — nezávisle
     * na locale procesu; `iconv` pak přepíše zbylá písmena mimo ASCII
     * (`ß`, `ø`) a co přepsat nejde, zahodí.
     */
    private static function asciiFold(string $text): string
    {
        $decomposed = \Normalizer::normalize($text, \Normalizer::FORM_D);
        if (is_string($decomposed)) {
            $text = (string) preg_replace('/\p{Mn}+/u', '', $decomposed);
        }
        $folded = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $text);
        return is_string($folded) ? $folded : $text;
    }
}
