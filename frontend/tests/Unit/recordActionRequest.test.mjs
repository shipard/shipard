import { test } from 'node:test';
import assert from 'node:assert/strict';
import {
  actionResultWindow, applyActionResult, clientErrors, dialogFields, errorTarget, errorText, initialValues, isInvalid,
  requestBody, requestValues, resultContent, responseErrors, resultLevel,
} from '../../src/components/viewer/recordActionRequest.js';

// Dialog se všemi typy polí (#172 D13) — stejný jako fixtura backendu.
const FIELDS = [
  { id: 'info', type: 'notice', text: 'Nahradí stávající certifikát.' },
  { id: 'title', type: 'text', label: 'Název', required: true, default: 'Hlavní' },
  { id: 'note', type: 'textarea', label: 'Poznámka', required: false },
  { id: 'password', type: 'password', label: 'Heslo', required: true },
  { id: 'copies', type: 'number', label: 'Kopie', required: false, default: 1, min: 1, max: 5 },
  { id: 'validFrom', type: 'date', label: 'Platí od', required: false, default: 'now' },
  { id: 'paidAt', type: 'datetime', label: 'Čas platby', required: true, default: 'now' },
  { id: 'notify', type: 'checkbox', label: 'Upozornit', required: false, default: true },
  { id: 'mode', type: 'select', label: 'Režim', required: true, default: 'test',
    options: [{ value: 'test', label: 'Test' }, { value: 2, label: 'Ostrý' }] },
  { id: 'certificate', type: 'file', label: 'Certifikát', required: true, accept: '.p12', maxBytes: 2048 },
];

// 5. 3. 2026 9:07 místního času — jednociferný měsíc, den, hodina i minuta.
const NOW = new Date(2026, 2, 5, 9, 7, 30);

class FakeFormData {
  constructor() { this.parts = []; }
  append(name, value) { this.parts.push([name, value]); }
}

const translate = (code) => `<${code}>`;

test('dialogFields: pole dialogu, akce bez dialogu žádná', () => {
  assert.deepEqual(dialogFields({ dialog: { fields: FIELDS } }), FIELDS);
  assert.deepEqual(dialogFields({ dialog: null }), []);
  assert.deepEqual(dialogFields({ dialog: {} }), []);
  assert.deepEqual(dialogFields(null), []);
});

test('initialValues: výchozí hodnoty, "now" = teď, soubor a hláška bez hodnoty', () => {
  assert.deepEqual(initialValues(FIELDS, NOW), {
    title: 'Hlavní',
    note: '',
    password: '',
    copies: 1,
    validFrom: '2026-03-05',
    paidAt: '2026-03-05T09:07',
    notify: true,
    mode: 'test',
  });
});

// #179 D7: "now" je teď v zóně zdroje dat — server hodnotu bez posunu čte
// jako místní čas zdroje dat. Silvestr 23:30 UTC je v Praze už Nový rok.
test('initialValues: "now" v zóně zdroje dat, ne prohlížeče', () => {
  const fields = [
    { id: 'validFrom', type: 'date', default: 'now' },
    { id: 'paidAt', type: 'datetime', default: 'now' },
  ];
  const now = new Date('2026-12-31T23:30:00Z');

  assert.deepEqual(initialValues(fields, now, 'Europe/Prague'), { validFrom: '2027-01-01', paidAt: '2027-01-01T00:30' });
  assert.deepEqual(initialValues(fields, now, 'America/New_York'), { validFrom: '2026-12-31', paidAt: '2026-12-31T18:30' });
  // Bez zóny (starší server) zóna prohlížeče.
  assert.deepEqual(initialValues(fields, NOW), { validFrom: '2026-03-05', paidAt: '2026-03-05T09:07' });
});

test('initialValues: bez výchozích hodnot prázdné; pevné datum zůstává', () => {
  const fields = [
    { id: 'a', type: 'text' },
    { id: 'b', type: 'number' },
    { id: 'c', type: 'date', default: '2026-01-31' },
    { id: 'd', type: 'datetime' },
    { id: 'e', type: 'checkbox' },
    { id: 'f', type: 'select', options: [] },
    { id: 'g', type: 'password', default: 'nikdy' },
  ];
  assert.deepEqual(initialValues(fields, NOW), { a: '', b: null, c: '2026-01-31', d: '', e: false, f: null, g: '' });
});

