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
import { getClientId } from './clientId.js';
import { getAccessCode } from './accessCode.js';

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
 * @returns {Promise<object>} { found, bean_name, origin, process, roast, flavor_notes }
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
 * The user's recent brews, for the history panel.
 *
 * @returns {Promise<Array<object>>}
 */
export async function fetchBrews() {
  try {
    const response = await fetch(
      `${API_BASE_URL}/api/brews?client_id=${encodeURIComponent(getClientId())}`,
      { headers: headers() },
    );
    if (!response.ok) return [];

    const payload = await response.json();
    return payload.brews ?? [];
  } catch {
    return [];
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
 */
export async function generateRecipe({ language, setup }) {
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
    client_id: getClientId(),
  });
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
export async function adjustRecipe({ language, setup, recipe, feedback }) {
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
 * One of this browser's own brews, in full, so it can be reopened.
 *
 * @param {number} brewId
 * @returns {Promise<{id, name, recipe, setup, language, feedback, share_token, brewed_at}>}
 */
export async function fetchBrew(brewId) {
  return getJson(
    `/api/brews/${encodeURIComponent(brewId)}?client_id=${encodeURIComponent(getClientId())}`,
    'brew',
  );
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

/** The bags on this browser's shelf, newest first; [] if they cannot load. */
export const fetchBeans = () =>
  getJson(`/api/beans?client_id=${encodeURIComponent(getClientId())}`, 'beans').catch(() => []);

/** @param {{label, origin, process, roast, flavor_notes, roasted_on}} bean */
export const saveBean = async (bean) => (await send('POST', '/api/beans', bean)).bean;

/** @param {{label, roasted_on}} changes */
export const updateBean = async (id, changes) => (await send('PATCH', `/api/beans/${id}`, changes)).bean;

export const deleteBean = (id) => send('DELETE', `/api/beans/${id}`);
