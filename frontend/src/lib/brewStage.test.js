import assert from 'node:assert/strict';
import test from 'node:test';

import { buildTimeline } from './brewSteps.js';
import { pourSpans, stageAt } from './brewStage.js';

// The iced recipe from the app, as Gemini wrote it.
const STEPS = [
  '0:00 - ضع 150 جراماً من الثلج في الإبريق تحت القمع.',
  '0:00 - صب 40 مل من الماء الساخن واترك البن يتخمر لمدة 30 ثانية.',
  '0:30 - صب الماء حتى يصل المجموع إلى 110 مل بحركة دائرية هادئة.',
  '1:15 - صب الماء المتبقي حتى يصل المجموع إلى 180 مل.',
  '2:30 - انتهى الاستخلاص. قلّب الإبريق ليمتزج القهوة بالثلج الذائب وقدّمها.',
];
const { phases } = buildTimeline(STEPS, '3:00', 180);
const at = (seconds) => stageAt(phases, seconds, phases.filter((phase) => phase.start <= seconds).length - 1);

test('each pour takes time, and never runs into the next step', () => {
  assert.deepEqual(
    pourSpans(phases).map(({ from, to, start }) => [from, to, start]),
    [
      [0, 40, 0],
      [40, 110, 30],
      [110, 180, 75],
    ],
  );
  for (const span of pourSpans(phases)) assert.ok(span.until > span.start);

  // A big pour squeezed between close steps stops before the next one.
  const tight = buildTimeline(['0:00 - صب 300 مل', '0:10 - انتظر'], null, 300).phases;
  assert.ok(pourSpans(tight)[0].until <= 10);
});

test('the scale counts up during a pour and holds between pours', () => {
  assert.equal(at(0).poured, 0);
  assert.ok(at(3).poured > 0 && at(3).poured < 40);
  assert.equal(at(20).poured, 40);
  assert.ok(at(35).poured > 40 && at(35).poured < 110);
  assert.equal(at(70).poured, 110);
  assert.equal(at(150).poured, 180);
  assert.equal(at(150).total, 180);
});

test('the kettle pours only while a pour is under way', () => {
  assert.equal(at(3).pouring, true);
  assert.equal(at(25).pouring, false);
  assert.equal(at(33).pouring, true);
  assert.equal(at(160).pouring, false);
});

test('water stands in the cone, then drains into the server', () => {
  const pouring = at(40);
  assert.ok(pouring.inCone > 0);
  assert.equal(pouring.dripping, true);
  assert.ok(Math.abs(pouring.inCone + pouring.brewed - pouring.poured) < 1e-6);

  const finished = at(179);
  assert.ok(finished.brewed > at(100).brewed);
  assert.ok(finished.brewed <= 180);
});

test('it knows an ice step and a swirl step when it sees one', () => {
  assert.equal(at(1).iceStep, true);
  assert.equal(at(40).iceStep, false);
  assert.equal(at(155).swirling, true);
  assert.equal(at(40).swirling, false);

  const english = buildTimeline(['0:00 - Pour 50 ml.', '2:00 - Give it a gentle swirl.'], null, 300).phases;
  assert.equal(stageAt(english, 125, 1).swirling, true);
  // "الفلتر" has the letters of "لف" in it: not a swirl.
  const filter = buildTimeline(['0:00 - صب 50 مل', '1:00 - ارفع الفلتر'], null, 300).phases;
  assert.equal(stageAt(filter, 65, 1).swirling, false);
});

test('before the timer starts, nothing has happened', () => {
  const stage = stageAt(phases, 0, -1);
  assert.equal(stage.poured, 0);
  assert.equal(stage.brewed, 0);
  assert.equal(stage.pouring, false);
  assert.equal(stage.swirling, false);
});
