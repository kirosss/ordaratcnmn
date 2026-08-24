const VERSION = 'ordarat-pwa-v2.10.15.4';
const STATIC_CACHE = `${VERSION}-static`;
const RUNTIME_CACHE = `${VERSION}-runtime`;
const STATIC_ASSETS = ['./','./index.php','./assets/css/app.css?v=2.10.15.4','./assets/js/app.js?v=2.10.15.4','./pwa.js?v=2.10.15.4','./manifest.php','./assets/icons/icon-192.png','./assets/icons/icon-512.png'];

self.addEventListener('install', event => event.waitUntil(
  caches.open(STATIC_CACHE).then(c => c.addAll(STATIC_ASSETS)).then(() => self.skipWaiting())
));

self.addEventListener('activate', event => event.waitUntil(
  caches.keys()
    .then(keys => Promise.all(keys.filter(k => ![STATIC_CACHE, RUNTIME_CACHE].includes(k)).map(k => caches.delete(k))))
    .then(() => self.clients.claim())
));

self.addEventListener('message', event => {
  if (event.data?.type === 'CLEAR_ALL_CACHES') {
    event.waitUntil(
      caches.keys().then(keys => Promise.all(keys.map(k => caches.delete(k))))
        .then(() => self.clients.matchAll({type:'window', includeUncontrolled:true}))
        .then(clients => clients.forEach(client => client.postMessage({type:'PWA_CACHE_CLEARED'})))
    );
  }
});

self.addEventListener('push', event => {
  let data = {};
  try { data = event.data ? event.data.json() : {}; } catch (_) { data = {body: event.data ? event.data.text() : ''}; }
  const title = String(data.title || 'إشعار جديد');
  const absoluteUrl = new URL(String(data.url || './'), self.registration.scope).href;
  const absoluteImage = data.image ? new URL(String(data.image), self.registration.scope).href : undefined;
  const options = {
    body: String(data.body || ''),
    icon: data.icon ? new URL(String(data.icon), self.registration.scope).href : new URL('./assets/icons/icon-192.png', self.registration.scope).href,
    badge: data.badge ? new URL(String(data.badge), self.registration.scope).href : new URL('./assets/icons/icon-192.png', self.registration.scope).href,
    image: absoluteImage,
    dir: 'rtl',
    lang: 'ar',
    tag: data.tag || 'ordarat-notification',
    renotify: true,
    data: {url: absoluteUrl}
  };
  event.waitUntil(self.registration.showNotification(title, options));
});

self.addEventListener('notificationclick', event => {
  event.notification.close();
  const target = event.notification?.data?.url || './';
  event.waitUntil((async () => {
    const clients = await self.clients.matchAll({type:'window', includeUncontrolled:true});
    const same = clients.find(c => 'focus' in c);
    if (same) { try { await same.navigate(target); } catch (_) {} return same.focus(); }
    if (self.clients.openWindow) return self.clients.openWindow(target);
  })());
});

self.addEventListener('fetch', event => {
  const req = event.request;
  if (req.method !== 'GET') return;
  const url = new URL(req.url);
  if (url.origin !== location.origin) return;
  if (url.pathname.includes('/api.php') || url.pathname.includes('/admin/')) return;

  if (req.mode === 'navigate' || req.destination === 'document') {
    event.respondWith(
      fetch(req, {cache:'no-store'}).then(res => {
        const copy = res.clone();
        caches.open(RUNTIME_CACHE).then(c => c.put('./index.php', copy)).catch(()=>{});
        return res;
      }).catch(() => caches.match('./index.php').then(c => c || caches.match('./')))
    );
    return;
  }

  event.respondWith(
    caches.match(req).then(cached => {
      const network = fetch(req, {cache:'no-store'}).then(res => {
        if (res.ok && ['style','script','image','font'].includes(req.destination)) {
          const copy = res.clone();
          caches.open(RUNTIME_CACHE).then(c => c.put(req, copy)).catch(()=>{});
        }
        return res;
      }).catch(() => cached);
      return cached || network;
    })
  );
});
