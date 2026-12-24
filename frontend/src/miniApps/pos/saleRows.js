// Řádky rozpracovaného prodeje na obrazovce (#222 U19, U20) — čisté funkce,
// žádný DOM ani síť. Obrazovka podle nich reaguje hned (D6); co platí,
// potvrzuje server při uložení (`Sale\SaleRows`), místní celek je předběžný.
//
// Řádek na obrazovce:
//   {key, item, button, text, unit, quantity, price, priceSource}
// `quantity` je v tisícinách a `price` v haléřích (money.js); `key` vytváří
// prohlížeč a server podle něj pozná řádek, který už zná. `priceSource` je
// `item` (cena položky) nebo `operator` (cenu zadala obsluha).
import { MAX_QUANTITY_MILLI, ONE_MILLI, amountMinor, fromMilli, fromMinor, toMilli, toMinor } from './money.js';

export const SOURCE_ITEM = 'item';
export const SOURCE_OPERATOR = 'operator';

/** Nejvíc řádků prodeje — stejná mez jako na serveru. */
export const MAX_ROWS = 100;

/**
 * Řádky z odpovědi serveru → řádky obrazovky.
 *
 * @param {Array<object>|null|undefined} rows
 */
export function fromServerRows(rows) {
  return (rows ?? []).map((row) => ({
    key: String(row.key),
    item: Number(row.item),
    button: row.button === null || row.button === undefined ? null : Number(row.button),
    text: String(row.text ?? ''),
    unit: String(row.unit ?? ''),
    quantity: toMilli(row.quantity) ?? 0,
    price: toMinor(row.unitPrice) ?? 0,
    priceSource: row.priceSource === SOURCE_OPERATOR ? SOURCE_OPERATOR : SOURCE_ITEM,
  }));
}

/**
 * Řádky obrazovky → tělo operace `save`. Cena jde jen u řádku, kterému ji
 * dala obsluha — jinak ji určuje server (U16).
 */
export function toSaveRows(rows) {
  return rows.map((row) => {
    const out = { key: row.key, item: row.item, quantity: fromMilli(row.quantity) };
    if (row.button !== null) out.button = row.button;
    if (row.priceSource === SOURCE_OPERATOR) out.price = fromMinor(row.price);
    return out;
  });
}

/** Částka řádku v haléřích. */
export function rowAmount(row) {
  return amountMinor(row.quantity, row.price);
}

/** Celkem v haléřích — předběžně, do potvrzení serverem. */
export function totalMinor(rows) {
  return rows.reduce((sum, row) => sum + rowAmount(row), 0);
}

/**
 * Stejné řádky? Pořadí, klíč, položka, množství a cena — podle toho se
 * pozná, jestli je co ukládat. Stejné pravidlo má server (`SaleRows::same`).
 */
export function sameRows(a, b) {
  if (a.length !== b.length) return false;
  return a.every((row, index) => {
    const other = b[index];
    return row.key === other.key && row.item === other.item && row.quantity === other.quantity && row.price === other.price;
  });
}

/**
 * Na co se tlačítko po stisku zeptá: `quantity`, `price`, nebo `null`
 * (přidá jednu jednotku). Tlačítko bez ceny se na cenu ptá vždy.
 *
 * @param {{ask: string, price: number|null}} button
 * @returns {'quantity'|'price'|null}
 */
export function buttonAsks(button) {
  if (button.ask === 'price' || button.price === null || button.price === undefined) return 'price';
  return button.ask === 'quantity' ? 'quantity' : null;
}

/**
 * Co přidat do prodeje po stisku tlačítka. Cena od obsluhy shodná s cenou
 * položky není cena od obsluhy — tak to vidí i server.
 *
 * @param {{id: number, item: number, text: string, unit: string, price: number|null}} button  tlačítko z operace `open`
 * @param {{quantity?: number, price?: number|null}} [given]  množství v tisícinách a cena v haléřích od obsluhy
 */
export function entryFromButton(button, given = {}) {
  const itemPrice = toMinor(button.price);
  const operatorPrice = given.price ?? null;
  const byOperator = operatorPrice !== null && operatorPrice !== itemPrice;
  return {
    item: button.item,
    button: button.id,
    text: button.text,
    unit: button.unit ?? '',
    quantity: given.quantity ?? ONE_MILLI,
    price: byOperator ? operatorPrice : itemPrice,
    priceSource: byOperator ? SOURCE_OPERATOR : SOURCE_ITEM,
  };
}

