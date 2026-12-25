/*
 * Inferno Forum service worker, version __VERSION__ (served by AppController).
 *
 * - Pages always come from the network: they are personal and change all the
 *   time. Only when the network fails does the worker answer, with a generic
 *   offline page that holds nothing about the visitor.
 * - Fingerprinted assets (/assets/…?v=…) and the board's look (theme,
 *   logos, icons in /data/appearance/, named after their content) never
 *   change, so they are kept and served from the cache.
 * - Push messages, encrypted for this browser, become notifications that open
 *   the board's page they are about.
 */
const worker = /** @type {ServiceWorkerGlobalScope} */ (/** @type {unknown} */ (self));
const VERSION = '__VERSION__';
const OFFLINE_URL = '__OFFLINE_URL__';
const RENEW_URL = '__RENEW_URL__';
const PAGES = `inferno-pages-${VERSION}`;
const ASSETS = 'inferno-assets';
const MAX_ASSETS = 80;

worker.addEventListener('install', (event) => {
  event.waitUntil((async () => {
    // Without cookies, so the offline page is the same for everyone using this browser.
    const response = await fetch(OFFLINE_URL, { credentials: 'omit', cache: 'no-store' });
    if (!response.ok) throw new Error(`Offline page: HTTP ${response.status}`);
    const html = await response.clone().text();
    await (await caches.open(PAGES)).put(OFFLINE_URL, response);
    const assets = await caches.open(ASSETS);
    const urls = [...html.matchAll(/(?:href|src)="([^"]*\/(?:assets|data\/appearance)\/[^"]+)"/g)].map((match) => new URL(match[1].replaceAll('&amp;', '&'), worker.location.href).href);
    await Promise.all(urls.map((url) => assets.add(url).catch(() => {})));
    await worker.skipWaiting();
  })());
});

worker.addEventListener('activate', (event) => {
  event.waitUntil((async () => {
    for (const key of await caches.keys()) {
      if (key.startsWith('inferno-pages-') && key !== PAGES) await caches.delete(key);
    }
    // Page requests start while the worker is still waking up, so it never slows them down.
    await worker.registration.navigationPreload?.enable();
    await worker.clients.claim();
  })());
});

worker.addEventListener('fetch', (event) => {
  const { request } = event;
  if (request.method !== 'GET') return;
  const url = new URL(request.url);
  if (url.origin !== worker.location.origin) return;
  if (request.mode === 'navigate') {
    event.respondWith((async () => {
      try {
        return (await event.preloadResponse) ?? await fetch(request);
      } catch {
        return (await caches.match(OFFLINE_URL, { cacheName: PAGES })) ?? Response.error();
      }
    })());
  } else if ((url.pathname.includes('/assets/') && url.searchParams.has('v')) || url.pathname.includes('/data/appearance/')) {
    event.respondWith(cachedAsset(request));
  }
});

/** @param {Request} request */
async function cachedAsset(request) {
  const cache = await caches.open(ASSETS);
  const cached = await cache.match(request);
  if (cached) return cached;
  const response = await fetch(request);
  if (response.ok && response.type === 'basic') {
    await cache.put(request, response.clone());
    const keys = await cache.keys();
    await Promise.all(keys.slice(0, Math.max(0, keys.length - MAX_ASSETS)).map((key) => cache.delete(key)));
  }
  return response;
}

worker.addEventListener('push', (event) => {
  let message = null;
  try {
    message = event.data?.json() ?? null;
  } catch {
    message = null;
  }
  if (!message || typeof message.title !== 'string') return;
  /** @type {NotificationOptions & { timestamp?: number }} */
  const options = {
    body: message.body ?? '',
    icon: message.icon,
    badge: message.badge,
    tag: message.tag,
    timestamp: message.timestamp,
    data: { url: message.url },
  };
  event.waitUntil(worker.registration.showNotification(message.title, options));
});

worker.addEventListener('notificationclick', (event) => {
  event.notification.close();
  const target = new URL(event.notification.data?.url ?? './', worker.location.href);
  // Notifications only ever lead to the board itworker.
  if (target.origin !== worker.location.origin) return;
  event.waitUntil((async () => {
    const windows = await worker.clients.matchAll({ type: 'window', includeUncontrolled: true });
    const open = windows.find((client) => client.url === target.href);
    return open ? open.focus() : worker.clients.openWindow(target.href);
  })());
});

// The browser replaced the subscription (it expired or was renewed): tell the board.
worker.addEventListener('pushsubscriptionchange', (event) => {
  event.waitUntil((async () => {
    const previous = event.oldSubscription;
    const current = event.newSubscription ?? (previous ? await worker.registration.pushManager.subscribe(previous.options) : null);
    if (!previous || !current) return;
    await fetch(RENEW_URL, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ old_endpoint: previous.endpoint, subscription: current.toJSON() }),
    });
  })());
});
