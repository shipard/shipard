// Focus v hledání vieweru a zkratka „/“ (#215 D210–D215).

import { test } from 'node:test';
import assert from 'node:assert/strict';
import {
  SEARCH_SHORTCUT_KEY,
  CONTENT_AREA_ATTRIBUTE,
  TOUCH_ONLY_QUERY,
  isEditable,
  wantsSearchFocus,
  isTouchOnly,
  shouldAutoFocusSearch,
  isSearchShortcut,
  searchFocusDelivery,
  shouldRefocusShownViewer,
} from '../../src/utils/viewerSearchFocus.js';
import { NATIVE_RESERVED_SHORTCUTS } from '../../src/native/contract.js';

/** Podvrh prvku: `inContent` = leží uvnitř obsahu aplikace. */
function element(tagName, { inContent = false, editable = false } = {}) {
  return {
    tagName,
    isContentEditable: editable,
    closest(selector) {
      assert.equal(selector, `[${CONTENT_AREA_ATTRIBUTE}]`);
      return inContent ? {} : null;
    },
  };
}

const body = element('BODY');
const sidebarButton = element('BUTTON');
const wildTab = element('BUTTON');
const menuLink = element('A');
const contentButton = element('BUTTON', { inContent: true });
const contentRow = element('DIV', { inContent: true });
const contentInput = element('INPUT', { inContent: true });
const chromeInput = element('INPUT');
const editor = element('DIV', { inContent: true, editable: true });

// --- hint navigace (D210, D211) ---

test('hint dostane jen položka, která otevře viewer', () => {
  assert.equal(wantsSearchFocus({ type: 'viewer' }, true), true);
  for (const type of ['dashboard', 'chat', 'page', 'panel', 'table', 'contentPage', 'miniApp']) {
    assert.equal(wantsSearchFocus({ type }, true), false, type);
  }
  assert.equal(wantsSearchFocus(null, true), false);
  assert.equal(wantsSearchFocus(undefined, true), false);
});

test('volající navigate() smí focus vypnout', () => {
  assert.equal(wantsSearchFocus({ type: 'viewer' }, false), false);
  assert.equal(wantsSearchFocus({ type: 'viewer' }, undefined), false, 'jen výslovné true');
});

// --- dotykové zařízení (D213) ---

test('dotykové zařízení bez myši pozná dotaz na médium', () => {
  const asked = [];
  const win = (matches) => ({
    matchMedia(query) {
      asked.push(query);
      return { matches };
    },
  });
  assert.equal(isTouchOnly(win(true)), true);
  assert.equal(isTouchOnly(win(false)), false);
  assert.deepEqual(asked, [TOUCH_ONLY_QUERY, TOUCH_ONLY_QUERY]);
  assert.equal(TOUCH_ONLY_QUERY, '(hover: none) and (pointer: coarse)');
});

test('bez matchMedia zařízení dotykové není', () => {
  assert.equal(isTouchOnly({}), false);
  assert.equal(isTouchOnly(null), false);
});

// --- automatický focus (D213, D214) ---

const ready = { pending: true, touchOnly: false, hasLayer: false };

test('focus po navigaci: body a prvky navigace', () => {
  for (const [name, activeElement] of Object.entries({ body, sidebarButton, wildTab, menuLink })) {
    assert.equal(shouldAutoFocusSearch({ ...ready, activeElement }), true, name);
  }
  assert.equal(shouldAutoFocusSearch({ ...ready, activeElement: null }), true, 'bez aktivního prvku');
  assert.equal(shouldAutoFocusSearch({ ...ready, activeElement: element('HTML') }), true);
});

test('bez hintu focus není, ať je aktivní cokoli', () => {
  for (const activeElement of [body, sidebarButton, null]) {
    assert.equal(shouldAutoFocusSearch({ ...ready, pending: false, activeElement }), false);
  }
  assert.equal(shouldAutoFocusSearch({ ...ready, pending: undefined, activeElement: body }), false);
});

test('dotykové zařízení focus nedostane', () => {
  for (const activeElement of [body, sidebarButton]) {
    assert.equal(shouldAutoFocusSearch({ ...ready, touchOnly: true, activeElement }), false);
  }
});

test('otevřená vrstva focus zastaví', () => {
  for (const activeElement of [body, sidebarButton]) {
    assert.equal(shouldAutoFocusSearch({ ...ready, hasLayer: true, activeElement }), false);
  }
});

test('uživatel mezitím klikl do obsahu — focus se mu nebere', () => {
  for (const [name, activeElement] of Object.entries({ contentButton, contentRow, contentInput, editor })) {
    assert.equal(shouldAutoFocusSearch({ ...ready, activeElement }), false, name);
  }
});

