import assert from 'node:assert/strict';
import test from 'node:test';

import { describeAdjustments, describeLeanings, describeTendencies, isLearningOn, tasteLine } from './tasteProfile.js';
import { translations } from '../i18n/translations.js';

const en = translations.en;
const ar = translations.ar;

test('adjustments read as short phrases', () => {
  assert.deepEqual(describeAdjustments(undefined, en), []);
  assert.deepEqual(describeAdjustments({ temp_adjust_c: 0, grind_shift: 'none', ratio_shift: 0 }, en), []);
  assert.deepEqual(describeAdjustments({ temp_adjust_c: 1, grind_shift: 'none', ratio_shift: -0.5 }, en), [
    '1° hotter',
    'stronger ratio',
  ]);
  assert.deepEqual(describeAdjustments({ temp_adjust_c: -2, grind_shift: 'coarser', ratio_shift: 1 }, en), [
    '2° cooler',
    'one step coarser',
    'weaker ratio',
  ]);
});

test('tendencies read as sentences, and none when there is no pattern', () => {
  assert.deepEqual(describeTendencies({ extraction: 0, strength: 0 }, en), []);
  assert.deepEqual(describeTendencies({ extraction: 1, strength: -1 }, en), [
    'Your cups tend to come out sour.',
    'Your cups tend to come out too strong.',
  ]);
});

test('a leaning short of a pattern is mentioned, not applied', () => {
  const flat = { extraction: 0, strength: 0 };
  assert.deepEqual(describeLeanings(flat, undefined, en), []);
  assert.deepEqual(describeLeanings(flat, { extraction: 0.1, strength: -0.1 }, en), []);
  assert.deepEqual(describeLeanings(flat, { extraction: 0.38, strength: 0 }, en), [
    'Your cups lean slightly sour. If it keeps happening, recipes will adjust on their own.',
  ]);
  // Already a tendency: said once, as a tendency, not again as a leaning.
  assert.deepEqual(describeLeanings({ extraction: 1, strength: 0 }, { extraction: 0.9, strength: 0 }, en), []);
});

test('the card line names what changed and where it came from', () => {
  assert.equal(tasteLine(undefined, en), null);
  // Recorded at zero for a new user: nothing to say.
  assert.equal(tasteLine({ extraction: 0, strength: 0, temp_adjust_c: 0, grind_shift: 'none', ratio_shift: 0, rated: 0, scope: 'all' }, en), null);

  const applied = { extraction: 1, strength: 1, temp_adjust_c: 1, grind_shift: 'none', ratio_shift: -0.5, rated: 6, scope: 'all' };
  assert.equal(tasteLine(applied, en), 'Tuned to your taste (6 ratings): 1° hotter · stronger ratio');
  assert.equal(
    tasteLine({ ...applied, scope: 'Light' }, en),
    'Tuned to your taste (6 ratings), light roasts: 1° hotter · stronger ratio',
  );
  assert.equal(
    tasteLine({ ...applied, scope: 'Light' }, ar),
    'مضبوطة على ذوقك (6 تقييمات) للتحميص الفاتح: أسخن بـ 1° · نسبة أقوى',
  );
});

test('learning is on unless switched off, even where storage is missing', () => {
  assert.equal(isLearningOn(), true);
});

test('the countdown to learning counts in Arabic', () => {
  assert.match(ar.palate.toGo(1), /كوباً واحداً/);
  assert.match(ar.palate.toGo(2), /كوبين/);
  assert.equal(en.palate.toGo(1), 'Rate 1 more cup after brewing to start learning.');
});

test('both languages define the same keys, of the same kind', () => {
  const shape = (value) =>
    value && typeof value === 'object'
      ? Object.fromEntries(Object.keys(value).sort().map((key) => [key, shape(value[key])]))
      : typeof value;

  assert.deepEqual(shape(ar), shape(en));
  // A label the form renders directly: an object here crashes the page.
  assert.equal(typeof en.taste, 'string');
});
