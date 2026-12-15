import assert from 'node:assert/strict';
import test from 'node:test';

import { buildTimeline, parsePour, parseStepTime, parseTotalTime, stripTime } from './brewSteps.js';
import { parseGrindLabel } from './grindLabel.js';

// Every string here is wording Gemini really produced for this app, or a close
// variant of it.
const until = (amount) => ({ kind: 'until', amount });
const add = (amount) => ({ kind: 'add', amount });

test('reads pours out of real steps', () => {
  const cases = [
    ['0:00 - صب 50 مل من الماء الساخن للإيحاء (الترطيب) وانتظر حتى الدقيقة 0:35.', add(50)],
    ['0:35 - صب حتى يصل المجموع إلى 120 مل بدائرة متسقة.', until(120)],
    ['1:15 - صب ما تبقى من الماء الساخن حتى يصل إجمالي الماء المستخدم في الاستخلاص إلى 180 مل.', until(180)],
    ['2:15 - 2:45 - انتظر حتى يكتمل نزول الماء بالكامل ويمتزج المستخلص مع الثلج.', null],
    ['ضع 120 جراماً من الثلج في إناء التقديم (السيرفر) قبل بدء الاستخلاص.', null],
    ['0:00 - أضف 18.2 جراماً من القهوة ثم صب 50 مل من الماء.', add(50)],
    ['٠:٣٠ - صب حتى ١٥٠ مل', until(150)],
    ['0:00 - Pour 60 ml of water for the bloom and gently swirl the V60.', add(60)],
    ['1:45 - Pour up to 300 ml total water.', until(300)],
    ['0:00 - Pour 60g of water for the bloom and gently swirl for 30 seconds.', add(60)],
    ['0:30 - Pour continuously in spiral motions up to 180g by 1:30.', until(180)],
    ['0:45 - Pour up to 100 ml (total 150 ml brew water) in concentric circles.', until(150)],
    ['0:45 - Pour the remaining hot water up to the 180 ml brew water mark in a steady, concentric circle.', until(180)],
    ['0:00 - Add the 18.8 g of coffee and pour 50 ml of hot water for the bloom.', add(50)],
    ['0:00 - Add 21.4g of medium-ground coffee to the V60 and level the bed.', null],
    ['0:00 - Place 150 g of ice into the serving carafe beneath your V60.', null],
    ['0:00 - Rinse the paper filter: pour 100 ml of hot water and discard it.', null],
    ['0:30 - Pour slowly in circles.', null],
    ['1:00 - Pour 60 ml, wait, then pour 80 ml.', null],
  ];

  for (const [step, expected] of cases) assert.deepEqual(parsePour(step, 300), expected, step);
});

test('ignores an amount larger than the recipe pours', () => {
  assert.equal(parsePour('0:30 - Pour up to 300 ml', 180), null);
});

test('reads timestamps', () => {
  assert.equal(parseStepTime('1:15 - Pour'), 75);
  assert.equal(parseStepTime('At 0:30, pour'), 30);
  assert.equal(parseStepTime('عند 0:30 صب'), 30);
  assert.equal(parseStepTime('٠:٤٥ - صب'), 45);
  assert.equal(parseStepTime('Wait until 0:35.'), null);
  assert.equal(parseTotalTime('2:30 - 3:00'), 180);
  assert.equal(parseTotalTime('about three minutes'), null);
});

test('strips timestamps for display', () => {
  assert.equal(stripTime('2:15 - 2:45 - انتظر'), 'انتظر');
  assert.equal(stripTime('0:30 - Pour up to 180g by 1:30.'), 'Pour up to 180g by 1:30.');
  assert.equal(stripTime('Rinse the filter.'), 'Rinse the filter.');
});

test('groups steps that share a start, keeping the pour', () => {
  const { phases, end } = buildTimeline(
    [
      'Boil the water.',
      '0:00 - Place 120 g of ice directly into your serving vessel under the V60.',
      '0:00 - Add the 18.8 g of coffee and pour 50 ml of hot water for the bloom.',
      '0:30 - Gently swirl the V60.',
      '2:30 - Allow the brew to finish.',
    ],
    '3:00',
    180,
  );

  assert.deepEqual(phases.map((p) => p.start), [0, 30, 150]);
  assert.deepEqual(phases[0].indices, [1, 2]);
  assert.deepEqual(phases[0].pour, add(50));
  assert.equal(end, 180);
});

test('has no end when the total is not after the last step', () => {
  assert.equal(buildTimeline(['0:00 - a', '2:30 - b'], '2:30', 300).end, null);
});

test('translates the grinder setting', () => {
  const t = { grindClicks: 'نقرة', grindClicksFew: 'نقرات', grindOnDial: 'على مؤشر المطحنة' };
  assert.deepEqual(parseGrindLabel('38-46 on the dial', t), { range: '38-46', unit: t.grindOnDial });
  assert.deepEqual(parseGrindLabel('22-28 clicks', t), { range: '22-28', unit: t.grindClicks });
  assert.deepEqual(parseGrindLabel('6-10 clicks', t), { range: '6-10', unit: t.grindClicksFew });
  assert.deepEqual(parseGrindLabel('4.5-5 on the dial', t), { range: '4.5-5', unit: t.grindOnDial });
  assert.equal(parseGrindLabel('حوالي 20 نقرة', t), null);
  assert.equal(parseGrindLabel('', t), null);
});

test('reads the fallback model\'s wording', () => {
  const { phases, end } = buildTimeline(
    [
      'ضع 120 جرام من الثلج في الإبريق قبل البدء.',
      '0:00 - صب 40 مل من الماء الساخن لترطيب القهوة (الترطيب) واتركها لمدة 30 ثانية.',
      '0:30 - صب الماء تدريجياً حتى تصل إلى 110 مل.',
      '1:15 - صب الكمية المتبقية حتى تصل إلى 180 مل.',
      '2:30 - انتهي من التحضير وتأكد من ذوبان الثلج بالكامل.',
    ],
    '3:00',
    180,
  );

  assert.deepEqual(phases.map((phase) => phase.start), [0, 30, 75, 150]);
  assert.deepEqual(phases.map((phase) => phase.pour), [
    { kind: 'add', amount: 40 },
    { kind: 'until', amount: 110 },
    { kind: 'until', amount: 180 },
    null,
  ]);
  assert.equal(end, 180);
  assert.deepEqual(parsePour('1:30 - أكمل الصب تدريجياً حتى تصل إلى إجمالي 300 مل.', 300), { kind: 'until', amount: 300 });
  assert.deepEqual(parsePour('2:00 - Pour to the final 300 ml total.', 300), { kind: 'until', amount: 300 });
});
