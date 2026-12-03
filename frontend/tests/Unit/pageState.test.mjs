// Stránka modulu (#194 U4): čisté funkce nad odpovědí stránky — tělo karty,
// rozbalení a jeho sloučení po novém načtení, líná těla k načtení, akce
// a interval obnovy.
import { test } from 'node:test';
import assert from 'node:assert/strict';

import {
  cardTone, cardsToLoad, hasInlineBody, isEmptyBody, isExpandable, isLazy, isOpen, mergeOpenState,
  refreshDelayMs, splitActions, toggleOpen,
} from '../../src/components/page/pageState.js';

// Karty ve tvaru, jak je posílá server (PageCard::toArray()).
const withBody = { id: 'withBody', open: true, lazy: false, items: [{ id: 'first', title: 'První' }], content: null };
const onlyContent = { id: 'onlyContent', open: false, lazy: false, items: [], content: { type: 'text', text: 'x' } };
const emptyCard = { id: 'muted', open: false, lazy: false, items: [], content: null };
const lazyClosed = { id: 'lazyTree', open: false, lazy: true };
const lazyOpen = { id: 'lazyOpen', open: true, lazy: true };
const CARDS = [withBody, onlyContent, emptyCard, lazyClosed, lazyOpen];

test('tělo karty: líná karta klíče těla nenese', () => {
  assert.equal(hasInlineBody(withBody), true);
  assert.equal(hasInlineBody(emptyCard), true);
  assert.equal(hasInlineBody(lazyClosed), false);
  assert.equal(hasInlineBody(null), false);
  assert.equal(isLazy(lazyClosed), true);
  assert.equal(isLazy(withBody), false);
  // Karta označená lazy, která tělo přesto nese, se nenačítá.
  assert.equal(isLazy({ id: 'x', lazy: true, items: [], content: null }), false);
});

test('prázdné tělo: bez položek a bez obsahu', () => {
  assert.equal(isEmptyBody({ items: [], content: null }), true);
  assert.equal(isEmptyBody({}), true);
  assert.equal(isEmptyBody(null), true);
  assert.equal(isEmptyBody({ items: [{ id: 'a' }], content: null }), false);
  assert.equal(isEmptyBody({ items: [], content: { type: 'text', text: 'x' } }), false);
});

test('rozbalit jde karta s tělem a líná karta', () => {
  assert.equal(isExpandable(withBody), true);
  assert.equal(isExpandable(onlyContent), true);
  assert.equal(isExpandable(lazyClosed), true);
  assert.equal(isExpandable(emptyCard), false);
});

test('rozbalení: volba uživatele má přednost před open ze serveru', () => {
  assert.equal(isOpen(withBody, {}), true);
  assert.equal(isOpen(onlyContent, {}), false);
  assert.equal(isOpen(withBody, { withBody: false }), false);
  assert.equal(isOpen(onlyContent, { onlyContent: true }), true);
  assert.equal(isOpen(withBody, undefined), true);
  // Karta bez těla rozbalená není, ani kdyby to někdo chtěl.
  assert.equal(isOpen({ ...emptyCard, open: true }, { muted: true }), false);
});

test('toggleOpen zapíše opak viditelného stavu a nemění vstup', () => {
  const start = {};
  const closed = toggleOpen(start, withBody);
  assert.deepEqual(closed, { withBody: false });
  assert.deepEqual(start, {});
  assert.deepEqual(toggleOpen(closed, withBody), { withBody: true });
  assert.deepEqual(toggleOpen({}, lazyClosed), { lazyTree: true });
  const same = { a: true };
  assert.equal(toggleOpen(same, emptyCard), same, 'karta bez těla stav nemění');
});

test('mergeOpenState: po novém načtení zůstávají volby u karet, které stránka má', () => {
  const user = { withBody: false, lazyTree: true, gone: true, odd: 'yes' };
  assert.deepEqual(mergeOpenState(user, CARDS), { withBody: false, lazyTree: true });
  assert.deepEqual(mergeOpenState(user, []), {});
  assert.deepEqual(mergeOpenState(undefined, CARDS), {});
  assert.deepEqual(mergeOpenState(user, undefined), {});
  // Karta, která zmizela a vrátí se, začne podle serveru.
  const afterGone = mergeOpenState({ lazyOpen: false }, [withBody]);
  assert.equal(isOpen(lazyOpen, afterGone), true);
  // Nová karta se otevře podle serveru, volby ostatních drží.
  const next = mergeOpenState({ withBody: false }, [...CARDS, { id: 'new', open: true, lazy: true }]);
  assert.equal(isOpen({ id: 'new', open: true, lazy: true }, next), true);
  assert.equal(isOpen(withBody, next), false);
});

test('cardsToLoad: jen líné rozbalené karty', () => {
  assert.deepEqual(cardsToLoad(CARDS, {}), ['lazyOpen']);
  assert.deepEqual(cardsToLoad(CARDS, { lazyTree: true, lazyOpen: false }), ['lazyTree']);
  assert.deepEqual(cardsToLoad(CARDS, { lazyTree: true }), ['lazyTree', 'lazyOpen']);
  assert.deepEqual(cardsToLoad(undefined, {}), []);
});

test('splitActions: první akce je hlavní, ostatní do menu', () => {
  const a = { id: 'a' }, b = { id: 'b' }, c = { id: 'c' };
  assert.deepEqual(splitActions([a, b, c]), { main: a, menu: [b, c] });
  assert.deepEqual(splitActions([a]), { main: a, menu: [] });
  assert.deepEqual(splitActions([]), { main: null, menu: [] });
  assert.deepEqual(splitActions(null), { main: null, menu: [] });
  assert.deepEqual(splitActions([null, b]), { main: b, menu: [] });
});

test('cardTone: neutral a neznámý tón = výchozí karta', () => {
  assert.equal(cardTone('neutral'), 'default');
  assert.equal(cardTone('info'), 'info');
  assert.equal(cardTone('success'), 'success');
  assert.equal(cardTone('warning'), 'warning');
  assert.equal(cardTone('danger'), 'danger');
  assert.equal(cardTone('purple'), 'default');
  assert.equal(cardTone(undefined), 'default');
});

test('refreshDelayMs: kladné číslo v sekundách, nejméně sekunda', () => {
  assert.equal(refreshDelayMs(5), 5000);
  assert.equal(refreshDelayMs(0.2), 1000);
  assert.equal(refreshDelayMs(null), null);
  assert.equal(refreshDelayMs(undefined), null);
  assert.equal(refreshDelayMs(0), null);
  assert.equal(refreshDelayMs(-3), null);
  assert.equal(refreshDelayMs('5'), null);
  assert.equal(refreshDelayMs(Infinity), null);
});
