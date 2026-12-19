// sw.js - Service Worker for BHW Offline Data Collection (P.D. Monfort North)
const CACHE_NAME = 'bfms-bhw-offline-v1';

const PRECACHE_ASSETS = [
  'assets/css/style.css',
  'assets/js/main.js',
  'assets/js/bhw-offline.js',
  'assets/img/logo.jpg',
  'manifest.json',
  'https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css',
  'https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css',
  'https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js'
];

self.addEventListener('install', (event) => {
  event.waitUntil(
    caches.open(CACHE_NAME).then((cache) => {
      return Promise.allSettled(
        PRECACHE_ASSETS.map((url) =>
          cache.add(new Request(url, { cache: 'reload' })).catch(() => null)
        )
      );
    }).then(() => self.skipWaiting())
  );
});

self.addEventListener('activate', (event) => {
  event.waitUntil(
    caches.keys().then((keys) =>
      Promise.all(
        keys.filter((k) => k !== CACHE_NAME).map((k) => caches.delete(k))
      )
    ).then(() => self.clients.claim())
  );
});

// Listen for explicit precache message from the BHW Offline Collector page
self.addEventListener('message', (event) => {
  if (event.data && event.data.type === 'CACHE_OFFLINE_PAGE' && event.data.url) {
    event.waitUntil(
      caches.open(CACHE_NAME).then((cache) =>
        fetch(event.data.url, { credentials: 'include' })
          .then((resp) => {
            if (resp && resp.ok) {
              return cache.put(event.data.url, resp.clone());
            }
          })
          .catch(() => null)
      )
    );
  }
});

self.addEventListener('fetch', (event) => {
  const req = event.request;
  if (req.method !== 'GET') return;

  const url = new URL(req.url);

  // Never cache sync API endpoint
  if (url.search.includes('page=bhw/sync')) {
    return;
  }

  // Static assets & CDN libraries: cache-first with background refresh
  const isStaticAsset =
    url.pathname.includes('/assets/') ||
    url.pathname.endsWith('manifest.json') ||
    url.hostname.includes('cdn.jsdelivr.net') ||
    url.hostname.includes('fonts.googleapis.com') ||
    url.hostname.includes('fonts.gstatic.com');

  if (isStaticAsset) {
    event.respondWith(
      caches.match(req).then((cached) => {
        const networkFetch = fetch(req)
          .then((resp) => {
            if (resp && (resp.ok || resp.type === 'opaque')) {
              const copy = resp.clone();
              caches.open(CACHE_NAME).then((cache) => cache.put(req, copy));
            }
            return resp;
          })
          .catch(() => cached);
        return cached || networkFetch;
      })
    );
    return;
  }

  // BHW Offline Collector HTML page: network-first, fall back to cached page when offline
  if (req.mode === 'navigate' && url.search.includes('page=bhw/offline')) {
    event.respondWith(
      fetch(req)
        .then((resp) => {
          if (resp && resp.ok) {
            const copy = resp.clone();
            caches.open(CACHE_NAME).then((cache) => cache.put(req, copy));
          }
          return resp;
        })
        .catch(() =>
          caches.match(req).then((cached) => {
            if (cached) return cached;
            return caches.match('index.php?page=bhw/offline');
          })
        )
    );
  }
});
