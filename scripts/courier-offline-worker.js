const prefix = 'dental-courier-shell-'
const cacheName = prefix + revision
const shell = '/?courier-offline-shell=1'

self.addEventListener('install', event => {
  event.waitUntil((async () => {
    const cache = await caches.open(cacheName)
    await cache.addAll([shell, ...assets])
    await self.skipWaiting()
  })())
})

self.addEventListener('activate', event => {
  event.waitUntil((async () => {
    const names = await caches.keys()
    await Promise.all(names.filter(name => name.startsWith(prefix) && name !== cacheName)
      .map(name => caches.delete(name)))
    await self.clients.claim()
  })())
})

self.addEventListener('fetch', event => {
  const { request } = event
  const url = new URL(request.url)
  if (request.method !== 'GET' || url.origin !== self.location.origin) return
  if (request.mode === 'navigate' && url.pathname === '/') {
    event.respondWith(fetch(request).catch(async () =>
      (await (await caches.open(cacheName)).match(shell)) ?? Response.error()))
  } else if (assets.includes(url.pathname) && !url.search) {
    event.respondWith((async () =>
      (await (await caches.open(cacheName)).match(request)) ?? fetch(request))())
  }
})
