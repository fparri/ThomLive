const CACHE_PREFIX = 'thomlive-shell-';
const CACHE_NAME = `${CACHE_PREFIX}v80-resilience`;
const APP_VERSION = '80';
const APP_SHELL = [
  './',
  './index.html',
  './styles.css?v=80',
  './premium.css?v=80',
  './app.js?v=80',
  './js/utils.js?v=80',
  './js/origin-weather.js?v=80',
  './js/i18n.js?v=80',
  './js/score-explanation.js?v=80',
  './js/exceptional-localities.js?v=80',
  './js/relief-return.js?v=80',
  './js/storage.js?v=80',
  './js/pwa.js?v=80',
  './vendor/leaflet/leaflet.css?v=80',
  './vendor/leaflet/leaflet.js?v=80',
  './vendor/leaflet/leaflet-heat.js?v=80',
  './locales/it.json?v=80',
  './locales/en.json?v=80',
  './locales/fr.json?v=80',
  './locales/pt.json?v=80',
  './locales/de.json?v=80',
  './locales/es.json?v=80',
  './locales/el.json?v=80',
  './manifest.json?v=80',
  './assets/app-icon.png',
  './assets/icons/favicon-16.png',
  './assets/icons/favicon-32.png',
  './assets/icons/apple-touch-icon.png',
  './assets/icons/icon-192.png',
  './assets/icons/icon-512.png',
];

function cleanPathname(url) {
  return new URL(url).pathname;
}

function isAppDocument(pathname) {
  return pathname.endsWith('/index.html')
    || pathname.endsWith('/app.js')
    || pathname.endsWith('/styles.css')
    || pathname.endsWith('/premium.css')
    || pathname.endsWith('/manifest.json')
    || pathname.endsWith('/sw.js')
    || pathname.includes('/js/')
    || pathname.includes('/locales/');
}

function isFreshFirstRequest(url, request) {
  if (request.mode === 'navigate' || request.headers.get('accept')?.includes('text/html')) return true;
  return isAppDocument(cleanPathname(url));
}

async function cacheShell() {
  const cache = await caches.open(CACHE_NAME);
  await Promise.all(APP_SHELL.map(async (asset) => {
    const response = await fetch(asset, { cache: 'reload' });
    if (!response.ok) throw new Error(`Shell asset non disponibile: ${asset}`);
    await cache.put(asset, response);
  }));
}

self.addEventListener('install', (event) => {
  // Non chiamiamo skipWaiting automaticamente: la UI decide quando attivare l'update.
  event.waitUntil(cacheShell());
});

self.addEventListener('message', (event) => {
  if (event.data?.type === 'SKIP_WAITING') {
    self.skipWaiting();
  }
});

self.addEventListener('activate', (event) => {
  event.waitUntil((async () => {
    const names = await caches.keys();
    await Promise.all(names
      .filter((name) => name.startsWith(CACHE_PREFIX) && name !== CACHE_NAME)
      .map((name) => caches.delete(name)));
    await self.clients.claim();
  })());
});

async function cacheResponse(request, response) {
  if (!response?.ok) return response;
  const cache = await caches.open(CACHE_NAME);
  await cache.put(request, response.clone());
  return response;
}

async function networkFirst(request) {
  try {
    return await cacheResponse(request, await fetch(request, { cache: 'no-store' }));
  } catch {
    const cached = await caches.match(request, { ignoreSearch: false });
    if (cached) return cached;
    if (request.mode === 'navigate') return caches.match('./index.html');
    throw new Error('Risorsa non disponibile offline');
  }
}

async function cacheFirst(request) {
  const cached = await caches.match(request, { ignoreSearch: false });
  if (cached) return cached;
  return cacheResponse(request, await fetch(request));
}

self.addEventListener('fetch', (event) => {
  const url = new URL(event.request.url);

  if (url.pathname.includes('/api/') || url.pathname.endsWith('/admin.html') || url.pathname.endsWith('/admin.js')) return;
  if (event.request.method !== 'GET' || url.origin !== self.location.origin) return;

  event.respondWith(isFreshFirstRequest(url, event.request)
    ? networkFirst(event.request)
    : cacheFirst(event.request));
});
