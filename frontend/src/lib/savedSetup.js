/**
 * savedSetup.js
 * ---------------------------------------------------------------------------
 * Turns a setup stored with a brew (backend field names) back into the form's
 * state (frontend field names), so reopening a recipe puts the form back the
 * way it was.
 */

import {
  BREW_METHODS,
  ROAST_LEVELS,
  TASTE_PREFERENCES,
  SERVE_STYLES,
  ORIGINS,
  PROCESSES,
  GRINDERS,
} from '../i18n/translations.js';

/** A stored value if the form can still show it, else the fallback. */
function pick(value, allowed, fallback) {
  return allowed.includes(value) ? value : fallback;
}

/** Numbers back to the text the inputs hold; null means "left blank". */
function asField(value) {
  return value === null || value === undefined ? '' : String(value);
}

/**
 * @param {object} saved    The brew's `setup`, as the API returns it.
 * @param {object} current  The form's current state, used for anything missing.
 */
export function formFromSavedSetup(saved, current) {
  if (!saved) return current;

  return {
    ...current,
    method: pick(saved.method, BREW_METHODS, current.method),
    roast: pick(saved.roast, ROAST_LEVELS, current.roast),
    taste: pick(saved.taste, TASTE_PREFERENCES, current.taste),
    origin: pick(saved.origin, ORIGINS, 'Other'),
    process: pick(saved.process, PROCESSES, current.process),
    // A grinder can be retired from the list after a brew was made with it.
    grinder: pick(saved.grinder, GRINDERS, 'Other'),
    serve: pick(saved.serve, SERVE_STYLES, 'Hot'),
    flavorNotes: saved.flavor_notes ?? '',
    amountMl: asField(saved.amount_ml),
    coffeeGrams: asField(saved.coffee_grams),
    iceGrams: asField(saved.ice_grams),
    roastedOn: typeof saved.roasted_on === 'string' ? saved.roasted_on : '',
  };
}
