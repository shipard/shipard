import { test } from 'node:test';
import assert from 'node:assert/strict';
import {
  initialFilterValues,
  supportedFilters,
  offeredFilters,
  placementOf,
  parsePeriodValue,
  formatPeriodValue,
} from '../../src/utils/viewerFilters.js';

const defs = [
  { id: 'fiscal_year', type: 'select', default: 3, options: [{ value: 3, label: '2026' }] },
  { id: 'fiscal_month', type: 'select', parentFilter: 'fiscal_year', options: [] },
  { id: 'partner', type: 'text' },
  { id: 'only_open', type: 'checkbox', default: '1' },
  { id: 'legacy', type: 'enum', default: 'x' },
];

test('defaults of supported filters, coerced to strings', () => {
  assert.deepEqual(initialFilterValues(defs, null), { fiscal_year: '3', only_open: '1' });
});

test('empty or missing default is ignored', () => {
  const values = initialFilterValues([
    { id: 'a', type: 'text', default: '' },
    { id: 'b', type: 'text', default: null },
    { id: 'c', type: 'text' },
  ], null);
  assert.deepEqual(values, {});
});

test('pending filters win over defaults and add their own keys', () => {
  const values = initialFilterValues(defs, { fiscal_year: 1, partner: 'AKIMA' });
  assert.deepEqual(values, { fiscal_year: '1', only_open: '1', partner: 'AKIMA' });
});

test('pending with empty value clears a default', () => {
  assert.deepEqual(initialFilterValues(defs, { only_open: '' }), { fiscal_year: '3' });
});

test('default of dependent select applies only when parent has a value', () => {
  const dependent = [
    { id: 'year', type: 'select', options: [] },
    { id: 'month', type: 'select', parentFilter: 'year', default: '15', options: [] },
  ];
  assert.deepEqual(initialFilterValues(dependent, null), {});
  assert.deepEqual(initialFilterValues(dependent, { year: '3' }), { year: '3', month: '15' });
});

test('unsupported filter types are dropped from defs and defaults', () => {
  assert.deepEqual(supportedFilters(defs).map(f => f.id), ['fiscal_year', 'fiscal_month', 'partner', 'only_open']);
  assert.deepEqual(initialFilterValues([{ id: 'legacy', type: 'enum', default: 'x' }], null), {});
});

// ── Umístění a období (#213 U1, U2) ──────────────────────────────────────

const fiscalYears = [
  { id: 7, name: '2026', months: 12 },
  { id: 5, name: '2025', months: 9 },
];

test('placement defaults to more, unknown value too', () => {
  assert.equal(placementOf({ id: 'a' }), 'more');
  assert.equal(placementOf({ id: 'a', placement: 'bar' }), 'bar');
  assert.equal(placementOf({ id: 'a', placement: 'hidden' }), 'hidden');
  assert.equal(placementOf({ id: 'a', placement: 'top' }), 'more');
});

test('offered filters leave out hidden ones and unsupported types', () => {
  const offered = offeredFilters([
    { id: 'a', type: 'text', placement: 'bar' },
    { id: 'b', type: 'select', placement: 'hidden', options: [] },
    { id: 'c', type: 'checkbox' },
    { id: 'd', type: 'enum' },
  ]);
  assert.deepEqual(offered.map(f => f.id), ['a', 'c']);
});

test('period filter without fiscal years is not supported', () => {
  assert.deepEqual(supportedFilters([{ id: 'p', type: 'period', fiscalYears: [] }]), []);
  assert.equal(supportedFilters([{ id: 'p', type: 'period', fiscalYears }]).length, 1);
});

test('period default is an initial value like any other', () => {
  const defs = [{ id: 'fiscal_year', type: 'period', fiscalYears, default: '7' }];
  assert.deepEqual(initialFilterValues(defs, null), { fiscal_year: '7' });
  assert.deepEqual(initialFilterValues(defs, { fiscal_year: 5 }), { fiscal_year: '5' });
});

test('period value of a whole year parses to all months of that year', () => {
  assert.deepEqual(parsePeriodValue('7', fiscalYears), { fiscalYear: '2026', monthFrom: 1, monthTo: 12 });
  assert.deepEqual(parsePeriodValue(5, fiscalYears), { fiscalYear: '2025', monthFrom: 1, monthTo: 9 });
});

test('period value of an interval parses to its months', () => {
  assert.deepEqual(parsePeriodValue('7:4-6', fiscalYears), { fiscalYear: '2026', monthFrom: 4, monthTo: 6 });
  assert.deepEqual(parsePeriodValue('7:8-8', fiscalYears), { fiscalYear: '2026', monthFrom: 8, monthTo: 8 });
});

test('empty, malformed or foreign period value means All', () => {
  for (const value of ['', null, undefined, 'abc', '7:', '7:4', '7:6-4', '7:0-3', '5:7-12', '99', '99:1-3']) {
    assert.equal(parsePeriodValue(value, fiscalYears), null, String(value));
  }
});

test('period selection formats back to the filter value', () => {
  assert.equal(formatPeriodValue({ fiscalYear: '2026', monthFrom: 1, monthTo: 12 }, fiscalYears), '7');
  assert.equal(formatPeriodValue({ fiscalYear: '2025', monthFrom: 1, monthTo: 9 }, fiscalYears), '5');
  assert.equal(formatPeriodValue({ fiscalYear: '2026', monthFrom: 4, monthTo: 6 }, fiscalYears), '7:4-6');
  assert.equal(formatPeriodValue({ fiscalYear: '2026', monthFrom: 8, monthTo: 8 }, fiscalYears), '7:8-8');
  assert.equal(formatPeriodValue(null, fiscalYears), '');
  assert.equal(formatPeriodValue({ fiscalYear: '1999', monthFrom: 1, monthTo: 12 }, fiscalYears), '');
});

test('period value survives the round trip through the grid selection', () => {
  for (const value of ['7', '5', '7:1-3', '7:12-12', '5:7-9']) {
    assert.equal(formatPeriodValue(parsePeriodValue(value, fiscalYears), fiscalYears), value);
  }
});
