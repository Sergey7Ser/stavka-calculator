// Cache only the public calculator document; project and client data stay in the page's local storage.
const CACHE = 'stroysmeta-field-20261201-2';
const base = new URL('./', self.location.href);
const assets = new Set(['stroysmeta.webmanifest','stroysmeta-192.png','stroysmeta-512.png'].map(name=>new URL(name,base).href));
const primaryHost = ['calculiator-stroika.ru','www.calculiator-stroika.ru'].includes(base.hostname);
const routes = new Set([new URL('stroyka.html', base).pathname]);
if (['calculiator-stroika.ru', 'www.calculiator-stroika.ru', 'localhost', '127.0.0.1'].includes(base.hostname)) {
  routes.add(base.pathname);
  routes.add(new URL('index.html', base).pathname);
}
function pageKey(url) {
  const u = new URL(url);
  return u.origin === base.origin && routes.has(u.pathname) ? u.origin + u.pathname : null;
}
async function cachePage(cache, key, response) {
  if (response.ok && (response.headers.get('Content-Type') || '').includes('text/html') &&
      (await response.clone().text()).includes('data-release="2026-12-company-2"')) {
    await cache.put(key, response.clone());
    if(primaryHost) {
      for(const alias of [base.href,new URL('index.html',base).href]) if(alias!==key) await cache.put(alias,response.clone());
    }
    return true;
  }
  return false;
}
self.addEventListener('install', e => e.waitUntil(self.skipWaiting()));
self.addEventListener('activate', e => e.waitUntil(self.clients.claim()));
self.addEventListener('message', e => {
  if (e.data?.type !== 'prepare' || !e.ports[0]) return;
  e.waitUntil((async () => {
    const key = pageKey(e.data.url);
    let ok = false;
    if (key) {
      const cache = await caches.open(CACHE);
      ok = Boolean(await cache.match(key));
      if (!ok) try { ok = await cachePage(cache, key, await fetch(key, {cache:'reload'})); } catch {}
    }
    e.ports[0].postMessage(ok);
    if(ok && primaryHost) {
      const cache=await caches.open(CACHE);
      await Promise.allSettled([...assets].map(async url=>{if(!await cache.match(url)) await cache.add(url);}));
    }
  })().catch(() => e.ports[0].postMessage(false)));
});
self.addEventListener('fetch', e => {
  if (e.request.method !== 'GET') return;
  if (assets.has(e.request.url)) {
    e.respondWith((async()=>{const cache=await caches.open(CACHE);return await cache.match(e.request) || fetch(e.request);})());return;
  }
  if (e.request.mode !== 'navigate') return;
  const key = pageKey(e.request.url);
  if (!key) return;
  e.respondWith((async () => {
    const cache=await caches.open(CACHE);
    try {
      const response=await fetch(e.request);
      if (response.ok) { await cachePage(cache,key,response); return response; }
      if (response.status<500) return response;
      return await cache.match(key) || response;
    } catch(error) {
      const stored=await cache.match(key);
      if(stored)return stored;
      throw error;
    }
  })());
});