/**
 * Přidá položku do prodeje (U19): když sedí položka, text i cena, zvýší
 * množství existujícího řádku, jinak založí nový na konci. Řádek, který by
 * přesáhl největší množství, se nezvyšuje — vznikne nový.
 *
 * @param {Array<object>} rows
 * @param {{item: number, button: number|null, text: string, unit: string, quantity: number, price: number, priceSource: string}} entry
 * @param {string} newKey  klíč pro případný nový řádek
 * @returns {{rows: Array<object>, key: string|null, merged: boolean}} `key` = řádek, kterého se přidání týká; `null` = prodej je plný
 */
export function addEntry(rows, entry, newKey) {
  const index = rows.findIndex(
    (row) =>
      row.item === entry.item &&
      row.text === entry.text &&
      row.price === entry.price &&
      row.quantity + entry.quantity <= MAX_QUANTITY_MILLI,
  );
  if (index !== -1) {
    const next = rows.slice();
    next[index] = { ...rows[index], quantity: rows[index].quantity + entry.quantity };
    return { rows: next, key: rows[index].key, merged: true };
  }
  if (rows.length >= MAX_ROWS) {
    return { rows, key: null, merged: false };
  }
  return { rows: [...rows, { key: newKey, ...entry }], key: newKey, merged: false };
}

/**
 * Tlačítka − a + na řádku (U20): o jednu jednotku; − u množství 1
 * (a menšího) řádek odebere, + se zastaví na největším množství.
 *
 * @param {Array<object>} rows
 * @param {string} key
 * @param {1|-1} direction
 */
export function stepRow(rows, key, direction) {
  const row = rows.find((candidate) => candidate.key === key);
  if (!row) return rows;
  const quantity = row.quantity + direction * ONE_MILLI;
  if (quantity <= 0) return removeRow(rows, key);
  if (quantity > MAX_QUANTITY_MILLI) return rows;
  return rows.map((candidate) => (candidate.key === key ? { ...candidate, quantity } : candidate));
}

/** Smí obsluha řádku změnit cenu? Na kase, která to dovoluje, a u řádku, kterému cenu už dala. */
export function mayChangePrice(row, allowPriceChange) {
  return allowPriceChange === true || row.priceSource === SOURCE_OPERATOR;
}

/**
 * Úprava řádku (U20): množství a cena. Změněná cena je cena od obsluhy.
 * Hodnoty mimo meze hlídá volající přes `parseQuantity` / `parsePrice`.
 *
 * @param {Array<object>} rows
 * @param {string} key
 * @param {{quantity?: number, price?: number}} change
 */
export function editRow(rows, key, change) {
  return rows.map((row) => {
    if (row.key !== key) return row;
    const quantity = change.quantity ?? row.quantity;
    const price = change.price ?? row.price;
    return { ...row, quantity, price, priceSource: price !== row.price ? SOURCE_OPERATOR : row.priceSource };
  });
}

export function removeRow(rows, key) {
  return rows.filter((row) => row.key !== key);
}

/**
 * Místní řádky po úspěšném uložení: text, jednotku a cenu potvrzuje server.
 * Cenu, kterou obsluha stihla změnit až po odeslání, a množství nechává —
 * ty půjdou dalším uložením.
 *
 * @param {Array<object>} local   řádky na obrazovce teď
 * @param {Array<object>} sent    řádky, jak se odesílaly
 * @param {Array<object>} server  řádky potvrzené serverem (`fromServerRows`)
 */
export function reconcileRows(local, sent, server) {
  const confirmed = new Map(server.map((row) => [row.key, row]));
  const sentByKey = new Map(sent.map((row) => [row.key, row]));
  return local.map((row) => {
    const fromServer = confirmed.get(row.key);
    if (!fromServer) return row;
    const priceTouched = sentByKey.has(row.key) && sentByKey.get(row.key).price !== row.price;
    return {
      ...row,
      text: fromServer.text,
      unit: fromServer.unit,
      button: fromServer.button,
      price: priceTouched ? row.price : fromServer.price,
      priceSource: priceTouched ? row.priceSource : fromServer.priceSource,
    };
  });
}
