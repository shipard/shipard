// Barvy tlačítka kasy (#222 D3): klíče pojmenované palety, ke kterým
// `styles/variables.css` nese tokeny `--shpd-color-tile-<klíč>-bg` a `-text`
// a `PosTiles.svelte` třídu. Číselník klíčů je v doplňku; shodu hlídá jeho
// test. Neznámý nebo chybějící klíč = výchozí šedá.

export const TILE_COLORS = ['gray', 'blue', 'teal', 'green', 'yellow', 'orange', 'red', 'purple'];

export const DEFAULT_TILE_COLOR = 'gray';

/** Klíč barvy, který obrazovka umí vykreslit. */
export function tileColor(color) {
  return TILE_COLORS.includes(color) ? color : DEFAULT_TILE_COLOR;
}
