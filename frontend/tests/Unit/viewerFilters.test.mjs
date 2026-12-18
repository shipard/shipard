import { test } from 'node:test';
import assert from 'node:assert/strict';
import {
  initialFilterValues,
  supportedFilters,
  placementOf,
  parsePeriodValue,
  formatPeriodValue,
  splitFilters,
  activeFilterCount,
  filterOptions,
  isFilterDisabled,
  filterValueLabel,
  changedValues,
  defaultValues,
  differsFromDefaults,
  panelFilters,
  activeHiddenFilters,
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

test('lookup filter needs a table', () => {
  assert.deepEqual(supportedFilters([{ id: 'p', type: 'lookup' }]), []);
  assert.equal(supportedFilters([{ id: 'p', type: 'lookup', lookup: { table: 'base_persons_persons' } }]).length, 1);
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

// --- Rozdělení do lišty (#213 U1, U5) ---

const barDefs = [
  { id: 'kind', type: 'select', placement: 'bar', options: [{ value: 1, label: 'Faktura' }] },
  { id: 'fiscal_year', type: 'period', placement: 'bar', fiscalYears },
  { id: 'partner', type: 'text', placement: 'bar' },
  { id: 'vs', type: 'text' },
  { id: 'source_kind', type: 'select', placement: 'hidden', options: [{ value: 'periodic', label: 'Periodická fakturace' }] },
  { id: 'legacy', type: 'enum', placement: 'bar' },
];

test('bar filters keep the order of the definition, period goes first', () => {
  const split = splitFilters(barDefs, {});

  assert.deepEqual(split.bar.map(f => f.id), ['fiscal_year', 'kind', 'partner']);
  assert.deepEqual(split.more.map(f => f.id), ['vs']);
  assert.deepEqual(split.extra, []);
  assert.deepEqual(split.overflow, []);
});

test('the fourth bar filter moves under + Filter and is reported', () => {
  const defs = [
    { id: 'a', type: 'text', placement: 'bar' },
    { id: 'b', type: 'text', placement: 'bar' },
    { id: 'more1', type: 'text' },
    { id: 'c', type: 'text', placement: 'bar' },
    { id: 'd', type: 'checkbox', placement: 'bar' },
    { id: 'p', type: 'period', placement: 'bar', fiscalYears },
  ];
  const split = splitFilters(defs, {});

  assert.deepEqual(split.bar.map(f => f.id), ['p', 'a', 'b'], 'period takes one of the three places');
  assert.deepEqual(split.more.map(f => f.id), ['more1', 'c', 'd'], 'overflow joins more in the order of the definition');
  assert.deepEqual(split.overflow, ['c', 'd']);
});

test('hidden filter is never offered under + Filter', () => {
  const split = splitFilters(barDefs, {});

  assert.equal(split.more.some(f => f.id === 'source_kind'), false);
});

test('active more and hidden filters get their own button in the bar', () => {
  const split = splitFilters(barDefs, { vs: '2026001', source_kind: 'periodic', partner: 'Acme' });

  assert.deepEqual(split.extra.map(f => f.id), ['vs', 'source_kind'], 'bar filters are not repeated');
  assert.deepEqual(split.more.map(f => f.id), ['vs'], 'active filter stays under + Filter too');
});

test('active filters are counted with hidden ones and defaults, state is not', () => {
  assert.equal(activeFilterCount(barDefs, {}), 0);
  assert.equal(activeFilterCount(barDefs, { fiscal_year: '7', source_kind: 'periodic', vs: '' }), 2);
  assert.equal(activeFilterCount(barDefs, { viewGroup: 'archive', unknown: 'x', legacy: 'y' }), 0);
});

// --- Popisek aktivní hodnoty (#213 U6) ---

test('value label of a select comes from its options', () => {
  assert.equal(filterValueLabel(barDefs[0], '1'), 'Faktura');
  assert.equal(filterValueLabel(barDefs[0], 1), 'Faktura');
});

test('value label of a period is the label of reports', () => {
  const period = barDefs[1];

  assert.equal(filterValueLabel(period, '7'), '2026');
  assert.equal(filterValueLabel(period, '7:4-6'), '2026 / 2Q');
  assert.equal(filterValueLabel(period, '7:11-11'), '2026 / 11');
  assert.equal(filterValueLabel(period, '5'), '2025', 'whole shorter year');
  assert.equal(filterValueLabel(period, '99'), '99', 'unknown year shows the raw value');
});

test('label known from the selection wins, then the server one, then the raw value', () => {
  const lookup = { id: 'partner', type: 'lookup', lookup: { table: 'base_persons_persons' } };
  const labels = { partner: 'Server s.r.o.' };

  assert.equal(filterValueLabel(lookup, '42', { known: { partner: { value: 42, label: 'Výběr a.s.' } }, labels }), 'Výběr a.s.');
  assert.equal(filterValueLabel(lookup, '43', { known: { partner: { value: 42, label: 'Výběr a.s.' } }, labels }), 'Server s.r.o.', 'known label of another value does not apply');
  assert.equal(filterValueLabel(lookup, '42', { labels }), 'Server s.r.o.');
  assert.equal(filterValueLabel(lookup, '42'), '42');
});

test('hidden filter without options takes the label from the server', () => {
  const hidden = { id: 'dim_asset', type: 'text', placement: 'hidden' };

  assert.equal(filterValueLabel(hidden, '#68', { labels: { dim_asset: 'MA0007 — Soustruh' } }), 'MA0007 — Soustruh');
  assert.equal(filterValueLabel(hidden, '#68', { labels: {} }), '#68');
});

test('checkbox and empty value have no value label', () => {
  assert.equal(filterValueLabel({ id: 'c', type: 'checkbox' }, '1'), '');
  assert.equal(filterValueLabel(barDefs[0], ''), '');
  assert.equal(filterValueLabel(barDefs[0], null), '');
});

// --- Změny hodnot ---

test('changing a value sets it as a string, empty value removes it', () => {
  const values = { partner: 'Acme' };

  assert.deepEqual(changedValues(barDefs, values, 'kind', 1), { partner: 'Acme', kind: '1' });
  assert.deepEqual(changedValues(barDefs, values, 'partner', ''), {});
  assert.deepEqual(changedValues(barDefs, values, 'partner', null), {});
  assert.deepEqual(values, { partner: 'Acme' }, 'input is not mutated');
});

test('changing a parent clears the dependent select', () => {
  assert.deepEqual(
    changedValues(defs, { fiscal_year: '3', fiscal_month: '31', partner: 'x' }, 'fiscal_year', '4'),
    { fiscal_year: '4', partner: 'x' },
  );
});

test('dependent select offers only options of its parent', () => {
  const child = {
    id: 'fiscal_month', type: 'select', parentFilter: 'fiscal_year',
    options: [{ value: 31, label: '1', parent: 3 }, { value: 41, label: '1', parent: 4 }],
  };

  assert.deepEqual(filterOptions(child, { fiscal_year: '4' }).map(o => o.value), [41]);
  assert.deepEqual(filterOptions(child, {}), []);
  assert.equal(isFilterDisabled(child, {}), true);
  assert.equal(isFilterDisabled(child, { fiscal_year: '4' }), false);
  assert.equal(isFilterDisabled(barDefs[0], {}), false);
});

test('clearing all filters returns the defaults and drops filters from a link', () => {
  const defsWithDefault = [
    { id: 'fiscal_year', type: 'period', placement: 'bar', fiscalYears, default: '7' },
    { id: 'dim_asset', type: 'text', placement: 'hidden' },
    { id: 'only_open', type: 'checkbox', default: '1' },
  ];

  assert.deepEqual(defaultValues(defsWithDefault), { fiscal_year: '7', only_open: '1' });
});

test('there is something to clear only when values differ from the defaults', () => {
  const journal = [
    { id: 'fiscal_year', type: 'period', placement: 'bar', fiscalYears, default: '7' },
    { id: 'account', type: 'text', placement: 'bar' },
    { id: 'dim_asset', type: 'text', placement: 'hidden' },
  ];

  assert.equal(differsFromDefaults(journal, { fiscal_year: '7' }), false, 'default year only');
  assert.equal(differsFromDefaults(journal, {}), true, 'default year cleared to All');
  assert.equal(differsFromDefaults(journal, { fiscal_year: '7:1-3' }), true);
  assert.equal(differsFromDefaults(journal, { fiscal_year: '7', account: '211' }), true);
  assert.equal(differsFromDefaults(journal, { fiscal_year: '7', dim_asset: '#68' }), true, 'hidden filter from a link');
  assert.equal(differsFromDefaults(journal, { fiscal_year: '7', unknown: 'x' }), false, 'unknown keys are not filters');
});

// --- Pending z prokliku (majetek → deník: fiscal_year '' = Vše) ---

test('empty pending period from a link overrides the default year', () => {
  const journal = [
    { id: 'fiscal_year', type: 'period', placement: 'bar', fiscalYears, default: '7' },
    { id: 'dim_asset', type: 'text', placement: 'hidden' },
  ];

  assert.deepEqual(initialFilterValues(journal, { fiscal_year: '', dim_asset: '#68' }), { dim_asset: '#68' });
  assert.deepEqual(initialFilterValues(journal, { fiscal_year: 5, account: '211' }), { fiscal_year: '5', account: '211' });
});

// --- Panel filtrů (úzká lišta, telefon — #213 U10) ---

test('panel offers all filters but hidden ones, period first', () => {
  assert.deepEqual(panelFilters(barDefs).map(f => f.id), ['fiscal_year', 'kind', 'partner', 'vs']);
});

test('panel shows active hidden filters as tags', () => {
  assert.deepEqual(activeHiddenFilters(barDefs, {}), []);
  assert.deepEqual(activeHiddenFilters(barDefs, { source_kind: 'periodic', vs: '1' }).map(f => f.id), ['source_kind']);
});
