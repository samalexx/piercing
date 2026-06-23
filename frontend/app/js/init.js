// Service Worker — принудительное обновление кеша при новом деплое
if ('serviceWorker' in navigator) {
    navigator.serviceWorker.register('/app/sw.js').then(function(reg) {
        // Если есть ожидающий worker — значит вышла новая версия
        if (reg.waiting) {
            reg.waiting.postMessage({action: 'skipWaiting'});
            window.location.reload();
        }
        // Слушаем новых workers
        reg.addEventListener('updatefound', function() {
            var newWorker = reg.installing;
            newWorker.addEventListener('statechange', function() {
                if (newWorker.state === 'installed' && navigator.serviceWorker.controller) {
                    newWorker.postMessage({action: 'skipWaiting'});
                    window.location.reload();
                }
            });
        });
    }).catch(function() {
        // Service Worker не поддерживается — игнорируем
    });
    // При активации нового worker — перезагружаем страницу
    navigator.serviceWorker.addEventListener('controllerchange', function() {
        window.location.reload();
    });
}

var ws_globals = {};

ws_globals.apiBase = '/api/v1';

ws_globals.currentUser = null;

ws_globals.token = localStorage.getItem('piercing_token');

ws_globals.api = {
    request: function(method, path, data, callback) {
        var xhr = new XMLHttpRequest();
        xhr.open(method, ws_globals.apiBase + path, true);
        xhr.setRequestHeader('Content-Type', 'application/json');
        xhr.setRequestHeader('Accept', 'application/json');

        if (ws_globals.token) {
            xhr.setRequestHeader('Authorization', 'Bearer ' + ws_globals.token);
        }

        xhr.onload = function() {
            var response;
            try {
                response = JSON.parse(xhr.responseText || '{}');
            } catch(e) {
                response = {error: true, message: 'Ошибка сервера'};
            }
            if (response.error && response.message) {
                if (typeof App !== 'undefined' && typeof App.showNotify === 'function') {
                    App.showNotify(response.message);
                }
            }
            if (callback) callback(response, xhr.status);
        };

        xhr.onerror = function() {
            if (typeof App !== 'undefined' && typeof App.showNotify === 'function') {
                App.showNotify('Ошибка сети');
            }
            if (callback) callback({error: true, message: 'Network error'}, 0);
        };

        xhr.send(data ? JSON.stringify(data) : null);
    },

    get: function(path, callback) {
        this.request('GET', path, null, callback);
    },

    post: function(path, data, callback) {
        this.request('POST', path, data, callback);
    },

    put: function(path, data, callback) {
        this.request('PUT', path, data, callback);
    },

    del: function(path, callback) {
        this.request('DELETE', path, null, callback);
    }
};

ws_globals.formatMoney = function(value) {
    return new Intl.NumberFormat('ru-RU', {
        style: 'currency',
        currency: 'RUB',
        minimumFractionDigits: 0,
        maximumFractionDigits: 0
    }).format(value);
};

ws_globals.formatDate = function(dateStr) {
    if (!dateStr) return '';
    var d = new Date(dateStr);
    return d.toLocaleDateString('ru-RU');
};

// Global error handler — shows toast for unhandled JS errors
window.onerror = function(msg, url, line, col, err) {
    if (typeof App !== 'undefined' && typeof App.showNotify === 'function') {
        App.showNotify('Произошла ошибка');
    }
    return false;
};