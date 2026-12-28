/**
 * api.js
 * ---------------------------------------------------------------------------
 * Thin client for the Laravel backend. This file replaced the old gemini.js:
 * the browser no longer talks to Google at all.
 *
 * Old flow:  Browser -> Gemini            (key exposed in the JS bundle)
 * New flow:  Browser -> Laravel -> Gemini (key stays in the backend .env)
 *
 * The whole agent — the system instruction, the `calculate_brew_ratio` tool and
 * the function-calling loop — now runs server-side in
 * backend/app/Services/Gemini/GeminiAgent.php.
 *
 * The backend always answers with one of two shapes:
 *   success -> { "recipe": { ... } }
 *   failure -> { "error": "MODEL_NOT_FOUND", "message": "..." }
 * so the frontend just re-throws the error code and lets the i18n layer
 * translate it, exactly as before.
 */

import { API_BASE_URL } from './config.js';
import {
  adoptClientId,
  clearNextClientId,
  getClientId,
  getNextClientId,
  newClientId,
  setNextClientId,
} from './clientId.js';
import { readOfflineLog, saveOfflineLog } from './offlineLog.js';
import { getAccessCode } from './accessCode.js';
import { isLearningOn } from './tasteProfile.js';

/**
 * Headers every API call carries.
 *
 * The access code is sent as a header rather than a query parameter so it never
 * lands in a server access log, a proxy log, or a Referer header.
 *
 * @param {object} extra
 */
function headers(extra = {}) {
  const code = getAccessCode();

  return {
    Accept: 'application/json',
    ...(code ? { 'X-Access-Code': code } : {}),
    ...extra,
  };
}

/**
 * POST helper with consistent error handling.
 *
 * @param {string} path   API path, e.g. '/api/recipes/generate'
 * @param {object} body   JSON payload
 * @returns {Promise<object>} The recipe object.
 */
async function postJson(path, body) {
  let response;

  try {
    response = await fetch(`${API_BASE_URL}${path}`, {
      method: 'POST',
      headers: headers({ 'Content-Type': 'application/json' }),
      body: JSON.stringify(body),
    });
  } catch (error) {
    // fetch() only rejects when the request never reached the server.
    console.error('[BrewMaster] Could not reach the API:', error);
    throw new Error('API_UNREACHABLE');
  }

  let payload = null;
  try {
    payload = await response.json();
  } catch {
    // Non-JSON body (a PHP fatal error page, an HTML 500, …).
    payload = null;
  }

  if (!response.ok || !payload?.recipe) {
    const code = payload?.error ?? 'UNKNOWN';
    console.error(`[BrewMaster] API error (${response.status}):`, payload ?? '(no JSON body)');
    throw new Error(code);
  }

  // brew_id is present when the recipe was written to the brew log; the caller
  // needs it to attach feedback later.
  return { recipe: payload.recipe, brewId: payload.brew_id ?? null };
}

/**
 * Read a photo of a coffee bag and get back the setup fields to prefill.
 *
 * @param {File} file  The image the user picked.
 * @returns {Promise<object>} { found, bean_name, roaster, origin, process, roast, flavor_notes }
 */
export async function scanBag(file) {
  const form = new FormData();
  form.append('photo', file);

  let response;
  try {
    // No Content-Type header: the browser sets the multipart boundary itself.
    response = await fetch(`${API_BASE_URL}/api/beans/scan`, {
      method: 'POST',
      headers: headers(),
      body: form,
    });
  } catch (error) {
    console.error('[BrewMaster] Could not reach the API:', error);
    throw new Error('API_UNREACHABLE');
  }

  let payload = null;
  try {
    payload = await response.json();
  } catch {
    payload = null;
  }

  if (!response.ok || !payload?.beans) {
    const code = payload?.error ?? 'UNKNOWN';
    console.error(`[BrewMaster] Scan failed (${response.status}):`, payload ?? '(no JSON body)');
    throw new Error(code);
  }

  return payload.beans;
}

/**
 * Record how a brew actually tasted, so the agent can learn from it.
 *
 * Fire-and-forget from the UI's point of view: a failure here must never block
 * the user, so the caller ignores the result.
 *
 * @param {number} brewId
 * @param {'sour'|'bitter'|'weak'|'strong'|'perfect'} feedback
 */
export async function recordFeedback(brewId, feedback) {
  if (!brewId) return;

  try {
    await fetch(`${API_BASE_URL}/api/brews/${brewId}/feedback`, {
      method: 'POST',
      headers: headers({ 'Content-Type': 'application/json' }),
      body: JSON.stringify({ feedback, client_id: getClientId() }),
    });
  } catch (error) {
    console.error('[BrewMaster] Could not record feedback:', error);
  }
}

