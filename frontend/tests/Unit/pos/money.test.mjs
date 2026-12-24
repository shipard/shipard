import { test } from 'node:test';
import assert from 'node:assert/strict';
import {
  MAX_PRICE_MINOR,
  MAX_QUANTITY_MILLI,
  amountMinor,
  fromMilli,
  fromMinor,
  parsePrice,
  parseQuantity,
  parseScaled,
  scaledToInput,
  toMilli,
  toMinor,
} from '../../../src/miniApps/pos/money.js';

// Částky kasy v celých číslech (#222 D7): haléře a tisíciny, ne floaty.

test('částka ze serveru na haléře a zpět', () => {
  assert.equal(toMinor(45), 4500);
  assert.equal(toMinor(39.9), 3990);
  assert.equal(toMinor('184.95'), 18495);
  assert.equal(toMinor(0.29), 29, '0,29 × 100 je ve floatu 28,999…');
  assert.equal(toMinor(null), null);
  assert.equal(toMinor(''), null);
  assert.equal(toMinor('abc'), null);
  assert.equal(fromMinor(18495), 184.95);
});

test('množství ze serveru na tisíciny a zpět', () => {
  assert.equal(toMilli(2), 2000);
  assert.equal(toMilli(0.333), 333);
  assert.equal(toMilli(1.005), 1005);
  assert.equal(toMilli(undefined), null);
  assert.equal(fromMilli(1500), 1.5);
});

test('částka řádku se zaokrouhluje na haléře od nuly jako na serveru', () => {
  assert.equal(amountMinor(2000, 4500), 9000);
  assert.equal(amountMinor(333, 4500), 1499, '0,333 × 45 = 14,985 → 14,99');
  assert.equal(amountMinor(500, 9990), 4995);
  assert.equal(amountMinor(1, 4), 0, '0,001 × 0,04 = 0,00004');
  assert.equal(amountMinor(1, 500), 1, '0,001 × 5 = 0,005 → 0,01');
});

test('částka řádku je přesná i mimo bezpečný rozsah Number', () => {
  // 99 999,999 × 9 999 999,99 — součin v tisícinách haléře má 17 číslic.
  assert.equal(amountMinor(MAX_QUANTITY_MILLI, MAX_PRICE_MINOR), 99_999_998_900_000);
  assert.ok(Number.isSafeInteger(amountMinor(MAX_QUANTITY_MILLI, MAX_PRICE_MINOR)));
});

test('součet haléřů nedělá chybu floatů', () => {
  // 0,1 + 0,2 ve floatech není 0,3; v haléřích ano.
  assert.equal(toMinor(0.1) + toMinor(0.2), toMinor(0.3));
});

test('číslo od obsluhy: čárka i tečka, omezený počet desetinných míst', () => {
  assert.equal(parseScaled('1,5', 3), 1500);
  assert.equal(parseScaled('1.5', 3), 1500);
  assert.equal(parseScaled(' 12 ', 2), 1200);
  assert.equal(parseScaled(',5', 3), 500);
  assert.equal(parseScaled('5,', 3), 5000, 'rozepsané desetinné místo');
  assert.equal(parseScaled('0.125', 3), 125);
  assert.equal(parseScaled('0.1234', 3), null);
  assert.equal(parseScaled('', 3), null);
  assert.equal(parseScaled(',', 3), null);
  assert.equal(parseScaled('-1', 3), null);
  assert.equal(parseScaled('1e3', 3), null);
  assert.equal(parseScaled('1 000', 2), null);
  assert.equal(parseScaled('1.2.3', 2), null);
  assert.equal(parseScaled(null, 2), null);
});

test('množství: kladné, nejvýš tři desetinná místa, v mezích serveru', () => {
  assert.equal(parseQuantity('2'), 2000);
  assert.equal(parseQuantity('0,001'), 1);
  assert.equal(parseQuantity('99999,999'), MAX_QUANTITY_MILLI);
  assert.equal(parseQuantity('0'), null);
  assert.equal(parseQuantity('0,0001'), null);
  assert.equal(parseQuantity('100000'), null);
  assert.equal(parseQuantity('dva'), null);
});

test('cena: kladná, nejvýš dvě desetinná místa, v mezích serveru', () => {
  assert.equal(parsePrice('39,90'), 3990);
  assert.equal(parsePrice('9999999.99'), MAX_PRICE_MINOR);
  assert.equal(parsePrice('0'), null);
  assert.equal(parsePrice('1,234'), null);
  assert.equal(parsePrice('10000000'), null);
});

test('hodnota do pole k úpravě: tečka, bez zbytečných nul', () => {
  assert.equal(scaledToInput(1500, 3), '1.5');
  assert.equal(scaledToInput(2000, 3), '2');
  assert.equal(scaledToInput(333, 3), '0.333');
  assert.equal(scaledToInput(4500, 2), '45');
  assert.equal(scaledToInput(3990, 2), '39.9');
  assert.equal(scaledToInput(5, 2), '0.05');
  // Co pole ukáže, to zase přečte.
  for (const milli of [1, 10, 1500, 2000, 99_999_999]) {
    assert.equal(parseQuantity(scaledToInput(milli, 3)), milli);
  }
});
