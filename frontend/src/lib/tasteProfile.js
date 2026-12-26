/**
 * tasteProfile.js
 * ---------------------------------------------------------------------------
 * The learned palate, in words, and the switch that turns the learning off.
 *
 * The numbers come from the backend (TasteProfile.php); this only says them.
 */

const LEARNING_KEY = 'sabba.tasteLearning';

/** Whether new recipes should use the learned profile. On unless switched off. */
export function isLearningOn() {
  try {
    return localStorage.getItem(LEARNING_KEY) !== 'off';
  } catch {
    return true;
  }
}

export function setLearningOn(on) {
  try {
    localStorage.setItem(LEARNING_KEY, on ? 'on' : 'off');
  } catch {
    // Private mode: the switch lasts until the page closes.
  }
}

/**
 * What a set of adjustments changes, as short phrases.
 *
 * @param {{temp_adjust_c?: number, grind_shift?: string, ratio_shift?: number}|undefined} adjustments
 * @param {object} t
 * @returns {string[]}
 */
export function describeAdjustments(adjustments, t) {
  if (!adjustments) return [];

  const changes = [];
  const temp = adjustments.temp_adjust_c ?? 0;
  if (temp > 0) changes.push(t.freshness.hotter(temp));
  if (temp < 0) changes.push(t.freshness.cooler(-temp));
  if (adjustments.grind_shift === 'finer') changes.push(t.palate.finer);
  if (adjustments.grind_shift === 'coarser') changes.push(t.palate.coarser);
  if ((adjustments.ratio_shift ?? 0) < 0) changes.push(t.palate.stronger);
  if ((adjustments.ratio_shift ?? 0) > 0) changes.push(t.palate.weaker);

  return changes;
}

/**
 * What the palate tends towards, as sentences; empty when it has no pattern.
 *
 * @param {{extraction: number, strength: number}} profile
 * @param {object} t
 * @returns {string[]}
 */
export function describeTendencies(profile, t) {
  const lines = [];
  if (profile.extraction > 0) lines.push(t.palate.tendsSour);
  if (profile.extraction < 0) lines.push(t.palate.tendsBitter);
  if (profile.strength > 0) lines.push(t.palate.tendsWeak);
  if (profile.strength < 0) lines.push(t.palate.tendsStrong);
  return lines;
}

/** How far an axis must lean, short of a step, to be worth mentioning. */
const LEAN = 0.25;

/**
 * Leanings that are not a pattern yet, as sentences: "slightly sour; if it
 * repeats, recipes adjust". Only for axes with no tendency of their own.
 *
 * @param {{extraction: number, strength: number}} profile
 * @param {{extraction?: number, strength?: number}|undefined} lean
 * @param {object} t
 * @returns {string[]}
 */
export function describeLeanings(profile, lean, t) {
  if (!lean) return [];

  const lines = [];
  if (profile.extraction === 0 && lean.extraction >= LEAN) lines.push(t.palate.leansSour);
  if (profile.extraction === 0 && lean.extraction <= -LEAN) lines.push(t.palate.leansBitter);
  if (profile.strength === 0 && lean.strength >= LEAN) lines.push(t.palate.leansWeak);
  if (profile.strength === 0 && lean.strength <= -LEAN) lines.push(t.palate.leansStrong);
  return lines;
}

/**
 * The recipe card's line, e.g. "Tuned to your taste (6 ratings): 1° hotter ·
 * stronger ratio". Null when the profile changed nothing.
 *
 * @param {object|undefined} applied  recipe.taste_profile
 * @param {object} t
 * @returns {string|null}
 */
export function tasteLine(applied, t) {
  const changes = describeAdjustments(applied, t);
  if (!changes.length) return null;

  const scope = applied.scope && applied.scope !== 'all' ? t.palate.forRoast(t.roasts[applied.scope] ?? applied.scope) : '';
  return `${t.palate.tuned(applied.rated)}${scope}: ${changes.join(' · ')}`;
}