/**
 * The user's recent brews, for the history panel. Without a connection, the
 * ones this browser saw last.
 *
 * @returns {Promise<Array<object>>}
 */
export async function fetchBrews() {
  try {
    const response = await fetch(
      `${API_BASE_URL}/api/brews?client_id=${encodeURIComponent(getClientId())}`,
      { headers: headers() },
    );
    if (response.status >= 500) return readOfflineLog();
    if (!response.ok) return [];

    const brews = (await response.json()).brews ?? [];
    saveOfflineLog(brews);
    return brews;
  } catch {
    return readOfflineLog();
  }
}

/**
 * Ask the backend whether it is configured correctly.
 * Used on mount so a missing GEMINI_API_KEY shows a clear setup banner instead
 * of failing only when the user presses the button.
 *
 * @returns {Promise<{ok: boolean, key_configured: boolean, model: string}|null>}
 */
export async function checkHealth() {
  try {
    const response = await fetch(`${API_BASE_URL}/api/health`, {
      headers: headers(),
    });
    if (!response.ok) return null;
    return await response.json();
  } catch {
    return null; // Backend not running — the UI reports API_UNREACHABLE.
  }
}

/**
 * Check whether an access code is accepted, without spending a Gemini request.
 *
 * @param {string} code
 * @returns {Promise<boolean>}
 */
export async function verifyAccessCode(code) {
  try {
    const response = await fetch(`${API_BASE_URL}/api/access/check`, {
      headers: { Accept: 'application/json', 'X-Access-Code': code },
    });

    return response.ok;
  } catch {
    return false;
  }
}

/**
 * Generate a fresh recipe from the form inputs.
 *
 * @param {object} params
 * @param {string} params.language  'ar' | 'en'
 * @param {object} params.setup     { method, roast, amountMl, taste }
 * @param {string} [params.progressId]  See watchProgress.
 */
export async function generateRecipe({ language, setup, progressId }) {
  return postJson('/api/recipes/generate', {
    language,
    method: setup.method,
    roast: setup.roast,
    ...(setup.amountMl ? { amount_ml: Number(setup.amountMl) } : {}),
    taste: setup.taste,
    origin: setup.origin,
    process: setup.process,
    flavor_notes: setup.flavorNotes,
    grinder: setup.grinder,
    serve: setup.serve,
    // Omitted entirely when blank, so the backend treats them as "not specified"
    // rather than as a zero.
    ...(setup.coffeeGrams ? { coffee_grams: Number(setup.coffeeGrams) } : {}),
    ...(setup.iceGrams ? { ice_grams: Number(setup.iceGrams) } : {}),
    ...(setup.roastedOn ? { roasted_on: setup.roastedOn } : {}),
    ...(progressId ? { progress_id: progressId } : {}),
    // Sent only when off: absent means on, which keeps older clients learning.
    ...(isLearningOn() ? {} : { use_taste_profile: false }),
    client_id: getClientId(),
  });
}

/**
 * Follow the agent's steps for a recipe request sent with `progressId`.
 * Polls until stopped; a failed poll is skipped, never thrown, because
 * watching must not get in the way of the recipe itself.
 *
 * @param {string} progressId
 * @param {(progress: {steps: string[], data: object}) => void} onUpdate
 * @returns {() => void} Stops watching.
 */
export function watchProgress(progressId, onUpdate) {
  let stopped = false;
  let timer;

  async function poll() {
    try {
      const response = await fetch(`${API_BASE_URL}/api/progress/${encodeURIComponent(progressId)}`, {
        headers: headers(),
      });
      if (response.ok && !stopped) {
        const payload = await response.json();
        if (!stopped && Array.isArray(payload.steps)) onUpdate({ steps: payload.steps, data: payload.data ?? {} });
      }
    } catch {
      // Offline for a moment, or an older server: try again next tick.
    }
    if (!stopped) timer = setTimeout(poll, 900);
  }

  timer = setTimeout(poll, 400);

  return () => {
    stopped = true;
    clearTimeout(timer);
  };
}

/**
 * Rewrite an existing recipe in the other language.
 *
 * Used when the user switches language while a recipe is on screen. The recipe
 * body is model output, so the frontend cannot retranslate it — but unlike a
 * regenerate, this keeps every brewing number exactly as it was.
 *
 * @param {object} params
 * @param {string} params.language  The language to translate INTO.
 * @param {object} params.recipe
 */
export async function translateRecipe({ language, recipe }) {
  return postJson('/api/recipes/translate', { language, recipe });
}

/**
 * Adjust an existing recipe based on the user's tasting feedback.
 *
 * @param {object} params
 * @param {string} params.language
 * @param {object} params.setup
 * @param {object} params.recipe            The recipe the user actually brewed.
 * @param {'sour'|'bitter'|'weak'|'strong'} params.feedback
 */
