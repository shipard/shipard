import { test } from 'node:test';
import assert from 'node:assert/strict';
import {
  WEDGE_MAX_GAP_MS,
  WEDGE_MIN_LENGTH,
  createWedgeDetector,
  isTextEntry,
} from '../../../src/miniApps/pos/wedgeScanner.js';

// Čtečka v režimu klávesnice (#222 U26): rychlý sled znaků zakončený
// Enterem mimo textové pole — a psaní člověka, které kódem není.

/**
 * Pošle detektoru znaky s danou prodlevou a Enter; vrátí, co detektor řekl.
 *
 * @param {ReturnType<typeof createWedgeDetector>} detector
 * @param {string} text
 * @param {{gap?: number, start?: number, enterGap?: number, extra?: object}} [options]
 */
function type(detector, text, { gap = 8, start = 1000, enterGap = gap, extra = {} } = {}) {
  let time = start;
  const results = [];
  for (const key of text) {
    results.push(detector.feed({ key, time, ...extra }));
    time += gap;
  }
  results.push(detector.feed({ key: 'Enter', time: time - gap + enterGap, ...extra }));
  return results;
}

test('čtečka: rychlý sled znaků a Enter je kód', () => {
  const detector = createWedgeDetector();
  const results = type(detector, '8594001234567');

  assert.deepEqual(results.slice(0, -1).filter((r) => r !== null), [], 'kód vrací až Enter');
  assert.equal(results.at(-1), '8594001234567');
  assert.equal(detector.pending(), 0);
});

test('čtečka: kód s písmeny, pomlčkou a velkými písmeny přes Shift', () => {
  const detector = createWedgeDetector();
  let time = 0;
  const feed = (key) => detector.feed({ key, time: (time += 5) });

  feed('Shift');
  feed('K');
  feed('Shift');
  feed('A');
  feed('-');
  feed('1');
  assert.equal(feed('Enter'), 'KA-1');
});

test('člověk: stejné klávesy pomalu kódem nejsou', () => {
  const detector = createWedgeDetector();
  assert.equal(type(detector, '8594001234567', { gap: 140 }).at(-1), null);
  // I jediná pomalá mezera řadu přeruší — kódem je nejvýš to, co přišlo po ní.
  assert.equal(type(detector, '12', { gap: 5 }).at(-1), null, 'pod nejmenší délkou');
});

test('člověk: rychlé znaky, ale Enter až po rozmyšlení', () => {
  const detector = createWedgeDetector();
  assert.equal(type(detector, '123456', { gap: 10, enterGap: 600 }).at(-1), null);
  assert.equal(detector.pending(), 0, 'Enter řadu vždy uzavírá');
});

test('pomalá klávesa před kódem do kódu nepatří', () => {
  const detector = createWedgeDetector();
  detector.feed({ key: '7', time: 0 });
  // Člověk stiskl 7, o vteřinu později pípla čtečka.
  assert.equal(type(detector, '8594001234567', { start: 1000 }).at(-1), '8594001234567');
});

test('hranice: prodleva přesně na mezi ještě je čtečka, o milisekundu víc už ne', () => {
  assert.equal(type(createWedgeDetector(), 'ABCD', { gap: WEDGE_MAX_GAP_MS }).at(-1), 'ABCD');
  assert.equal(type(createWedgeDetector(), 'ABCD', { gap: WEDGE_MAX_GAP_MS + 1 }).at(-1), null);
});

test('hranice: nejkratší kód', () => {
  assert.equal(type(createWedgeDetector(), 'A'.repeat(WEDGE_MIN_LENGTH)).at(-1), 'A'.repeat(WEDGE_MIN_LENGTH));
  assert.equal(type(createWedgeDetector(), 'A'.repeat(WEDGE_MIN_LENGTH - 1)).at(-1), null);
  assert.equal(type(createWedgeDetector({ minLength: 8 }), '1234567').at(-1), null);
  assert.equal(type(createWedgeDetector({ maxGapMs: 200 }), '1234', { gap: 150 }).at(-1), '1234');
});

test('v textovém poli se klávesy neposuzují — tam píše člověk i čtečka', () => {
  const detector = createWedgeDetector();
  assert.equal(type(detector, '8594001234567', { extra: { textEntry: true } }).at(-1), null);

  // Kód rozepsaný mimo pole a dokončený v poli (obsluha mezitím klepla do hledání) kódem není.
  detector.feed({ key: '1', time: 0 });
  detector.feed({ key: '2', time: 5 });
  detector.feed({ key: '3', time: 10, textEntry: true });
  assert.equal(detector.feed({ key: 'Enter', time: 15 }), null);
});

test('zkratka a řídicí klávesa řadu přeruší', () => {
  for (const breaker of [{ key: 'v', ctrlKey: true }, { key: 'k', metaKey: true }, { key: 'a', altKey: true }, { key: 'Tab' }, { key: 'ArrowLeft' }, { key: 'Backspace' }]) {
    const detector = createWedgeDetector();
    detector.feed({ key: '1', time: 0 });
    detector.feed({ key: '2', time: 5 });
    detector.feed({ key: '3', time: 10 });
    detector.feed({ time: 15, ...breaker });
    assert.equal(detector.feed({ key: 'Enter', time: 20 }), null, JSON.stringify(breaker));
  }
});

test('dva kódy po sobě se nepletou', () => {
  const detector = createWedgeDetector();
  assert.equal(type(detector, 'AAA111', { start: 0 }).at(-1), 'AAA111');
  assert.equal(type(detector, 'BBB222', { start: 300 }).at(-1), 'BBB222');
  // Samotný Enter (potvrzení tlačítka) po kódu nic nevrací.
  assert.equal(detector.feed({ key: 'Enter', time: 2000 }), null);
});

test('reset zahodí rozepsaný kód — otevřený dialog nic nepřidá', () => {
  const detector = createWedgeDetector();
  detector.feed({ key: '1', time: 0 });
  detector.feed({ key: '2', time: 5 });
  detector.feed({ key: '3', time: 10 });
  assert.equal(detector.pending(), 3);
  detector.reset();
  assert.equal(detector.feed({ key: 'Enter', time: 15 }), null);
});

test('textové pole: vstup, textarea, výběr a upravitelný prvek', () => {
  assert.equal(isTextEntry({ tagName: 'INPUT', type: 'text' }), true);
  assert.equal(isTextEntry({ tagName: 'input', type: 'search' }), true);
  assert.equal(isTextEntry({ tagName: 'INPUT' }), true, 'vstup bez typu je textový');
  assert.equal(isTextEntry({ tagName: 'INPUT', type: 'number' }), true);
  assert.equal(isTextEntry({ tagName: 'TEXTAREA' }), true);
  assert.equal(isTextEntry({ tagName: 'SELECT' }), true);
  assert.equal(isTextEntry({ tagName: 'DIV', isContentEditable: true }), true);

  assert.equal(isTextEntry({ tagName: 'INPUT', type: 'checkbox' }), false);
  assert.equal(isTextEntry({ tagName: 'INPUT', type: 'button' }), false);
  assert.equal(isTextEntry({ tagName: 'BUTTON' }), false);
  assert.equal(isTextEntry({ tagName: 'BODY' }), false);
  assert.equal(isTextEntry({ tagName: 'DIV', isContentEditable: false }), false);
  assert.equal(isTextEntry(null), false);
  assert.equal(isTextEntry(undefined), false);
});
