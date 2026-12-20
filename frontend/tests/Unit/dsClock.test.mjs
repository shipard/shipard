import { test } from 'node:test';
import assert from 'node:assert/strict';
import { nowLocalIn, todayIn } from '../../src/utils/dsClock.js';

// Silvestr 23:30 UTC: v Praze už Nový rok, v New Yorku ještě odpoledne.
const NEW_YEAR_EVE = new Date('2026-12-31T23:30:00Z');
// Letní čas: 1. 7. 22:15 UTC = 2. 7. 0:15 v Praze.
const SUMMER_NIGHT = new Date('2026-07-01T22:15:00Z');

const pad = (n) => String(n).padStart(2, '0');
const browserDate = (d) => `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`;
const browserDateTime = (d) => `${browserDate(d)}T${pad(d.getHours())}:${pad(d.getMinutes())}`;

test('todayIn: dnešek v zóně zdroje dat, ne v zóně stroje', () => {
  assert.equal(todayIn('Europe/Prague', NEW_YEAR_EVE), '2027-01-01');
  assert.equal(todayIn('UTC', NEW_YEAR_EVE), '2026-12-31');
  assert.equal(todayIn('America/New_York', NEW_YEAR_EVE), '2026-12-31');
  assert.equal(todayIn('Pacific/Auckland', NEW_YEAR_EVE), '2027-01-01');
});

test('todayIn: letní čas posouvá přelom dne o další hodinu', () => {
  assert.equal(todayIn('Europe/Prague', SUMMER_NIGHT), '2026-07-02');
  assert.equal(todayIn('Europe/London', SUMMER_NIGHT), '2026-07-01');
  // V zimě je Praha UTC+1: 22:15 UTC je tentýž den.
  assert.equal(todayIn('Europe/Prague', new Date('2026-01-15T22:15:00Z')), '2026-01-15');
});

test('nowLocalIn: datum a čas na minuty s nulami, hodiny 00–23', () => {
  assert.equal(nowLocalIn('Europe/Prague', NEW_YEAR_EVE), '2027-01-01T00:30');
  assert.equal(nowLocalIn('America/New_York', NEW_YEAR_EVE), '2026-12-31T18:30');
  assert.equal(nowLocalIn('Europe/Prague', SUMMER_NIGHT), '2026-07-02T00:15');
  // Jednociferný měsíc, den, hodina i minuta; vteřiny se zahazují.
  assert.equal(nowLocalIn('UTC', new Date('2026-03-05T09:07:59Z')), '2026-03-05T09:07');
  // Půlnoc je 00, ne 24.
  assert.equal(nowLocalIn('UTC', new Date('2026-03-05T00:00:00Z')), '2026-03-05T00:00');
});

test('bez zóny platí zóna prohlížeče', () => {
  for (const zone of [null, undefined, '']) {
    assert.equal(todayIn(zone, NEW_YEAR_EVE), browserDate(NEW_YEAR_EVE));
    assert.equal(nowLocalIn(zone, NEW_YEAR_EVE), browserDateTime(NEW_YEAR_EVE));
  }
});

test('neznámá zóna nespadne — zóna prohlížeče', () => {
  assert.equal(todayIn('Nowhere/City', NEW_YEAR_EVE), browserDate(NEW_YEAR_EVE));
  assert.equal(nowLocalIn('Nowhere/City', NEW_YEAR_EVE), browserDateTime(NEW_YEAR_EVE));
});

test('výchozí okamžik je teď', () => {
  assert.match(todayIn('Europe/Prague'), /^\d{4}-\d{2}-\d{2}$/);
  assert.match(nowLocalIn('Europe/Prague'), /^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/);
});

// ── Hodiny na vteřiny a rozdíl proti serveru (#184 U7) ────────────────────

