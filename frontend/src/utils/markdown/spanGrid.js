// Rozklad sloučených buněk vložené tabulky na mřížku (#192 D8). Čistá
// funkce bez DOM — tabulky GFM slučování neumí, a kdyby se `colspan` /
// `rowspan` jen zahodily, data by se posunula do cizích sloupců.

// Strop rozpětí: vložené `colspan="100000"` nesmí vyrobit statisíce buněk.
const MAX_SPAN = 64;

const span = (value) => Math.min(MAX_SPAN, Math.max(1, Math.trunc(+value) || 1));

/**
 * Pro každý řádek vrátí pořadí buněk po rozkladu: číslo = index původní
 * buňky v řádku, `null` = prázdná buňka na pozici, kterou zabírala buňka
 * sloučená zleva nebo shora. Obsah zůstává v buňce vlevo nahoře.
 *
 * @param {{colspan?: number|string|null, rowspan?: number|string|null}[][]} rows
 * @returns {(number|null)[][]}
 */
export function expandSpanGrid(rows) {
  // pending[sloupec] = kolik dalších řádků ještě obsadí buňka sloučená shora
  const pending = [];
  return rows.map((cells) => {
    const out = [];
    let col = 0;
    const take = () => {
      while (pending[col] > 0) { pending[col]--; out.push(null); col++; }
    };
    cells.forEach((cell, index) => {
      take();
      const cs = span(cell.colspan);
      const rs = span(cell.rowspan);
      out.push(index);
      for (let i = 0; i < cs; i++) {
        if (i > 0) out.push(null);
        if (rs > 1) pending[col + i] = Math.max(pending[col + i] || 0, rs - 1);
      }
      col += cs;
    });
    take();
    // Kratší řádek pod sloučenou buňkou dál vpravo: doplnit až k ní, ať
    // rozpětí neuteče do dalšího řádku.
    for (let c = col; c < pending.length; c++) {
      if (!(pending[c] > 0)) continue;
      while (col <= c) {
        if (pending[col] > 0) pending[col]--;
        out.push(null);
        col++;
      }
    }
    return out;
  });
}
