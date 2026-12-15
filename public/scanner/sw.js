const cacheName = 'unipass-gate-shell-v2';
const paths = ['/scanner/index.html','/scanner/scanner.css','/scanner/scanner.js','/scanner/locale.js','/scanner/manifest.webmanifest','/scanner/icon-192.png','/scanner/icon-512.png'];
self.addEventListener('install',event=>event.waitUntil(caches.open(cacheName).then(cache=>cache.addAll(paths)).then(()=>self.skipWaiting())));
self.addEventListener('activate',event=>event.waitUntil(caches.keys().then(keys=>Promise.all(keys.filter(x=>x.startsWith('unipass-gate-shell-')&&x!==cacheName).map(x=>caches.delete(x)))).then(()=>self.clients.claim())));
self.addEventListener('fetch',event=>{
  const url=new URL(event.request.url);
  if (event.request.method!=='GET'||url.origin!==self.location.origin||!paths.includes(url.pathname)) return;
  event.respondWith(caches.open(cacheName).then(cache=>cache.match(url.pathname)).then(hit=>hit||fetch(event.request)));
});
