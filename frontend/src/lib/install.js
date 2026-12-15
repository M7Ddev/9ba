/**
 * install.js
 * ---------------------------------------------------------------------------
 * Installing the site as an app, and the service worker that lets it open
 * offline.
 */

let promptEvent = null;
const listeners = new Set();

const notify = () => listeners.forEach((listener) => listener());

if (typeof window !== 'undefined') {
  // Chrome and Edge fire this once, possibly before React has mounted.
  window.addEventListener('beforeinstallprompt', (event) => {
    event.preventDefault();
    promptEvent = event;
    notify();
  });

  window.addEventListener('appinstalled', () => {
    promptEvent = null;
    notify();
  });
}

export function onInstallChange(listener) {
  listeners.add(listener);
  return () => listeners.delete(listener);
}

/** @returns {'prompt'|'ios'|null} How this browser can install the app, if it can. */
export function installMethod() {
  const installed =
    window.matchMedia('(display-mode: standalone)').matches || navigator.standalone === true;
  if (installed) return null;
  if (promptEvent) return 'prompt';

  // iPads call themselves Macs, but no Mac has a touch screen.
  const ios =
    /iPhone|iPad|iPod/.test(navigator.userAgent) ||
    (/Macintosh/.test(navigator.userAgent) && navigator.maxTouchPoints > 1);
  return ios ? 'ios' : null;
}

export async function promptInstall() {
  const event = promptEvent;
  // The browser allows each event to be used once.
  promptEvent = null;
  await event?.prompt();
  notify();
}

export function registerServiceWorker() {
  if (!('serviceWorker' in navigator)) return;

  window.addEventListener('load', () => {
    navigator.serviceWorker.register('/sw.js').catch((error) => {
      console.error('[BrewMaster] Offline support is off:', error);
    });
  });
}