export async function adjustRecipe({ language, setup, recipe, feedback, progressId }) {
  return postJson('/api/recipes/adjust', {
    language,
    method: setup.method,
    roast: setup.roast,
    ...(setup.amountMl ? { amount_ml: Number(setup.amountMl) } : {}),
    taste: setup.taste,
    origin: setup.origin,
    process: setup.process,
    flavor_notes: setup.flavorNotes,
    grinder: setup.grinder,
    serve: setup.serve,
    // Omitted entirely when blank, so the backend treats them as "not specified"
    // rather than as a zero.
    ...(setup.coffeeGrams ? { coffee_grams: Number(setup.coffeeGrams) } : {}),
    ...(setup.iceGrams ? { ice_grams: Number(setup.iceGrams) } : {}),
    ...(setup.roastedOn ? { roasted_on: setup.roastedOn } : {}),
    ...(progressId ? { progress_id: progressId } : {}),
    // Sent only when off: absent means on, which keeps older clients learning.
    ...(isLearningOn() ? {} : { use_taste_profile: false }),
    client_id: getClientId(),
    feedback,
    recipe,
  });
}

/**
 * GET helper for the brew endpoints. Throws the backend's error code, like
 * postJson, so callers can show the translated message.
 *
 * @param {string} path
 * @param {string} key  The top-level key the payload must contain.
 */
async function getJson(path, key) {
  let response;
  try {
    response = await fetch(`${API_BASE_URL}${path}`, { headers: headers() });
  } catch (error) {
    console.error('[BrewMaster] Could not reach the API:', error);
    throw new Error('API_UNREACHABLE');
  }

  let payload = null;
  try {
    payload = await response.json();
  } catch {
    payload = null;
  }

  if (!response.ok || !payload?.[key]) {
    throw new Error(payload?.error ?? 'UNKNOWN');
  }

  return payload[key];
}

/**
 * One of this browser's own brews, in full, so it can be reopened. Uses the
 * offline copy when there is no connection, or the server takes too long.
 *
 * @param {number} brewId
 * @returns {Promise<{id, name, recipe, setup, language, feedback, share_token, brewed_at}>}
 */
export async function fetchBrew(brewId) {
  const saved = readOfflineLog().find((brew) => brew.id === brewId)?.details;
  if (saved && !navigator.onLine) return saved;

  const request = getJson(
    `/api/brews/${encodeURIComponent(brewId)}?client_id=${encodeURIComponent(getClientId())}`,
    'brew',
  );
  if (!saved) return request;

  return Promise.race([
    request.catch((error) => {
      if (error.message === 'API_UNREACHABLE' || error.message === 'UNKNOWN') return saved;
      throw error;
    }),
    new Promise((resolve) => setTimeout(resolve, 4000, saved)),
  ]);
}

/**
 * Name a brew and make it viewable by link. Calling it again renames it and
 * keeps the same link.
 *
 * @param {number} brewId
 * @param {string} name
 * @returns {Promise<{name: string, share_token: string}>}
 */
export async function shareBrew(brewId, name) {
  let response;
  try {
    response = await fetch(`${API_BASE_URL}/api/brews/${encodeURIComponent(brewId)}/share`, {
      method: 'POST',
      headers: headers({ 'Content-Type': 'application/json' }),
      body: JSON.stringify({ client_id: getClientId(), name }),
    });
  } catch (error) {
    console.error('[BrewMaster] Could not reach the API:', error);
    throw new Error('API_UNREACHABLE');
  }

  let payload = null;
  try {
    payload = await response.json();
  } catch {
    payload = null;
  }

  if (!response.ok || !payload?.share_token) {
    // Laravel's 422 has no `error` field, only `errors`.
    throw new Error(response.status === 422 ? 'VALIDATION' : payload?.error ?? 'UNKNOWN');
  }

  return payload;
}

/**
 * A recipe someone shared, by its link token. Needs no access code or client
 * id: the token is the whole permission.
 *
 * @param {string} token
 */
export async function fetchShared(token) {
  return getJson(`/api/shared/${encodeURIComponent(token)}`, 'shared');
}

/** The public link for a share token, on whatever host is serving the app. */
export function shareUrl(token) {
  return `${window.location.origin}/r/${token}`;
}

/**
 * Copy a shared recipe into this browser's own log, with the grind setting
 * re-expressed for `grinder`. Saving the same link again updates that copy.
 *
 * @param {string} token
 * @param {string} grinder  One of GRINDERS.
 * @returns {Promise<{brew_id: number, recipe: object}>}
 */
