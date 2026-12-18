import { test } from 'node:test';
import assert from 'node:assert/strict';
import { nextCompact, COMPACT_HYSTERESIS_REM } from '../../src/utils/viewerBarLayout.js';

const REM = 16;
const BAND = COMPACT_HYSTERESIS_REM * REM;

test('full bar stays while it fits', () => {
  assert.equal(nextCompact(false, 900, 800, BAND), false);
  assert.equal(nextCompact(false, 800, 800, BAND), false, 'exact fit is a fit');
});

test('bar turns compact as soon as the container is narrower', () => {
  assert.equal(nextCompact(false, 799, 800, BAND), true);
});

test('compact bar returns only when the container is wider by the band', () => {
  assert.equal(nextCompact(true, 800, 800, BAND), true);
  assert.equal(nextCompact(true, 800 + BAND - 1, 800, BAND), true);
  assert.equal(nextCompact(true, 800 + BAND, 800, BAND), false);
});

test('width on the edge does not flip back and forth', () => {
  let compact = false;
  const seen = [];
  for (const width of [801, 799, 801, 810, 799, 831, 832, 831]) {
    compact = nextCompact(compact, width, 800, BAND);
    seen.push(compact);
  }
  assert.deepEqual(seen, [false, true, true, true, true, true, false, false]);
});

test('unmeasured widths keep the mode', () => {
  assert.equal(nextCompact(false, 0, 800, BAND), false);
  assert.equal(nextCompact(true, 0, 800, BAND), true);
  assert.equal(nextCompact(true, 900, 0, BAND), true);
  assert.equal(nextCompact(false, NaN, 800, BAND), false);
});

test('longer filter value widens the bar and may make it compact', () => {
  assert.equal(nextCompact(false, 900, 880, BAND), false);
  assert.equal(nextCompact(false, 900, 940, BAND), true);
});
