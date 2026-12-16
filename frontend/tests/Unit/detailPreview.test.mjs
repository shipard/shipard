import { test } from 'node:test';
import assert from 'node:assert/strict';
import {
  isPreviewable,
  previewGroups,
  previewModel,
  previewState,
  formPreviewSource,
  wantsFormPreview,
  canSplit,
  withoutAttachmentGrids,
} from '../../src/components/viewer/detailPreview.js';

const pdf = (id, name = `f${id}.pdf`) => ({ id, name, mime_type: 'application/pdf', file_size: 10 });
const png = (id, name = `f${id}.png`) => ({ id, name, mime_type: 'image/png', file_size: 10 });
const xml = (id, name = `f${id}.isdoc`) => ({ id, name, mime_type: 'application/xml', file_size: 10 });

const overviewTab = { id: 'overview', content: { type: 'properties', groups: [] } };

test('isPreviewable: PDF a obrázky ano, ostatní ne', () => {
  assert.equal(isPreviewable('application/pdf'), true);
  assert.equal(isPreviewable('image/png'), true);
  assert.equal(isPreviewable('image/jpeg'), true);
  assert.equal(isPreviewable('application/xml'), false);
  assert.equal(isPreviewable('message/rfc822'), false);
  assert.equal(isPreviewable(''), false);
  assert.equal(isPreviewable(null), false);
  assert.equal(isPreviewable(undefined), false);
});

test('previewGroups: přílohy v Přehledu jdou z detail.attachments.groups', () => {
  const groups = [{ kind: 'record', attachments: [pdf(1)] }];
  const detail = { tabs: [overviewTab], attachments: { groups } };
  assert.deepEqual(previewGroups(detail), groups);
});

test('previewGroups: přílohy v obsahu = bloky attachment-grid prvního tabu, i v composite', () => {
  const detail = {
    tabs: [
      {
        id: 'content',
        content: {
          type: 'composite',
          blocks: [
            { type: 'text', text: 'Dobrý den' },
            { type: 'attachment-grid', title: 'Přílohy', attachments: [pdf(1)] },
            { type: 'composite', blocks: [{ type: 'attachment-grid', attachments: [png(2)] }] },
          ],
        },
      },
      { id: 'other', content: { type: 'attachment-grid', attachments: [pdf(9)] } },
    ],
  };
  assert.deepEqual(previewGroups(detail), [
    { kind: 'record', attachments: [pdf(1)] },
    { kind: 'record', attachments: [png(2)] },
  ]);
});

test('previewGroups: blok attachment-grid přímo jako obsah prvního tabu', () => {
  const detail = { tabs: [{ id: 'content', content: { type: 'attachment-grid', attachments: [pdf(1)] } }] };
  assert.deepEqual(previewGroups(detail), [{ kind: 'record', attachments: [pdf(1)] }]);
});

test('previewGroups: viewer s tabem Přílohy se nerozděluje', () => {
  const detail = {
    tabs: [overviewTab, { id: 'attachments', content: { type: 'attachments' } }],
    attachments: { groups: [{ kind: 'record', attachments: [pdf(1)] }] },
  };
  assert.deepEqual(previewGroups(detail), []);
  assert.equal(canSplit(detail), false);
});

test('previewGroups: detail bez příloh a prázdný detail', () => {
  assert.deepEqual(previewGroups({ tabs: [overviewTab] }), []);
  assert.deepEqual(previewGroups({ tabs: [overviewTab], attachments: { groups: [] } }), []);
  assert.deepEqual(previewGroups(null), []);
  assert.deepEqual(previewGroups(undefined), []);
  assert.equal(canSplit(null), false);
});

test('previewModel: skupiny mail před record, i když server pošle record první (D170)', () => {
  const record = { kind: 'record', attachments: [pdf(1)] };
  const mail = { kind: 'mail', message_ndx: 7, attachments: [pdf(2)] };
  const { items } = previewModel([record, mail]);
  assert.deepEqual(items.map((item) => item.id), [2, 1]);
  assert.equal(items[0].group, mail);
  assert.equal(items[1].group, record);
});

