/*
  Service worker: lets the app open without internet, or while the server is
  still waking up. Laravel serves this file at /sw.js (ServiceWorkerController).

  It only keeps the app itself. API answers never go through here; the recipe
  log has its own offline copy (src/lib/offlineLog.js).
*/

const CACHE = 'sabba-v1';
const SHELL = '/';

/** How long a page load may wait for the server before the saved copy is used. */
const PATIENCE_MS = 4000;

self.addEventListener('install', (event) => {
  event.waitUntil(
    fetch(SHELL, { cache: 'no-store' })
      .then(saveShell)
      .then(() => self.skipWaiting()),
  );
});

self.addEventListener('activate', (event) => {
  event.waitUntil(
    caches
      .keys()
      .then((keys) => Promise.all(keys.filter((key) => key !== CACHE).map((key) => caches.delete(key))))
      .then(() => self.clients.claim()),
  );
});

self.addEventListener('fetch', (event) => {
  const { request } = event;
  const url = new URL(request.url);

  if (request.method !== 'GET' || url.origin !== self.location.origin) return;

  if (request.mode === 'navigate') {
    event.respondWith(openPage(event, url));
  } else if (url.pathname.startsWith('/app/')) {
    event.respondWith(openFile(event));
  }
});

/** The server's page if it answers in time, else the saved one. */
async function openPage(event, url) {
  const fresh = fetch(event.request).then((response) => {
    // Only "/" is saved: a /r/<token> page carries that recipe's preview tags.
    if (response.ok && url.pathname === SHELL) {
      event.waitUntil(saveShell(response.clone()).catch(() => {}));
    }
    return response;
  });
  event.waitUntil(fresh.catch(() => {}));

  const saved = await caches.match(SHELL);
  if (!saved) return fresh;

  const late = new Promise((resolve) => setTimeout(resolve, PATIENCE_MS, saved));
  const answer = fresh.then((response) => (response.status >= 500 ? saved : response)).catch(() => saved);

  return Promise.race([answer, late]);
}

/** Built files. Hashed names never change; the rest are refreshed for next time. */
async function openFile(event) {
  const { request } = event;
  const cache = await caches.open(CACHE);
  const saved = await cache.match(request);

  if (saved && new URL(request.url).pathname.startsWith('/app/assets/')) return saved;

  const fresh = fetch(request).then(async (response) => {
    if (response.ok) await cache.put(request, response.clone());
    return response;
  });

  if (!saved) return fresh;
  event.waitUntil(fresh.catch(() => {}));
  return saved;
}

/**
 * Save the page and every file it uses, then drop files only older versions
 * used. The page is written last, so a half-finished download can never leave a
 * saved page pointing at files that are not there.
 */
async function saveShell(response) {
  const html = await response.clone().text();
  // Not our page: a host's "starting up" screen, for instance.
  if (!response.ok || !html.includes('id="root"')) throw new Error('Not the app');

  const files = [...html.matchAll(/(?:src|href)="(\/app\/[^"]+)"/g)].map((match) => match[1]);
  const cache = await caches.open(CACHE);

  for (const file of files) {
    if (!(await cache.match(file))) await cache.add(file);
  }
  await cache.put(SHELL, response);

  for (const request of await cache.keys()) {
    const { pathname } = new URL(request.url);
    if (pathname.startsWith('/app/assets/') && !files.includes(pathname)) await cache.delete(request);
  }
}
