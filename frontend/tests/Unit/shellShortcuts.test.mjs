import { test } from 'node:test';
import assert from 'node:assert/strict';
import {
  PALETTE_SHORTCUT_KEY,
  SIDEBAR_SHORTCUT_KEY,
  isPaletteShortcut,
  isSidebarShortcut,
  shortcutLabel,
} from '../../src/utils/shellShortcuts.js';

// Zkratka sidebaru (#218 D218, U4) — čistá funkce nad událostí a jejím cílem.

const input = { tagName: 'INPUT', isContentEditable: false };
const textarea = { tagName: 'TEXTAREA', isContentEditable: false };
const editor = { tagName: 'DIV', isContentEditable: true };
// Odstavec uvnitř editoru formátovaného textu — `isContentEditable` dědí.
const editorChild = { tagName: 'P', isContentEditable: true };
const body = { tagName: 'BODY', isContentEditable: false };

test('klávesy zkratek shellu se liší', () => {
  assert.equal(SIDEBAR_SHORTCUT_KEY, 'b');
  assert.notEqual(SIDEBAR_SHORTCUT_KEY, PALETTE_SHORTCUT_KEY);
});

test('Ctrl+B a ⌘B jsou zkratka sidebaru', () => {
  assert.equal(isSidebarShortcut({ key: 'b', ctrlKey: true, target: body }), true);
  assert.equal(isSidebarShortcut({ key: 'b', metaKey: true, target: body }), true);
});

test('bez modifikátoru zkratka není', () => {
  assert.equal(isSidebarShortcut({ key: 'b', target: body }), false);
  assert.equal(isSidebarShortcut({ key: 'b', ctrlKey: false, metaKey: false, target: input }), false);
});

test('jiná klávesa zkratka není', () => {
  assert.equal(isSidebarShortcut({ key: 'k', ctrlKey: true, target: body }), false);
  assert.equal(isSidebarShortcut({ key: 'n', metaKey: true, target: body }), false);
  assert.equal(isSidebarShortcut({ ctrlKey: true, target: body }), false);
});

test('s Alt a Shiftem zkratka není (AltGr, lišta záložek prohlížeče)', () => {
  assert.equal(isSidebarShortcut({ key: 'b', ctrlKey: true, altKey: true, target: body }), false);
  assert.equal(isSidebarShortcut({ key: 'B', ctrlKey: true, shiftKey: true, target: body }), false);
  assert.equal(isSidebarShortcut({ key: 'B', metaKey: true, shiftKey: true, target: body }), false);
});

test('velké písmeno bez Shiftu (Caps Lock) zkratka je', () => {
  assert.equal(isSidebarShortcut({ key: 'B', ctrlKey: true, target: body }), true);
});

test('v poli a v textové oblasti zkratka funguje (focus v hledání vieweru)', () => {
  assert.equal(isSidebarShortcut({ key: 'b', ctrlKey: true, target: input }), true);
  assert.equal(isSidebarShortcut({ key: 'b', metaKey: true, target: textarea }), true);
});

test('v editoru formátovaného textu zkratka nereaguje — Ctrl+B je tučné písmo', () => {
  assert.equal(isSidebarShortcut({ key: 'b', ctrlKey: true, target: editor }), false);
  assert.equal(isSidebarShortcut({ key: 'b', metaKey: true, target: editorChild }), false);
});

test('rozhoduje cíl události, výslovný cíl má přednost', () => {
  assert.equal(isSidebarShortcut({ key: 'b', ctrlKey: true, target: body }, editor), false);
  assert.equal(isSidebarShortcut({ key: 'b', ctrlKey: true, target: editor }, body), true);
  assert.equal(isSidebarShortcut({ key: 'b', ctrlKey: true }), true, 'událost bez cíle');
  assert.equal(isSidebarShortcut({ key: 'b', ctrlKey: true, target: null }), true);
});

test('zkratka palety a sidebaru se nepletou', () => {
  assert.equal(isPaletteShortcut({ key: 'b', ctrlKey: true }), false);
  assert.equal(isSidebarShortcut({ key: 'k', ctrlKey: true, target: body }), false);
  assert.equal(isPaletteShortcut({ key: 'k', metaKey: true }), true);
});

test('popisek zkratky podle platformy', () => {
  assert.equal(shortcutLabel('b', 'MacIntel'), '⌘B');
  assert.equal(shortcutLabel('k', 'iPad'), '⌘K');
  assert.equal(shortcutLabel('b', 'Linux x86_64'), 'Ctrl+B');
  assert.equal(shortcutLabel('b', 'Win32'), 'Ctrl+B');
  assert.equal(shortcutLabel('b', ''), 'Ctrl+B');
});