test('clientErrors: povinná pole a velikost souboru', () => {
  const values = initialValues(FIELDS, NOW);
  assert.deepEqual(clientErrors(FIELDS, values, {}), { password: 'required', certificate: 'required' });

  const filled = { ...values, password: 'x' };
  assert.deepEqual(clientErrors(FIELDS, filled, { certificate: { size: 2048 } }), {}, 'přesně na limitu projde');
  assert.deepEqual(clientErrors(FIELDS, filled, { certificate: { size: 2049 } }), { certificate: 'file_too_large' });
});

test('clientErrors: text z mezer je prázdný, heslo z mezer ne; checkbox se nevyžaduje', () => {
  const fields = [
    { id: 'title', type: 'text', required: true },
    { id: 'password', type: 'password', required: true },
    { id: 'agree', type: 'checkbox', required: true },
    { id: 'copies', type: 'number', required: true },
    { id: 'mode', type: 'select', required: true },
    { id: 'file', type: 'file', required: false, maxBytes: 10 },
  ];
  assert.deepEqual(
    clientErrors(fields, { title: '   ', password: '   ', agree: false, copies: null, mode: null }, {}),
    { title: 'required', copies: 'required', mode: 'required' },
  );
  assert.deepEqual(clientErrors(fields, { title: 'a', password: 'b', copies: 0, mode: 2 }, {}), {}, 'nula je vyplněná');
});

test('requestValues: jen pole s hodnotou, prázdné jako null, checkbox vždy bool', () => {
  const values = { ...initialValues(FIELDS, NOW), note: '  ', password: ' p ', copies: null, extra: 'pryč' };
  assert.deepEqual(requestValues(FIELDS, values), {
    title: 'Hlavní',
    note: null,
    password: ' p ',
    copies: null,
    validFrom: '2026-03-05',
    paidAt: '2026-03-05T09:07',
    notify: true,
    mode: 'test',
  });
  assert.deepEqual(requestValues([{ id: 'n', type: 'checkbox' }], {}), { n: false });
});

test('requestBody: bez souboru JSON {values}', () => {
  const body = requestBody(FIELDS, initialValues(FIELDS, NOW), {}, FakeFormData);
  assert.ok(!(body instanceof FakeFormData));
  assert.deepEqual(Object.keys(body), ['values']);
  assert.equal(body.values.title, 'Hlavní');
  assert.ok(!('certificate' in body.values), 'soubor mezi hodnoty nepatří');

  assert.deepEqual(requestBody([], {}, {}, FakeFormData), { values: {} }, 'akce bez dialogu');
});

test('requestBody: potvrzení jde vedle hodnot, ne mezi ně (#225 D23)', () => {
  const body = requestBody(FIELDS, initialValues(FIELDS, NOW), {}, FakeFormData, 'confirm_ab12');
  assert.deepEqual(Object.keys(body), ['values', 'confirm']);
  assert.equal(body.confirm, 'confirm_ab12');
  assert.ok(!('confirm_ab12' in body.values) && !('confirm' in body.values));

  for (const none of [null, undefined, '', true, 7]) {
    assert.deepEqual(Object.keys(requestBody(FIELDS, initialValues(FIELDS, NOW), {}, FakeFormData, none)), ['values']);
  }

  const multipart = requestBody(FIELDS, initialValues(FIELDS, NOW), { certificate: { size: 10 } }, FakeFormData, 'confirm_ab12');
  assert.deepEqual(multipart.parts.map(([name]) => name), ['values', 'confirm', 'files[certificate]']);
  assert.equal(multipart.parts[1][1], 'confirm_ab12');
  assert.ok(!('confirm' in JSON.parse(multipart.parts[0][1])));
});

test('requestBody: se souborem multipart — values jako JSON a files[<id>]', () => {
  const file = { name: 'cert.p12', size: 10 };
  const body = requestBody(FIELDS, initialValues(FIELDS, NOW), { certificate: file, other: { size: 1 } }, FakeFormData);

  assert.ok(body instanceof FakeFormData);
  assert.deepEqual(body.parts.map(([name]) => name), ['values', 'files[certificate]']);
  assert.equal(JSON.parse(body.parts[0][1]).paidAt, '2026-03-05T09:07');
  assert.equal(body.parts[1][1], file);
});

