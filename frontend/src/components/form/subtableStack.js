/**
 * Řádek sub-tabulky na dvou linkách (#209 D174, U6) — čisté funkce.
 *
 * Úzká sub-tabulka se sloupcem názvu řádku (`title_column` z odpovědi
 * serveru) vypíše název na vlastní linku nad ostatními sloupci:
 *
 *   horní linka:  první sloupec · název přes ostatní sloupce · akce
 *   dolní linka:  (prázdno)     · ostatní sloupce v původním pořadí
 *
 * Bez DOM a bez Svelte — komponenta `FormSubTable.svelte` jen kreslí,
 * co tyto funkce vrátí.
 */

/**
 * Rozdělení sloupců pro dvě linky.
 *
 * `null` = tabulka zůstává na jedné lince: server sloupec názvu neposlal,
 * sloupec mezi sloupci není, je první (nebylo by co dát před něj), nebo
 * by na dolní linku nezbyl žádný sloupec.
 *
 * @template {{id: string}} C
 * @param {C[]|null|undefined} columns     sloupce z odpovědi sub-tabulky
 * @param {string|null|undefined} titleColumn  id sloupce názvu řádku
 * @returns {{first: C, title: C, rest: C[]}|null}
 */
export function stackColumns(columns, titleColumn) {
  if (!Array.isArray(columns) || typeof titleColumn !== 'string' || titleColumn === '') {
    return null;
  }
  const index = columns.findIndex(col => col?.id === titleColumn);
  if (index <= 0) {
    return null;
  }
  const rest = columns.filter((_, i) => i !== 0 && i !== index);
  if (rest.length === 0) {
    return null;
  }
  return { first: columns[0], title: columns[index], rest };
}

/**
 * Má buňka co ukázat? Tvar buňky jako ve vieweru: řetězec, span
 * `{text, …}` nebo seznam spanů.
 *
 * @param {unknown} cell
 * @returns {boolean}
 */
export function cellHasText(cell) {
  if (cell == null) return false;
  if (Array.isArray(cell)) return cell.some(cellHasText);
  if (typeof cell === 'object') return cellHasText(/** @type {{text?: unknown}} */ (cell).text);
  return String(cell).trim() !== '';
}

/**
 * Má řádek dolní linku? Textový řádek dokladu nese jen název — všechny
 * ostatní buňky jsou prázdné a dolní linka by byla jen prázdný pruh.
 *
 * @param {{cells?: Record<string, unknown>}|null|undefined} row
 * @param {{id: string}[]} rest  sloupce dolní linky (`stackColumns().rest`)
 * @returns {boolean}
 */
export function hasBottomLine(row, rest) {
  const cells = row?.cells ?? {};
  return rest.some(col => cellHasText(cells[col.id]));
}