test('pole mimo obsah focus taky drží', () => {
  assert.equal(shouldAutoFocusSearch({ ...ready, activeElement: chromeInput }), false);
  assert.equal(shouldAutoFocusSearch({ ...ready, activeElement: element('TEXTAREA') }), false);
  assert.equal(shouldAutoFocusSearch({ ...ready, activeElement: element('SELECT') }), false);
});

test('prvek bez closest() se bere jako navigace', () => {
  assert.equal(shouldAutoFocusSearch({ ...ready, activeElement: { tagName: 'BUTTON' } }), true);
});

// --- zkratka „/“ (D215) ---

function key(extra = {}) {
  return { key: SEARCH_SHORTCUT_KEY, ...extra };
}

test('„/“ je zkratka, i se Shiftem', () => {
  assert.equal(SEARCH_SHORTCUT_KEY, '/');
  assert.equal(isSearchShortcut(key(), body), true);
  assert.equal(isSearchShortcut(key({ shiftKey: true }), body), true, 'česká klávesnice');
  assert.equal(isSearchShortcut(key(), contentRow), true);
  assert.equal(isSearchShortcut(key(), contentButton), true);
  assert.equal(isSearchShortcut(key(), null), true);
});

test('jiná klávesa zkratka není', () => {
  for (const name of ['k', '?', '\\', 'Enter', 'Divide']) {
    assert.equal(isSearchShortcut({ key: name }, body), false, name);
  }
});

test('s Ctrl, Alt nebo Cmd zkratka není', () => {
  for (const modifier of ['ctrlKey', 'altKey', 'metaKey']) {
    assert.equal(isSearchShortcut(key({ [modifier]: true }), body), false, modifier);
  }
  assert.equal(isSearchShortcut(key({ ctrlKey: true, altKey: true }), body), false, 'AltGr');
});

test('při psaní zkratka není', () => {
  assert.equal(isSearchShortcut(key(), contentInput), false);
  assert.equal(isSearchShortcut(key(), element('TEXTAREA', { inContent: true })), false);
  assert.equal(isSearchShortcut(key(), element('SELECT', { inContent: true })), false);
  assert.equal(isSearchShortcut(key(), editor), false);
  assert.equal(isSearchShortcut(key(), element('input')), false, 'malá písmena tagu');
});

test('skládání znaku, držená klávesa a spotřebovaný stisk', () => {
  assert.equal(isSearchShortcut(key({ isComposing: true }), body), false);
  assert.equal(isSearchShortcut(key({ repeat: true }), body), false);
  assert.equal(isSearchShortcut(key({ defaultPrevented: true }), body), false);
});

test('isEditable: pole, výběr a editor', () => {
  assert.equal(isEditable(contentInput), true);
  assert.equal(isEditable(editor), true);
  assert.equal(isEditable(contentButton), false);
  assert.equal(isEditable(body), false);
  assert.equal(isEditable(null), false);
});

// --- vyhrazené zkratky nativní aplikace (docs/native-bridge.md §2.7) ---

test('zkratka hledání se nepotká se zkratkami nativní aplikace', () => {
  // Aplikace si bere klávesy jen s ⌘ (Ctrl jinde); hledání je bez modifikátoru.
  for (const reserved of NATIVE_RESERVED_SHORTCUTS) {
    assert.equal(isSearchShortcut({ key: reserved, metaKey: true }, body), false);
    assert.equal(isSearchShortcut({ key: reserved, ctrlKey: true }, body), false);
  }
  assert.equal(isSearchShortcut(key({ metaKey: true }), body), false);
});

test('searchFocusDelivery: nová položka hint, táž položka okamžitý požadavek', () => {
  const viewer = { id: 'docs', type: 'viewer' };
  assert.equal(searchFocusDelivery('persons', viewer, true), 'pending');
  assert.equal(searchFocusDelivery(null, viewer, true), 'pending');
  // Klik na aktivní záložku / viewer schovaný pod AI záložkou — bez inicializace.
  assert.equal(searchFocusDelivery('docs', viewer, true), 'request');
  assert.equal(searchFocusDelivery('docs', viewer, false), 'none');
  assert.equal(searchFocusDelivery('x', { id: 'dashboard', type: 'dashboard' }, true), 'none');
});

test('shouldRefocusShownViewer: jen znovu ukázaný viewer (sekce po AI, jiná sekce)', () => {
  assert.equal(shouldRefocusShownViewer({ sameLeaf: true, sectionChanged: true, wasAiTab: false }), true);
  assert.equal(shouldRefocusShownViewer({ sameLeaf: true, sectionChanged: false, wasAiTab: true }), true);
  // Klik na sekci, která už je vidět — nic.
  assert.equal(shouldRefocusShownViewer({ sameLeaf: true, sectionChanged: false, wasAiTab: false }), false);
  // Jiný leaf řeší navigace (hint), ne požadavek.
  assert.equal(shouldRefocusShownViewer({ sameLeaf: false, sectionChanged: true, wasAiTab: true }), false);
});
