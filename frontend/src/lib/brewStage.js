/**
 * brewStage.js
 * ---------------------------------------------------------------------------
 * What the brew bar looks like at a moment of the brew timer: how much water
 * has been poured, how much is still sitting in the dripper, how much coffee
 * has dripped through, and what the hands are doing (pouring, swirling).
 *
 * A small simulation, not a measurement. It only has to look right next to the
 * recipe: pours take time at a steady hand's speed, and water drains through
 * the bed at a steady rate. Pure, so it is tested with node --test.
 */

/** A steady pour from a gooseneck kettle, in ml per second. */
const POUR_RATE = 6;

/** How fast water drains through the coffee bed, in ml per second. */
const DRAIN_RATE = 2.5;

/** The simulation step, in seconds. */
const TICK = 0.25;

/** Arabic diacritics, so "قلّب" matches "قلب". */
const DIACRITICS = /[\u064B-\u0652\u0640]/g;

// Whole verbs only: short roots like "لف" also sit inside "الفلتر".
const SWIRL = /\b(?:swirl|stir|shake)|(?:^|\s|و|ف)(?:قلب|حرك|اخلط|رج)/i;
const ICE = /\bice\b|ثلج/i;

const plain = (text) => String(text).replace(DIACRITICS, '');

/**
 * Each pour as a span of time: from its step's start, at POUR_RATE, but never
 * running into the next step.
 *
 * @param {Array<{start: number, pour: {kind: string, amount: number}|null}>} phases
 * @returns {Array<{from: number, to: number, start: number, until: number}>}
 *   from/to in ml, start/until in seconds.
 */
export function pourSpans(phases) {
  const spans = [];
  let total = 0;

  phases.forEach((phase, index) => {
    if (!phase.pour) return;

    const target = phase.pour.kind === 'until' ? phase.pour.amount : total + phase.pour.amount;
    if (target <= total) return;

    const next = phases[index + 1]?.start ?? Infinity;
    const room = Math.max(1, (next - phase.start) * 0.9);
    const duration = Math.min(Math.max((target - total) / POUR_RATE, 3), room);

    spans.push({ from: total, to: target, start: phase.start, until: phase.start + duration });
    total = target;
  });

  return spans;
}

/** Water poured by second `t`. */
function pouredAt(spans, t) {
  let poured = 0;

  for (const span of spans) {
    if (t <= span.start) break;
    poured = t >= span.until ? span.to : span.from + ((t - span.start) / (span.until - span.start)) * (span.to - span.from);
  }

  return poured;
}

/**
 * The scene at second `seconds` of the brew.
 *
 * @param {Array<object>} phases  From buildTimeline.
 * @param {number} seconds        Time brewed, fractional.
 * @param {number} phaseIndex     The step in force, -1 before the first.
 * @returns {{poured: number, total: number, inCone: number, brewed: number, pouring: boolean, dripping: boolean, swirling: boolean, iceStep: boolean}}
 */
export function stageAt(phases, seconds, phaseIndex) {
  const spans = pourSpans(phases);
  const total = spans.at(-1)?.to ?? 0;

  // Step through time: what was poured lands in the cone, the cone drains.
  let inCone = 0;
  let brewed = 0;
  let before = 0;
  for (let t = TICK; t <= seconds + 1e-9; t += TICK) {
    const poured = pouredAt(spans, t);
    inCone += poured - before;
    before = poured;

    const drained = Math.min(inCone, DRAIN_RATE * TICK);
    inCone -= drained;
    brewed += drained;
  }

  const poured = pouredAt(spans, seconds);
  const text = plain((phases[phaseIndex]?.steps ?? []).join(' '));

  return {
    poured,
    total,
    inCone,
    brewed,
    pouring: spans.some((span) => seconds > span.start && seconds < span.until),
    dripping: inCone > 0.5,
    swirling: phaseIndex >= 0 && !phases[phaseIndex]?.pour && SWIRL.test(text),
    iceStep: ICE.test(text),
  };
}