test('nowSecondsIn: čas na vteřiny v zóně zdroje dat, hodiny 00–23', async () => {
  const { nowSecondsIn } = await import('../../src/utils/dsClock.js');
  const moment = new Date('2026-12-31T23:30:07Z');
  assert.equal(nowSecondsIn('Europe/Prague', moment), '00:30:07');
  assert.equal(nowSecondsIn('America/New_York', moment), '18:30:07');
  assert.equal(nowSecondsIn('UTC', new Date('2026-07-01T09:05:00Z')), '09:05:00');
});

test('nowSecondsIn: bez zóny a s neznámou zónou platí zóna prohlížeče', async () => {
  const { nowSecondsIn } = await import('../../src/utils/dsClock.js');
  const moment = new Date('2026-07-01T22:15:42Z');
  const browser = `${pad(moment.getHours())}:${pad(moment.getMinutes())}:${pad(moment.getSeconds())}`;
  assert.equal(nowSecondsIn(null, moment), browser);
  assert.equal(nowSecondsIn('Mars/Olympus_Mons', moment), browser);
});

test('clockDrift: okamžik serveru patří středu dotazu', async () => {
  const { clockDrift } = await import('../../src/utils/dsClock.js');
  // Dotaz trval 200 ms, server odpověděl okamžikem přesně uprostřed.
  assert.deepEqual(clockDrift(10_100, 10_000, 10_200), { driftMs: 0, uncertaintyMs: 100 });
  // Prohlížeč jde o 5 s napřed.
  assert.deepEqual(clockDrift(10_100, 15_000, 15_200), { driftMs: 5000, uncertaintyMs: 100 });
  // Prohlížeč jde o 3 s pozadu.
  assert.deepEqual(clockDrift(10_100, 7_000, 7_200), { driftMs: -3000, uncertaintyMs: 100 });
  // Okamžitá odpověď: nejistota nula.
  assert.deepEqual(clockDrift(500, 500, 500), { driftMs: 0, uncertaintyMs: 0 });
});

test('clockDrift: bez čísel a s odpovědí před dotazem rozdíl určit nejde', async () => {
  const { clockDrift } = await import('../../src/utils/dsClock.js');
  assert.equal(clockDrift(undefined, 1, 2), null);
  assert.equal(clockDrift(NaN, 1, 2), null);
  assert.equal(clockDrift('1000', 1, 2), null);
  assert.equal(clockDrift(1000, 2000, 1000), null);
});

test('describeDrift: pod vteřinu a pod nejistotu měření jsou hodiny shodné', async () => {
  const { describeDrift } = await import('../../src/utils/dsClock.js');
  assert.deepEqual(describeDrift(null), { kind: 'unknown', seconds: 0 });
  assert.deepEqual(describeDrift({ driftMs: 400, uncertaintyMs: 50 }), { kind: 'inSync', seconds: 0 });
  assert.deepEqual(describeDrift({ driftMs: -999, uncertaintyMs: 0 }), { kind: 'inSync', seconds: 0 });
  // Pomalý dotaz: 2 s rozdílu se ztrácí v nejistotě 3 s.
  assert.deepEqual(describeDrift({ driftMs: 2000, uncertaintyMs: 3000 }), { kind: 'inSync', seconds: 0 });
});

test('describeDrift: napřed a pozadu v celých vteřinách', async () => {
  const { describeDrift } = await import('../../src/utils/dsClock.js');
  assert.deepEqual(describeDrift({ driftMs: 5400, uncertaintyMs: 100 }), { kind: 'ahead', seconds: 5 });
  assert.deepEqual(describeDrift({ driftMs: -90_000, uncertaintyMs: 100 }), { kind: 'behind', seconds: 90 });
  assert.deepEqual(describeDrift({ driftMs: 1000, uncertaintyMs: 0 }), { kind: 'ahead', seconds: 1 });
  // Vlastní práh.
  assert.deepEqual(describeDrift({ driftMs: 1500, uncertaintyMs: 0 }, 2000), { kind: 'inSync', seconds: 0 });
});
