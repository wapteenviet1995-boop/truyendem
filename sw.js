/* Root-scoped service worker for the Truyện Đêm installable web app.
   Forward share-target POST requests unchanged so the PHP endpoint can read
   title, text and url from the standard form body. */
self.addEventListener('install', function (event) {
  self.skipWaiting();
});
self.addEventListener('activate', function (event) {
  event.waitUntil(self.clients.claim());
});
self.addEventListener('fetch', function (event) {
  var url = new URL(event.request.url);
  if (event.request.method === 'POST' && url.origin === self.location.origin && (url.pathname === '/ai-import.php' || url.pathname === '/gemini-share.php')) {
    event.respondWith(fetch(event.request));
  }
});
