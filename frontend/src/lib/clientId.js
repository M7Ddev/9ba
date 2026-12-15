/**
 * clientId.js
 * ---------------------------------------------------------------------------
 * The random id that this browser's recipes and bean shelf are stored under.
 *
 * Nobody signs in, so holding the id is what makes the recipes yours: treat it
 * as private, and never show it or put it in a link. A recovery code is how it
 * moves to another phone (see RecoveryPanel).
 */

const STORAGE_KEY = 'brewmaster.client_id';

/**
 * The id a code replacement is moving the recipes to. Stored before asking, so
 * a connection lost at the wrong moment cannot leave them under an id that no
 * browser knows.
 */
const NEXT_KEY = 'brewmaster.client_id_next';

/** Sent when storage is blocked. It is shared by every such browser. */
export const ANONYMOUS = 'anonymous';

export function newClientId() {
  // crypto.randomUUID is available in every browser Vite targets; the fallback
  // covers insecure origins, where it is undefined.
  return (crypto.randomUUID?.() ?? `${Date.now()}-${Math.random().toString(36).slice(2)}`)
    // The API validates this as alpha_dash, so strip anything else.
    .replace(/[^a-zA-Z0-9_-]/g, '');
}

/** Returns the stored id, creating one on first visit. */
export function getClientId() {
  try {
    const existing = localStorage.getItem(STORAGE_KEY);
    if (existing) return existing;

    const id = newClientId();
    localStorage.setItem(STORAGE_KEY, id);
    return id;
  } catch {
    // Private mode with storage disabled: the brew log simply will not persist.
    return ANONYMOUS;
  }
}

/** Use another id from now on. */
export function adoptClientId(id) {
  localStorage.setItem(STORAGE_KEY, id);
  localStorage.removeItem(NEXT_KEY);
}

export const getNextClientId = () => {
  try {
    return localStorage.getItem(NEXT_KEY);
  } catch {
    return null;
  }
};

export const setNextClientId = (id) => localStorage.setItem(NEXT_KEY, id);
export const clearNextClientId = () => localStorage.removeItem(NEXT_KEY);
