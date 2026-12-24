<?php

declare(strict_types=1);

namespace Shipard\Module\Core\Exchange\Resolve;

use Dibi\Connection;

/**
 * Kód daňové skupiny položky z výměnného formátu (`vatGroup`, #223 U29) →
 * `economy_items_vat_groups.id`.
 *
 * Hledá se nejdřív podle kódu skupiny `code` (přirozený klíč tabulky), pak
 * podle systémového kódu základní skupiny `system_code` — `"reduced"` tak
 * najde sníženou sazbu v každém zdroji dat. Skupina v koši se nepočítá,
 * archivovaná platí (U30, stejně jako `ItemDocument`). Nenalezeno = `null`;
 * co s tím, říká volající (položka: chyba `vat_group_not_found`).
 *
 * Nezaměňovat s `Economy\Items\VatGroupResolver`, který ze skupiny k zemi
 * a datu dává kód DPH.
 *
 * Mezipaměť na běh — import sady opakuje tutéž skupinu u desítek položek.
 */
class VatGroupCodeResolver
{
    private const TRASH = 90;

    /** @var array<string, ?int> */
    private array $cache = [];

    public function __construct(
        private readonly Connection $db,
    ) {}

    public function resolve(string $code): ?int
    {
        if ($code === '') {
            return null;
        }
        if (array_key_exists($code, $this->cache)) {
            return $this->cache[$code];
        }

        // Shoda kódu má přednost před shodou systémového kódu; oba sloupce
        // jsou unikátní, takže každá větev dá nejvýš jeden řádek.
        $row = $this->db->fetch(
            'SELECT [id] FROM [economy_items_vat_groups]
             WHERE ([code] = %s OR [system_code] = %s) AND [docState] <> %i
             ORDER BY [code] = %s DESC, [id] LIMIT 1',
            $code,
            $code,
            self::TRASH,
            $code,
        );

        return $this->cache[$code] = ($row !== null ? (int) $row['id'] : null);
    }
}