test('isInvalid: jen 422 RECORD_ACTION_INVALID', () => {
  assert.equal(isInvalid({ success: false, error: { code: 'RECORD_ACTION_INVALID' } }), true);
  assert.equal(isInvalid({ success: false, error: { code: 'RECORD_ACTION_NOT_AVAILABLE' } }), false);
  assert.equal(isInvalid({ success: true, data: {} }), false);
  assert.equal(isInvalid(null), false);
});

test('responseErrors: chyby k polím, zbytek nad pole', () => {
  const result = {
    success: false,
    error: {
      code: 'RECORD_ACTION_INVALID',
      details: [
        { field: 'title', code: 'required', message: 'This field is required' },
        { field: 'password', code: 'invalid', message: 'Heslo k certifikátu nesedí.' },
        { field: 'password', code: 'required', message: 'druhá chyba téhož pole se nezobrazí' },
        { field: 'certificate', code: 'file_too_large', message: 'The file is too large' },
        { field: '_form', code: 'invalid', message: 'Certifikát nejde uložit.' },
        { field: 'gone', code: 'required', message: 'This field is required' },
        { field: 'info', code: 'invalid', message: 'Chyba u hlášky patří nad pole.' },
        { field: 'mode', code: 'brand_new_code', message: 'Server text' },
        { field: 'copies', code: 'out_of_range' },
        null,
      ],
    },
  };

  assert.deepEqual(responseErrors(result, FIELDS, translate), {
    fields: {
      title: '<required>',
      password: 'Heslo k certifikátu nesedí.',
      certificate: '<file_too_large>',
      mode: 'Server text',
      copies: '<out_of_range>',
    },
    form: ['Certifikát nejde uložit.', '<required>', 'Chyba u hlášky patří nad pole.'],
  });
});

test('responseErrors: bez detailů nic; akce bez dialogu má vše nad poli', () => {
  assert.deepEqual(responseErrors({ success: false, error: { code: 'RECORD_ACTION_INVALID' } }, FIELDS, translate), { fields: {}, form: [] });
  assert.deepEqual(
    responseErrors({ error: { details: [{ field: 'password', code: 'invalid', message: 'Nejde to.' }] } }, [], translate),
    { fields: {}, form: ['Nejde to.'] },
  );
});

test('errorText: překládá jen známé kódy obecné validace', () => {
  assert.equal(errorText('required', translate), '<required>');
  assert.equal(errorText('invalid', translate), null, 'text chyby z akce dává server');
  assert.equal(errorText(undefined, translate), null);
  assert.equal(errorText('required', () => null), null);
});

test('resultLevel: neznámá úroveň je success', () => {
  assert.equal(resultLevel({ level: 'warning' }), 'warning');
  assert.equal(resultLevel({ level: 'info' }), 'info');
  assert.equal(resultLevel({ level: 'danger' }), 'success');
  assert.equal(resultLevel(null), 'success');
});

// Po úspěšné akci záznamu se stavový řádek obnoví hned (#185 D60) — akce
// mohla spustit úlohu na pozadí. Platí pro každou akci, i bez zprávy.
function recordedEffects() {
  const calls = [];
  return {
    calls,
    effects: {
      notify: (message, options) => calls.push(['notify', message, options]),
      showResult: (result) => calls.push(['showResult', result]),
      refreshView: () => calls.push(['refreshView']),
      refreshStatus: () => calls.push(['refreshStatus']),
    },
  };
}

test('applyActionResult: oznámení, obnova pohledu a hned i stavového řádku', () => {
  const { calls, effects } = recordedEffects();
  applyActionResult({ message: 'Načítání snímku běží na pozadí.', level: 'success' }, effects);

  assert.deepEqual(calls, [
    ['notify', 'Načítání snímku běží na pozadí.', { level: 'success' }],
    ['refreshView'],
    ['refreshStatus'],
  ]);
});

test('applyActionResult: úroveň zprávy jde z výsledku akce', () => {
  const { calls, effects } = recordedEffects();
  applyActionResult({ message: 'Spojení funguje.', level: 'info' }, effects);
  assert.deepEqual(calls[0], ['notify', 'Spojení funguje.', { level: 'info' }]);
});

