import assert from 'node:assert/strict';
import test from 'node:test';

import { freshnessLine, newProgressId, phaseOf, progressLines } from './brewProgress.js';
import { translations } from '../i18n/translations.js';

const en = translations.en;
const ar = translations.ar;

test('the phase follows the furthest step the agent has taken', () => {
  assert.equal(phaseOf([]), 0);
  assert.equal(phaseOf(undefined), 0);
  assert.equal(phaseOf(['start']), 0);
  assert.equal(phaseOf(['start', 'get_brew_history']), 1);
  assert.equal(phaseOf(['start', 'get_bean_profile', 'get_brew_history']), 1);
  assert.equal(phaseOf(['start', 'get_bean_profile', 'get_grind_setting']), 2);
  // No grinder chosen: the model skips the grinder tool.
  assert.equal(phaseOf(['start', 'get_bean_profile', 'calculate_brew_ratio']), 3);
  assert.equal(phaseOf(['start', 'get_bean_profile', 'calculate_brew_ratio', 'writing']), 4);
  // An unknown step from a newer backend changes nothing.
  assert.equal(phaseOf(['start', 'something_new']), 0);
});

test('a progress id is something the backend accepts', () => {
  const id = newProgressId();
  assert.match(id, /^[A-Za-z0-9-]{16,64}$/);
  assert.notEqual(id, newProgressId());
});

test('the checklist marks finished, current and waiting steps', () => {
  const states = (phase) => progressLines(phase, {}, en).map((line) => line.state);

  assert.deepEqual(states(0), ['active', 'waiting', 'waiting', 'waiting']);
  assert.deepEqual(states(1), ['done', 'active', 'waiting', 'waiting']);
  assert.deepEqual(states(3), ['done', 'done', 'done', 'active']);
  // Writing is under way until the recipe arrives; it never shows as done.
  assert.deepEqual(states(4), ['done', 'done', 'done', 'active']);
});

test('the checklist shows the real numbers each step produced', () => {
  const data = {
    recommended_temp_c: 92,
    roast_days: 2,
    clicks_label: '22-28 clicks',
    coffee_grams: 18.8,
    water_ml: 300,
    ratio: '1:16',
  };

  const [beans, grind, weigh, pour] = progressLines(4, data, en);
  assert.equal(beans.detail, '92° · Roasted 2 days ago');
  assert.equal(grind.detail, '22-28 clicks');
  assert.equal(weigh.detail, '18.8 g · 300 ml · 1:16');
  assert.equal(pour.detail, null);

  const arabic = progressLines(4, data, ar);
  assert.equal(arabic[1].detail, '22-28 نقرة');
  assert.equal(arabic[0].label, 'قراءة ملف البن');
});

test('a step not reached yet shows no number', () => {
  const [, grind] = progressLines(0, { clicks_label: '22-28 clicks' }, en);
  assert.equal(grind.detail, null);
});

test('the freshness line says what the age of the beans changed', () => {
  assert.equal(freshnessLine(undefined, en), null);
  assert.equal(freshnessLine({}, en), null);

  assert.equal(
    freshnessLine({ days: 2, stage: 'very_fresh', temp_adjust_c: -1, grind_shift: 'none', bloom_seconds: 50 }, en),
    'Roasted 2 days ago — very fresh: 50 s bloom · 1° cooler',
  );
  assert.equal(
    freshnessLine({ days: 60, stage: 'stale', temp_adjust_c: 2, grind_shift: 'finer', bloom_seconds: 25 }, en),
    'Roasted 60 days ago — stale: 25 s bloom · 2° hotter · finer grind',
  );
  assert.equal(
    freshnessLine({ days: 10, stage: 'peak', temp_adjust_c: 0, grind_shift: 'none', bloom_seconds: null }, en),
    'Roasted 10 days ago — at its best',
  );
  assert.equal(
    freshnessLine({ days: 1, stage: 'very_fresh', temp_adjust_c: -1, grind_shift: 'none', bloom_seconds: 50 }, ar),
    'حُمّص أمس — طازج جداً: تشريب 50 ث · أبرد بـ 1°',
  );
});
