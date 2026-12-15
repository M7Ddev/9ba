/**
 * offlineLog.js
 * ---------------------------------------------------------------------------
 * The last recipe log the server sent, whole recipes included, so saved recipes
 * open without internet. Kept with the client id it belongs to: after a
 * recovery code switches this browser to another log, the old copy is ignored.
 */

import { getClientId } from './clientId.js';

const STORAGE_KEY = 'brewmaster.offline_log';

export function saveOfflineLog(brews) {
  try {
    localStorage.setItem(STORAGE_KEY, JSON.stringify({ client: getClientId(), brews }));
  } catch {
    // Storage full or blocked: the app just needs internet, as before.
  }
}

/** @returns {Array<object>} */
export function readOfflineLog() {
  try {
    const saved = JSON.parse(localStorage.getItem(STORAGE_KEY));
    return saved?.client === getClientId() && Array.isArray(saved.brews) ? saved.brews : [];
  } catch {
    return [];
  }
}
