// Roadlog service worker: hace la app instalable y abre la última versión cargada sin conexión.
// Las llamadas a la API (api/...) van siempre a la red y nunca se cachean.
// Funciona igual si la app está en la raíz del dominio o en una subcarpeta (/roadlog/).
const CACHE = 'roadlog-shell-v2';
const SCOPE = new URL('./', self.location).pathname;   // '/' o '/roadlog/'
const SHELL = ['./', 'manifest.webmanifest', 'icon-192.png', 'icon-512.png', 'favicon.png'];
self.addEventListener('install', e => {
  e.waitUntil(caches.open(CACHE).then(c => c.addAll(SHELL)).then(() => self.skipWaiting()));
});
self.addEventListener('activate', e => {
  e.waitUntil(caches.keys().then(ks => Promise.all(ks.filter(k => k !== CACHE).map(k => caches.delete(k)))).then(() => self.clients.claim()));
});
self.addEventListener('fetch', e => {
  const u = new URL(e.request.url);
  if (e.request.method !== 'GET' || u.origin !== location.origin) return;
  if (!u.pathname.startsWith(SCOPE) || u.pathname.startsWith(SCOPE + 'api/')) return;
  if (e.request.mode === 'navigate') {
    // red primero, para que una versión nueva aparezca en seguida; la copia cacheada solo sin conexión
    e.respondWith(fetch(e.request).then(r => { const copy = r.clone(); caches.open(CACHE).then(c => c.put('./', copy)); return r; }).catch(() => caches.match('./')));
    return;
  }
  const rel = u.pathname.slice(SCOPE.length);
  if (SHELL.includes(rel)) e.respondWith(caches.match(e.request).then(r => r || fetch(e.request)));
});
