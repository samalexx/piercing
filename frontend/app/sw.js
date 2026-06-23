// Service Worker v2 — принудительное обновление кеша
const CACHE_NAME = 'piercing-cache-v2';

// При установке — сразу активируемся, не ждём закрытия вкладок
self.addEventListener('install', function(event) {
    self.skipWaiting();
});

// При активации — удаляем все старые кеши
self.addEventListener('activate', function(event) {
    event.waitUntil(
        caches.keys().then(function(cacheNames) {
            return Promise.all(
                cacheNames.map(function(name) {
                    if (name !== CACHE_NAME) {
                        return caches.delete(name);
                    }
                })
            );
        }).then(function() {
            // Немедленно захватываем контроль над всеми вкладками
            return self.clients.claim();
        })
    );
});

// Всегда загружаем с сервера, не используем кеш
self.addEventListener('fetch', function(event) {
    event.respondWith(
        fetch(event.request).catch(function() {
            return caches.match(event.request);
        })
    );
});