test('applyActionResult: bez zprávy se neoznamuje, obnovuje se vždy', () => {
  for (const data of [{}, { message: '' }, null, undefined]) {
    const { calls, effects } = recordedEffects();
    applyActionResult(data, effects);
    assert.deepEqual(calls, [['refreshView'], ['refreshStatus']]);
  }
});

// ── výsledek s obsahem (#220 D7) ─────────────────────────────────────────

const LINK_RESULT = {
  message: 'Odkaz platí 7 dní a jde použít jednou.',
  level: 'warning',
  content: [
    { type: 'code', text: 'https://firma.example.test/app/?auth_action=invite&token=abc', copy: true },
    { type: 'hint', text: 'Po zavření okna už odkaz nepůjde zobrazit.' },
  ],
};

test('applyActionResult: s obsahem okno výsledku místo oznámení, obnova beze změny', () => {
  const { calls, effects } = recordedEffects();
  applyActionResult(LINK_RESULT, effects, { id: 'core.system.createInvitationLink', label: 'Vytvořit odkaz pozvánky' });

  assert.deepEqual(calls, [
    ['showResult', {
      title: 'Vytvořit odkaz pozvánky',
      message: 'Odkaz platí 7 dní a jde použít jednou.',
      level: 'warning',
      content: LINK_RESULT.content,
    }],
    ['refreshView'],
    ['refreshStatus'],
  ]);
});

test('applyActionResult: prázdný obsah je výsledek bez obsahu — oznámení', () => {
  for (const content of [[], null, 'text', [null, 'text', []]]) {
    const { calls, effects } = recordedEffects();
    applyActionResult({ message: 'Hotovo.', level: 'success', content }, effects, { label: 'Akce' });
    assert.deepEqual(calls, [['notify', 'Hotovo.', { level: 'success' }], ['refreshView'], ['refreshStatus']]);
  }
});

test('actionResultWindow: bez obsahu žádné okno', () => {
  assert.equal(actionResultWindow({ message: 'Hotovo.', level: 'success' }, { label: 'Akce' }), null);
  assert.equal(actionResultWindow(null), null);
});

test('actionResultWindow: titulek z popisku akce, neznámá úroveň je success', () => {
  const content = [{ type: 'text', text: 'Obsah' }];
  assert.deepEqual(actionResultWindow({ message: 'Hotovo.', level: 'danger', content }, { label: 'Akce' }), {
    title: 'Akce', message: 'Hotovo.', level: 'success', content,
  });
  assert.deepEqual(actionResultWindow({ content }), { title: '', message: '', level: 'success', content });
});

test('resultContent: jen bloky', () => {
  assert.deepEqual(resultContent({ content: [{ type: 'text' }, null, 'x', [], { type: 'code' }] }), [
    { type: 'text' }, { type: 'code' },
  ]);
  assert.deepEqual(resultContent({}), []);
});

test('errorTarget: první pole s chybou v pořadí dialogu, ne v pořadí chyb', () => {
  // Chyby přišly v jiném pořadí, než jsou pole v dialogu.
  assert.deepEqual(errorTarget(FIELDS, { certificate: 'x', notify: 'y', password: 'z' }, []), { field: 'password' });
  assert.deepEqual(errorTarget(FIELDS, { notify: 'Potvrď změnu.' }, []), { field: 'notify' }, 'i zaškrtávátko');
  assert.deepEqual(errorTarget(FIELDS, { notify: 'y' }, ['Mimo pole']), { field: 'notify' }, 'pole má přednost před chybou mimo pole');
});

test('errorTarget: chyba mimo pole vede na začátek, bez chyby nikam', () => {
  assert.deepEqual(errorTarget(FIELDS, {}, ['Rozsah nejde nastavit.']), { form: true });
  assert.deepEqual(errorTarget(FIELDS, { unknown: 'x' }, ['x']), { form: true }, 'pole, které dialog nemá, se nepočítá');
  assert.deepEqual(errorTarget(FIELDS, { info: 'x' }, []), null, '`notice` hodnotu ani chybu nemá');
  assert.equal(errorTarget(FIELDS, {}, []), null);
  assert.equal(errorTarget([], {}), null);
});
