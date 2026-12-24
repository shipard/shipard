// Čísla prodejní obrazovky (#222) — jak se haléře a tisíciny ukazují
// obsluze a jak se z displeje číselné klávesnice čtou zpět. Formát se řídí
// jazykem rozhraní, ne prohlížečem.
import { language } from '../../i18n/index.js';
import { formatAmount } from '../../utils/formatNumber.js';
import { fromMilli, fromMinor } from './money.js';

let quantityFormat = null;

/** Částka z haléřů: `1 234,50`. */
export function formatPrice(minor) {
  return formatAmount(fromMinor(minor));
}

/** Částka z haléřů s měnou: `1 234,50 CZK`. */
export function formatTotal(minor, currency) {
  const code = String(currency ?? '').toUpperCase();
  return code === '' ? formatPrice(minor) : `${formatPrice(minor)} ${code}`;
}

/** Bankovka z haléřů: celá `1 000`, jinak jako částka (`0,50`). */
export function formatNote(minor) {
  return minor % 100 === 0 ? formatQuantity(minor * 10) : formatPrice(minor);
}

/** Množství z tisícin bez zbytečných nul: `2`, `0,35`, `1 250,125`. */
export function formatQuantity(milli) {
  quantityFormat ??= new Intl.NumberFormat(language.current === 'en' ? 'en-US' : 'cs-CZ', { maximumFractionDigits: 3 });
  return quantityFormat.format(fromMilli(milli));
}

/** Množství s jednotkou: `2 ks`, `0,35 kg`; bez jednotky jen číslo. */
export function formatQuantityUnit(milli, unit) {
  const text = formatQuantity(milli);
  return unit ? `${text} ${unit}` : text;
}
