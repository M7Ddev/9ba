/**
 * brewProgress.js
 * ---------------------------------------------------------------------------
 * Turns the agent's real steps, as GET /api/progress/{id} reports them, into
 * the scene the user watches while a recipe is made, and the age of the beans
 * into the line the recipe card shows.
 *
 * Kept free of React so it can be tested with node --test.
 */

import { parseGrindLabel } from './grindLabel.js';

/**
 * The scene's phases, in order. Each is reached when the agent has taken the
 * step that produces it, and stays reached: phases never go backwards.
 *
 *   0 setup    the request is in, nothing looked up yet
 *   1 beans    bean profile (and history) read: beans go into the grinder
 *   2 grind    grinder set: grounds fall into the dripper
 *   3 weigh    dose worked out: the scale reads, ice goes in an iced brew
 *   4 pour     writing the recipe: the kettle pours, the server fills
 */
export const PHASES = ['setup', 'beans', 'grind', 'weigh', 'pour'];

const PHASE_OF_STEP = {
  start: 0,
  get_bean_profile: 1,
  get_brew_history: 1,
  get_grind_setting: 2,
  calculate_brew_ratio: 3,
  writing: 4,
};

/**
 * The furthest phase the reported steps reach.
 *
 * @param {string[]} steps
 * @returns {number}
 */
export function phaseOf(steps) {
  return (steps ?? []).reduce((phase, step) => Math.max(phase, PHASE_OF_STEP[step] ?? 0), 0);
}

/**
 * A random id for one recipe request, matching what the backend accepts.
 *
 * @returns {string}
 */
export function newProgressId() {
  if (globalThis.crypto?.randomUUID) return globalThis.crypto.randomUUID();

  const bytes = new Uint8Array(16);
  globalThis.crypto.getRandomValues(bytes);
  return Array.from(bytes, (byte) => byte.toString(16).padStart(2, '0')).join('');
}

/** "22-28 clicks" in the reader's language. */
function grindText(label, t) {
  if (!label) return '';
  const grind = parseGrindLabel(label, t);
  return grind ? `${grind.range} ${grind.unit}` : label;
}

/**
 * The checklist under the scene: one line per phase from 'beans' on, each with
 * the real number the step produced once it has one.
 *
 * @param {number} phase  The phase on screen.
 * @param {object} data   The numbers reported so far.
 * @param {object} t      Translations.
 * @returns {{key: string, label: string, detail: string|null, state: 'done'|'active'|'waiting'}[]}
 */
export function progressLines(phase, data, t) {
  const detail = {
    beans: [
      // A bare degree sign: a unit letter beside it reorders badly in Arabic.
      data.recommended_temp_c ? `${data.recommended_temp_c}°` : null,
      data.roast_days !== undefined ? t.roastedDaysAgo(data.roast_days) : null,
    ]
      .filter(Boolean)
      .join(' · '),
    grind: grindText(data.clicks_label, t),
    weigh:
      data.coffee_grams && data.water_ml
        ? `${data.coffee_grams} ${t.grams} · ${data.water_ml} ${t.ml}${data.ratio ? ` · ${data.ratio}` : ''}`
        : '',
    pour: '',
  };

  return PHASES.slice(1).map((key, index) => {
    // A phase is reached when its step has finished, so its line is done and
    // the next one is under way. The last line, writing, is only ever under
    // way: it ends when the recipe arrives and the scene goes.
    const at = index + 1;
    const last = at === PHASES.length - 1;
    const state = phase >= at && !last ? 'done' : phase >= at - 1 ? 'active' : 'waiting';

    return { key, label: t.progressSteps[key], detail: state === 'waiting' ? null : detail[key] || null, state };
  });
}

/**
 * The recipe card's line about the age of the beans, e.g.
 * "Roasted 2 days ago — very fresh: 50 s bloom · 1 °C cooler".
 *
 * @param {object|undefined} freshness  recipe.roast_freshness
 * @param {object} t
 * @returns {string|null}
 */
export function freshnessLine(freshness, t) {
  if (!freshness || typeof freshness.days !== 'number') return null;

  const changes = [];
  if (freshness.bloom_seconds) changes.push(t.freshness.bloom(freshness.bloom_seconds));
  if (freshness.temp_adjust_c > 0) changes.push(t.freshness.hotter(freshness.temp_adjust_c));
  if (freshness.temp_adjust_c < 0) changes.push(t.freshness.cooler(-freshness.temp_adjust_c));
  if (freshness.grind_shift === 'finer') changes.push(t.freshness.finer);

  const stage = t.freshness.stages[freshness.stage] ?? '';
  const head = `${t.roastedDaysAgo(freshness.days)} — ${stage}`;

  return changes.length ? `${head}: ${changes.join(' · ')}` : head;
}