test('previewModel: PDF a obrázek do náhledu, XML mezi ostatní — v obou skupinách', () => {
  const mail = { kind: 'mail', message_ndx: 7, attachments: [xml(1), pdf(2), png(3)] };
  const record = { kind: 'record', attachments: [pdf(4), xml(5)] };
  const { items, others } = previewModel([mail, record]);
  // Uvnitř skupiny pořadí ze serveru, skupiny za sebou.
  assert.deepEqual(items.map((item) => item.id), [2, 3, 4]);
  assert.deepEqual(others.map((att) => att.id), [1, 5]);
  // Položka nese údaje přílohy beze změny.
  assert.equal(items[0].name, 'f2.pdf');
  assert.equal(items[0].mime_type, 'application/pdf');
});

test('previewModel: dvě zprávy drží pořadí ze serveru', () => {
  const first = { kind: 'mail', message_ndx: 7, attachments: [pdf(1)] };
  const second = { kind: 'mail', message_ndx: 8, attachments: [pdf(2)] };
  const { items } = previewModel([{ kind: 'record', attachments: [pdf(3)] }, first, second]);
  assert.deepEqual(items.map((item) => item.id), [1, 2, 3]);
});

test('previewModel: stejná příloha dvakrát se bere jednou, prázdné vstupy', () => {
  const { items } = previewModel([
    { kind: 'mail', attachments: [pdf(1)] },
    { kind: 'record', attachments: [pdf(1), pdf(2)] },
    null,
    { kind: 'record' },
  ]);
  assert.deepEqual(items.map((item) => item.id), [1, 2]);
  assert.deepEqual(previewModel([]), { items: [], others: [] });
  assert.deepEqual(previewModel(null), { items: [], others: [] });
});

test('canSplit: jen ISDOC nebo eml → nic k náhledu', () => {
  const detail = {
    tabs: [overviewTab],
    attachments: { groups: [{ kind: 'mail', message_ndx: 7, attachments: [xml(1)] }] },
  };
  assert.equal(canSplit(detail), false);
  detail.attachments.groups.push({ kind: 'record', attachments: [png(2)] });
  assert.equal(canSplit(detail), true);
});

test('withoutAttachmentGrids: blok zmizí z composite celý, ostatní bloky zůstávají tytéž', () => {
  const body = { type: 'text', text: 'Dobrý den' };
  const tech = { type: 'properties', groups: [] };
  const content = {
    type: 'composite',
    blocks: [body, { type: 'attachment-grid', title: 'Přílohy', attachments: [pdf(1)] }, tech],
  };
  const result = withoutAttachmentGrids(content);
  assert.equal(result.type, 'composite');
  assert.equal(result.blocks.length, 2);
  assert.equal(result.blocks[0], body);
  assert.equal(result.blocks[1], tech);
  // Původní obsah se nemění.
  assert.equal(content.blocks.length, 3);
});

test('withoutAttachmentGrids: vnořený composite a composite, ze kterého nic nezbylo', () => {
  const body = { type: 'text', text: 'Dobrý den' };
  const nested = { type: 'composite', blocks: [{ type: 'attachment-grid', attachments: [] }] };
  const result = withoutAttachmentGrids({ type: 'composite', blocks: [body, nested] });
  assert.deepEqual(result, { type: 'composite', blocks: [body] });

  assert.equal(withoutAttachmentGrids({ type: 'attachment-grid', attachments: [] }), null);
  assert.equal(withoutAttachmentGrids(nested), null);
});

test('withoutAttachmentGrids: obsah bez mřížky příloh se vrací tentýž', () => {
  const properties = { type: 'properties', groups: [] };
  const composite = { type: 'composite', blocks: [properties, { type: 'composite', blocks: [] }] };
  assert.equal(withoutAttachmentGrids(properties), properties);
  assert.equal(withoutAttachmentGrids(composite), composite);
  assert.equal(withoutAttachmentGrids({ type: 'attachments' }).type, 'attachments');
  assert.equal(withoutAttachmentGrids(null), null);
  assert.equal(withoutAttachmentGrids(undefined), undefined);
});

// --- Rozložení a formulář (#202 D165, U8, U10, U12) -------------------------

