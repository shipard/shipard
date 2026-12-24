// Číselná klávesnice na obrazovce (`components/ui/NumberPad.svelte`, #222
// U27) — čisté funkce: co udělá klávesa s rozepsaným číslem a která klávesa
// hardwarové klávesnice jí odpovídá.
//
// Rozepsané číslo je řetězec s desetinnou **tečkou** (`''`, `'12'`, `'0.'`,
// `'1.5'`) — tvar, který čte `Number()` i vlastní čtení volajícího; čárku
// nebo tečku podle jazyka dosazuje až zobrazení (`padDisplay`).

export const PAD_DECIMAL = 'decimal';
export const PAD_BACKSPACE = 'backspace';
export const PAD_CLEAR = 'clear';
export const PAD_ENTER = 'enter';

const DIGIT = /^[0-9]$/;

/**
 * Rozepsané číslo po stisku klávesy.
 *
 * @param {string} value  rozepsané číslo
 * @param {string} key    číslice `'0'`–`'9'`, `PAD_DECIMAL`, `PAD_BACKSPACE` nebo `PAD_CLEAR`
 * @param {object} [options]
 * @param {number} [options.decimals]          nejvíc desetinných míst; 0 = celé číslo
 * @param {number} [options.maxIntegerDigits]  nejvíc číslic před desetinnou čárkou
 * @param {boolean} [options.replace]          první stisk nad předvyplněnou hodnotou ji nahradí
 * @returns {string}
 */
export function padPress(value, key, { decimals = 2, maxIntegerDigits = 7, replace = false } = {}) {
  const current = String(value ?? '');

  if (key === PAD_CLEAR) return '';
  if (key === PAD_BACKSPACE) return current.slice(0, -1);

  const base = replace ? '' : current;
  const dot = base.indexOf('.');

  if (key === PAD_DECIMAL) {
    if (decimals <= 0 || dot !== -1) return base;
    return base === '' ? '0.' : `${base}.`;
  }
  if (!DIGIT.test(key)) return current;

  if (dot !== -1) {
    return base.length - dot - 1 >= decimals ? base : base + key;
  }
  // Nula na začátku se nepíše dvakrát a první číslice ji nahradí.
  if (base === '0') return key;
  return base.length >= maxIntegerDigits ? base : base + key;
}

/**
 * Klávesa hardwarové klávesnice jako klávesa číselné klávesnice; `null` =
 * klávesa jí nepatří (písmeno, zkratka, Tab, šipky).
 *
 * @param {{key: string, ctrlKey?: boolean, altKey?: boolean, metaKey?: boolean}} event
 * @returns {string|null}
 */
export function padKeyFromEvent(event) {
  if (event.ctrlKey || event.altKey || event.metaKey) return null;
  const key = event.key;
  if (DIGIT.test(key)) return key;
  if (key === ',' || key === '.') return PAD_DECIMAL;
  if (key === 'Backspace') return PAD_BACKSPACE;
  if (key === 'Delete') return PAD_CLEAR;
  if (key === 'Enter') return PAD_ENTER;
  return null;
}

/**
 * Rozepsané číslo pro obrazovku: desetinný oddělovač podle jazyka.
 *
 * @param {string} value
 * @param {string} separator  `','` nebo `'.'`
 */
export function padDisplay(value, separator) {
  return String(value ?? '').replace('.', separator);
}
