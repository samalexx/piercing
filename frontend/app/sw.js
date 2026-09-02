// Кеш держится на версиях в URL, воркер только чистит старые кеши
const CACHE_PREFIX = 'piercing-cache-';

self.addEventListener('install', function() {
    self.skipWaiting();
});

self.addEventListener('activate', function(event) {
    event.waitUntil(
        caches.keys().then(function(names) {
            return Promise.all(names.map(function(name) {
                if (name.indexOf(CACHE_PREFIX) === 0) {
                    return caches.delete(name);
                }
            }));
        }).then(function() {
            return self.clients.claim();
        })
    );
});

// Обработчика fetch нет специально — пусть браузер ходит в сеть сам

self.addEventListener('message', function(event) {
    if (event.data && event.data.action === 'skipWaiting') {
        self.skipWaiting();
    }
});
