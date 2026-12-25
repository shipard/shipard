import { test } from 'node:test';
import assert from 'node:assert/strict';
import { FRAME_DOCUMENT, PAGE_HEIGHT_MIN_MM, PAGE_HEIGHT_SLACK_MM, pageCss, pageHeightMm, printInFrame } from '../../src/utils/browserPrint.js';

// Tisk přes dialog prohlížeče (#222 U47–U50): rozměr listu a běh nad rámem.

test('výška listu: obsah v milimetrech nahoru na desetinu, s rezervou', () => {
  // 96 px = 25,4 mm
  assert.equal(pageHeightMm(96), 25.4 + PAGE_HEIGHT_SLACK_MM);
  assert.equal(pageHeightMm(377.95), 101);
  assert.equal(pageHeightMm(378), 101.1, 'zlomek desetiny jde nahoru — list nesmí být kratší než obsah');
  assert.equal(pageHeightMm(4000), 1059.4, 'dlouhá účtenka je jeden dlouhý list');
});

test('výška listu má spodní mez a nesmysl ji neshodí', () => {
  assert.equal(pageHeightMm(10), PAGE_HEIGHT_MIN_MM);
  for (const bad of [0, -5, NaN, Infinity, undefined, null, 'abc']) {
    assert.equal(pageHeightMm(bad), PAGE_HEIGHT_MIN_MM);
  }
});

test('styl stránky: list bez okrajů v rozměru účtenky', () => {
  const css = pageCss(58, 113.6);
  assert.match(css, /@page \{ size: 58mm 113\.6mm; margin: 0; \}/);
  assert.match(css, /html, body \{ margin: 0; padding: 0; background: white; \}/);
  assert.doesNotMatch(pageCss(80), /@page/, 'před změřením rozměr listu není');
});

test('kostra dokumentu nenese žádný text zvenku', () => {
  assert.equal(FRAME_DOCUMENT, '<!doctype html><html><head><meta charset="utf-8"></head><body></body></html>');
});

// --- běh nad podvrženým dokumentem ---

function fakeHost({ print = () => {}, failLoad = false } = {}) {
  const log = [];
  const frameWindow = {
    listeners: {},
    addEventListener(name, handler) { this.listeners[name] = handler; },
    requestAnimationFrame(run) { setImmediate(run); },
    focus() { log.push('frame.focus'); },
    print() { log.push('print'); print(frameWindow); },
  };
  const styles = [];
  const frameDoc = {
    title: '',
    documentElement: { lang: '' },
    fonts: { ready: Promise.resolve() },
    head: { append: (style) => styles.push(style) },
    body: { marker: 'body' },
    createElement: () => ({ textContent: '' }),
  };
  const frame = {
    dataset: {},
    style: {},
    attributes: {},
    listeners: {},
    setAttribute(name, value) { this.attributes[name] = value; },
    addEventListener(name, handler) { this.listeners[name] = handler; },
    remove() { log.push('frame.remove'); },
    contentDocument: frameDoc,
    contentWindow: frameWindow,
  };
  const focused = { isConnected: true, focus: () => log.push('element.focus') };
  const host = {
    title: 'Kasa',
    activeElement: focused,
    defaultView: { focus: () => log.push('window.focus') },
    createElement: () => frame,
    body: {
      append() {
        log.push('frame.append');
        setImmediate(() => frame.listeners[failLoad ? 'error' : 'load']());
      },
    },
  };
  return { host, frame, frameDoc, frameWindow, styles, log };
}

const CONTENT = { getBoundingClientRect: () => ({ height: 378 }) };

test('tisk: vlastní dokument, změřený list, název dokumentu a po tisku úklid s fokusem zpět', async () => {
  let titleDuringPrint = null;
  const fake = fakeHost({
    print: (view) => {
      titleDuringPrint = fake.host.title;
      view.listeners.afterprint();
    },
  });
  const rendered = [];

  const result = await printInFrame({
    title: 'IT-PRINT-REC',
    lang: 'cs',
    css: '.shpd-receipt { color: black; }',
    widthMm: 58,
    render: (body) => {
      rendered.push(body);
      return CONTENT;
    },
    destroy: () => fake.log.push('destroy'),
    host: fake.host,
  });

  assert.deepEqual(result, { ok: true });
  assert.deepEqual(rendered, [fake.frameDoc.body], 'obsah jde do těla rámu');
  assert.equal(fake.frame.srcdoc, FRAME_DOCUMENT);
  assert.equal(fake.frameDoc.title, 'IT-PRINT-REC');
  assert.equal(fake.frameDoc.documentElement.lang, 'cs');
  assert.equal(titleDuringPrint, 'IT-PRINT-REC', 'Chrome bere jméno úlohy ze stránky');
  assert.equal(fake.host.title, 'Kasa', 'po tisku má stránka svůj titulek zpět');
  assert.match(fake.styles[0].textContent, /@page \{ size: 58mm 101\.1mm; margin: 0; \}/);
  assert.match(fake.styles[0].textContent, /\.shpd-receipt \{ color: black; \}/);
  assert.deepEqual([fake.frame.dataset.pageWidth, fake.frame.dataset.pageHeight], ['58', '101.1']);
  assert.deepEqual(fake.log, ['frame.append', 'frame.focus', 'print', 'destroy', 'frame.remove', 'window.focus', 'element.focus']);
});

test('prohlížeč, který konec tisku ohlásí později, uklidí až pak — nebo s dalším tiskem', async () => {
  const fake = fakeHost();
  const input = { title: 'A', css: '', widthMm: 80, render: () => CONTENT, host: fake.host };

  assert.deepEqual(await printInFrame(input), { ok: true });
  assert.equal(fake.log.includes('frame.remove'), false, 'dialog je ještě otevřený');
  assert.equal(fake.host.title, 'A');

  // Další tisk předchozí rám uklidí.
  const next = fakeHost({ print: (view) => view.listeners.afterprint() });
  assert.deepEqual(await printInFrame({ ...input, title: 'B', host: next.host }), { ok: true });
  assert.equal(fake.log.includes('frame.remove'), true);
  assert.equal(fake.host.title, 'Kasa');

  // Opožděné ohlášení už nic nedělá.
  const before = fake.log.length;
  fake.frameWindow.listeners.afterprint();
  assert.equal(fake.log.length, before);
});

test('rám se nenačte, není co tisknout nebo tisk spadne: ok false a žádný rám nezůstane', async () => {
  const broken = fakeHost({ failLoad: true });
  assert.deepEqual(await printInFrame({ title: 'A', css: '', widthMm: 80, render: () => CONTENT, host: broken.host }), { ok: false });
  assert.equal(broken.log.includes('print'), false);

  const empty = fakeHost();
  assert.deepEqual(await printInFrame({ title: 'A', css: '', widthMm: 80, render: () => null, host: empty.host }), { ok: false });
  assert.deepEqual(empty.log, ['frame.append', 'frame.remove', 'window.focus', 'element.focus']);
  assert.equal(empty.host.title, 'Kasa');

  const throwing = fakeHost({ print: () => { throw new Error('blocked'); } });
  assert.deepEqual(await printInFrame({ title: 'A', css: '', widthMm: 80, render: () => CONTENT, host: throwing.host }), { ok: false });
  assert.equal(throwing.log.includes('frame.remove'), true);
  assert.equal(throwing.host.title, 'Kasa');
});