export async function saveShared(token, grinder) {
  let response;
  try {
    response = await fetch(`${API_BASE_URL}/api/shared/${encodeURIComponent(token)}/save`, {
      method: 'POST',
      headers: headers({ 'Content-Type': 'application/json' }),
      body: JSON.stringify({ client_id: getClientId(), grinder }),
    });
  } catch (error) {
    console.error('[BrewMaster] Could not reach the API:', error);
    throw new Error('API_UNREACHABLE');
  }

  let payload = null;
  try {
    payload = await response.json();
  } catch {
    payload = null;
  }

  if (!response.ok || !payload?.brew_id) {
    throw new Error(response.status === 422 ? 'VALIDATION' : payload?.error ?? 'UNKNOWN');
  }

  return payload;
}

/**
 * POST / PATCH / DELETE as this browser's client. Throws the backend's error
 * code; 'VALIDATION' for a 422, whose body has `errors` rather than `error`.
 *
 * @returns {Promise<object>} The JSON payload.
 */
async function send(method, path, body = {}) {
  let response;
  try {
    response = await fetch(`${API_BASE_URL}${path}`, {
      method,
      headers: headers({ 'Content-Type': 'application/json' }),
      body: JSON.stringify({ ...body, client_id: getClientId() }),
    });
  } catch (error) {
    console.error('[BrewMaster] Could not reach the API:', error);
    throw new Error('API_UNREACHABLE');
  }

  const payload = await response.json().catch(() => null);

  if (!response.ok || payload === null) {
    const code = { 422: 'VALIDATION', 429: 'RATE_LIMIT' }[response.status];
    throw new Error(code ?? payload?.error ?? 'UNKNOWN');
  }

  return payload;
}

/** Rename a brew and/or pin it: { name?, favourite? }. Does not share it. */
export const updateBrew = (id, changes) => send('PATCH', `/api/brews/${id}`, changes);

/** Delete a brew for good, with its share link and its rating. */
export const deleteBrew = (id) => send('DELETE', `/api/brews/${id}`);

/** Stop sharing a brew: its link stops working, and never works again. */
export const unshareBrew = (id) => send('DELETE', `/api/brews/${id}/share`);

/**
 * What this browser's ratings have taught the app; null if it cannot load.
 *
 * @returns {Promise<{rated: number, needed: number, overall: object, by_roast: object[]}|null>}
 */
export const fetchTasteProfile = () =>
  getJson(`/api/taste-profile?client_id=${encodeURIComponent(getClientId())}`, 'profile').catch(() => null);

/** The bags on this browser's shelf, newest first; [] if they cannot load. */
export const fetchBeans = () =>
  getJson(`/api/beans?client_id=${encodeURIComponent(getClientId())}`, 'beans').catch(() => []);

/** @param {{label, roaster, origin, process, roast, flavor_notes, roasted_on}} bean */
export const saveBean = async (bean) => (await send('POST', '/api/beans', bean)).bean;

/** @param {{label, roaster, roasted_on}} changes */
export const updateBean = async (id, changes) => (await send('PATCH', `/api/beans/${id}`, changes)).bean;

export const deleteBean = (id) => send('DELETE', `/api/beans/${id}`);

/**
 * Whether this browser's log has a recovery code. Also finishes a code
 * replacement whose answer never arrived (see setNextClientId).
 *
 * @returns {Promise<boolean|null>} null if the server could not be asked.
 */
export async function hasRecoveryCode() {
  const exists = async (id) => {
    const response = await fetch(`${API_BASE_URL}/api/recovery?client_id=${encodeURIComponent(id)}`, {
      headers: headers(),
    });
    if (!response.ok) throw new Error('UNKNOWN');
    return (await response.json()).exists === true;
  };

  try {
    const next = getNextClientId();
    if (next && (await exists(next))) adoptClientId(next);
    return await exists(getClientId());
  } catch {
    return null;
  }
}

/**
 * Make a recovery code. Replacing one moves everything to a new client id, so
 * the old code, and any browser that used it, stops working.
 *
 * @param {boolean} replace
 * @returns {Promise<string>} The code. The server cannot show it again.
 */
export async function createRecoveryCode(replace) {
  const next = replace ? newClientId() : null;
  if (next) setNextClientId(next);

  try {
    const result = await send('POST', '/api/recovery', next ? { new_client_id: next } : {});
    adoptClientId(result.client_id);
    return result.code;
  } catch (error) {
    if (next) {
      // Did it go through after all? Then follow the recipes; the user makes
      // another code. If the server said no, forget the new id.
      if (error.message === 'API_UNREACHABLE' || error.message === 'UNKNOWN') await hasRecoveryCode();
      else clearNextClientId();
    }
    throw error;
  }
}

/**
 * Switch this browser to the log a recovery code belongs to.
 *
 * @param {string} code
 * @returns {Promise<{recipes: number, beans: number}>}
 */
export async function restoreFromCode(code) {
  const result = await send('POST', '/api/recovery/restore', { code });
  adoptClientId(result.client_id);
  return result;
}
