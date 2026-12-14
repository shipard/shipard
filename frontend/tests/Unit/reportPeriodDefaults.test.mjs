import { test } from 'node:test';
import assert from 'node:assert/strict';
import { defaultPeriod, defaultVatPeriod } from '../../src/utils/reportPeriodDefaults.js';
import { todayIn } from '../../src/utils/dsClock.js';

const YEARS = [{ name: '2025', months: 12 }, { name: '2026', months: 12 }, { name: '2027', months: 12 }];

test('defaultPeriod: minulý měsíc běžícího roku', () => {
  assert.deepEqual(defaultPeriod(YEARS, '2026-07-15'), { fiscalYear: '2026', monthFrom: 6, monthTo: 6 });
  assert.deepEqual(defaultPeriod(YEARS, '2026-12-31'), { fiscalYear: '2026', monthFrom: 11, monthTo: 11 });
});

test('defaultPeriod: v lednu leden běžícího roku', () => {
  assert.deepEqual(defaultPeriod(YEARS, '2027-01-01'), { fiscalYear: '2027', monthFrom: 1, monthTo: 1 });
});

test('defaultPeriod: bez běžícího roku poslední měsíc posledního staršího', () => {
  const years = [{ name: '2024', months: 12 }, { name: '2025', months: 12 }];
  assert.deepEqual(defaultPeriod(years, '2026-07-15'), { fiscalYear: '2025', monthFrom: 12, monthTo: 12 });
  // Jen budoucí roky: poslední z nich.
  assert.deepEqual(defaultPeriod([{ name: '2030', months: 12 }], '2026-07-15'), { fiscalYear: '2030', monthFrom: 12, monthTo: 12 });
  assert.equal(defaultPeriod([], '2026-07-15'), null);
  assert.equal(defaultPeriod(null, '2026-07-15'), null);
});

test('defaultPeriod: report bez měsíční granularity dostane nejmenší období s tím měsícem', () => {
  assert.deepEqual(defaultPeriod(YEARS, '2026-06-15', ['quarter', 'year']), { fiscalYear: '2026', monthFrom: 4, monthTo: 6 });
});

// Přelom roku: 31. 12. 23:30 UTC je v Praze 1. 1. — výchozí období je už z nového roku.
test('defaultPeriod: dnešek v zóně zdroje dat rozhoduje o roce', () => {
  const now = new Date('2026-12-31T23:30:00Z');
  assert.deepEqual(defaultPeriod(YEARS, todayIn('Europe/Prague', now)), { fiscalYear: '2027', monthFrom: 1, monthTo: 1 });
  assert.deepEqual(defaultPeriod(YEARS, todayIn('America/New_York', now)), { fiscalYear: '2026', monthFrom: 11, monthTo: 11 });
});

const REGISTRATIONS = [
  { id: 1, name: 'CZ', periods: [] },
  {
    id: 2,
    name: 'CZ 2',
    periods: [
      { id: 11, type: 'return', name: '11/2026', dateBegin: '2026-11-01', dateEnd: '2026-11-30' },
      { id: 12, type: 'return', name: '12/2026', dateBegin: '2026-12-01', dateEnd: '2026-12-31' },
      { id: 13, type: 'return', name: '1/2027', dateBegin: '2027-01-01', dateEnd: '2027-01-31' },
      { id: 21, type: 'cs', name: '12/2026', dateBegin: '2026-12-01', dateEnd: '2026-12-31' },
    ],
  },
];

test('defaultVatPeriod: poslední uzavřená instance typu první registrace, která nějakou má', () => {
  assert.deepEqual(defaultVatPeriod(REGISTRATIONS, 'return', '2026-12-15'), { period: 11 });
  assert.deepEqual(defaultVatPeriod(REGISTRATIONS, 'cs', '2027-02-01'), { period: 21 });
  // Žádná uzavřená: poslední existující.
  assert.deepEqual(defaultVatPeriod(REGISTRATIONS, 'return', '2026-01-01'), { period: 13 });
  assert.equal(defaultVatPeriod(REGISTRATIONS, 'rs', '2026-12-15'), null);
  assert.equal(defaultVatPeriod([], 'return', '2026-12-15'), null);
});

// Prosinec je uzavřený až 1. 1. místního času — v Praze už ano, v New Yorku ještě ne.
test('defaultVatPeriod: uzavřenost období se měří dnešním dnem v zóně zdroje dat', () => {
  const now = new Date('2026-12-31T23:30:00Z');
  assert.deepEqual(defaultVatPeriod(REGISTRATIONS, 'return', todayIn('Europe/Prague', now)), { period: 12 });
  assert.deepEqual(defaultVatPeriod(REGISTRATIONS, 'return', todayIn('America/New_York', now)), { period: 11 });
});