test('previewState: rozdělí se jen široký hostitel s přílohou k zobrazení', () => {
  const model = previewModel([{ kind: 'record', attachments: [pdf(1)] }]);
  assert.deepEqual(previewState(true, model, false), { split: true, offer: false });
  assert.deepEqual(previewState(false, model, false), { split: false, offer: false });
  assert.deepEqual(previewState(true, previewModel([]), false), { split: false, offer: false });
  // Jen soubory, které zobrazit nejdou — rozložení jako bez náhledu.
  const onlyOthers = previewModel([{ kind: 'record', attachments: [xml(2)] }]);
  assert.deepEqual(previewState(true, onlyOthers, false), { split: false, offer: false });
});

test('previewState: skrytý náhled se nabízí zpět, jen když by šel ukázat', () => {
  const model = previewModel([{ kind: 'mail', attachments: [png(1)] }]);
  assert.deepEqual(previewState(true, model, true), { split: false, offer: true });
  assert.deepEqual(previewState(false, model, true), { split: false, offer: false });
  assert.deepEqual(previewState(true, previewModel([]), true), { split: false, offer: false });
});

test('previewState: chybějící model ani šířka nejsou chyba', () => {
  assert.deepEqual(previewState(true, null, false), { split: false, offer: false });
  assert.deepEqual(previewState(undefined, { items: [pdf(1)] }, false), { split: false, offer: false });
});

test('formPreviewSource: vlastní záznam jen s povoleným náhledem a existujícím záznamem', () => {
  const def = { attachment_preview: true };
  assert.deepEqual(formPreviewSource(def, 'docs_core_heads', 7), { table: 'docs_core_heads', id: 7 });
  assert.equal(formPreviewSource(def, 'docs_core_heads', null), null, 'nový záznam přílohy na serveru nemá');
  assert.equal(formPreviewSource(def, 'docs_core_heads', undefined), null);
  assert.equal(formPreviewSource({}, 'docs_core_heads', 7), null);
  assert.equal(formPreviewSource({ attachment_preview: false }, 'docs_core_heads', 7), null);
  assert.equal(formPreviewSource(null, 'docs_core_heads', 7), null, 'definice ještě není načtená');
});

test('formPreviewSource: zděděný zdroj má přednost a nezávisí na definici ani na záznamu', () => {
  const parent = { table: 'docs_core_heads', id: 7 };
  // Dialog řádku: definice řádku náhled nemá, nový řádek nemá id.
  assert.deepEqual(formPreviewSource({}, 'docs_core_rows', null, parent), parent);
  assert.deepEqual(formPreviewSource(null, 'docs_core_rows', 31, parent), parent, 'zdroj je znám před načtením definice');
  // Řádek řádku dědí zdroj dokladu, ne svůj záznam.
  assert.deepEqual(formPreviewSource({ attachment_preview: true }, 'docs_core_rows', 31, parent), parent);
  assert.notEqual(formPreviewSource({}, 'docs_core_rows', 31, parent), parent, 'vrací kopii');
});

test('formPreviewSource: neúplný zděděný zdroj se nepočítá', () => {
  const def = { attachment_preview: true };
  assert.equal(formPreviewSource({}, 'docs_core_rows', 31, { table: 'docs_core_heads', id: null }), null);
  assert.equal(formPreviewSource({}, 'docs_core_rows', 31, { table: '', id: 7 }), null);
  assert.deepEqual(formPreviewSource(def, 'base_persons', 5, null), { table: 'base_persons', id: 5 });
});

test('wantsFormPreview: zdroj náhledu a široký formulář', () => {
  const source = { table: 'docs_core_heads', id: 7 };
  assert.equal(wantsFormPreview(source, true), true);
  assert.equal(wantsFormPreview(source, false), false, 'úzký formulář se na přílohy neptá');
  assert.equal(wantsFormPreview(source, undefined), false);
});

test('wantsFormPreview: formulář bez zdroje náhled nemá', () => {
  assert.equal(wantsFormPreview(null, true), false);
  assert.equal(wantsFormPreview(undefined, true), false);
});
