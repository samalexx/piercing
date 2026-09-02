// Воркер нужен только чтобы удалить кеши от старых версий приложения
if ('serviceWorker' in navigator) {
    navigator.serviceWorker.register('/app/sw.js').catch(function() {
        // Не поддерживается — ничего страшного
    });
}

var ws_globals = {};

ws_globals.apiBase = '/api/v1';

// Хеш сборки, проставлен в index.php
ws_globals.build = window.WS_BUILD || null;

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
    },

    // Токен нельзя передать через <a href>, поэтому качаем blob вручную
    download: function(path, callback) {
        var xhr = new XMLHttpRequest();
        xhr.open('GET', ws_globals.apiBase + path, true);
        xhr.responseType = 'blob';

        if (ws_globals.token) {
            xhr.setRequestHeader('Authorization', 'Bearer ' + ws_globals.token);
        }

        var done = function(ok, message) {
            if (!ok && typeof App !== 'undefined' && typeof App.showNotify === 'function') {
                App.showNotify(message || 'Не удалось выгрузить отчёт');
            }
            if (callback) callback(ok, message);
        };

        xhr.onload = function() {
            if (xhr.status < 200 || xhr.status >= 300) {
                // Вместо файла пришёл JSON с ошибкой — достаём текст из blob
                var reader = new FileReader();
                reader.onload = function() {
                    var message = 'Не удалось выгрузить отчёт';
                    try {
                        var parsed = JSON.parse(reader.result || '{}');
                        if (parsed.message) message = parsed.message;
                    } catch (e) {}
                    done(false, message);
                };
                reader.onerror = function() { done(false); };
                reader.readAsText(xhr.response);
                return;
            }

            var filename = 'report.xlsx';
            var disposition = xhr.getResponseHeader('Content-Disposition') || '';
            var match = disposition.match(/filename="?([^"]+)"?/);
            if (match) filename = match[1];

            var url = URL.createObjectURL(xhr.response);
            var link = document.createElement('a');
            link.href = url;
            link.download = filename;
            document.body.appendChild(link);
            link.click();
            document.body.removeChild(link);
            setTimeout(function() { URL.revokeObjectURL(url); }, 1000);

            done(true);
        };

        xhr.onerror = function() {
            done(false, 'Ошибка сети');
        };

        xhr.send(null);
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

// Раз в 5 минут и при возврате на вкладку проверяем, не вышла ли новая версия
ws_globals.watchBuild = function() {
    if (!ws_globals.build) return;

    var CHECK_INTERVAL = 5 * 60 * 1000;
    var reloading = false;

    var check = function() {
        if (reloading || document.hidden) return;

        var xhr = new XMLHttpRequest();
        xhr.open('GET', '/build.php', true);
        xhr.onload = function() {
            if (xhr.status !== 200) return;
            var build;
            try {
                build = JSON.parse(xhr.responseText || '{}').build;
            } catch (e) {
                return;
            }
            if (build && build !== ws_globals.build) {
                reloading = true;
                window.location.reload();
            }
        };
        xhr.send(null);
    };

    setInterval(check, CHECK_INTERVAL);
    document.addEventListener('visibilitychange', function() {
        if (!document.hidden) check();
    });
};

ws_globals.watchBuild();

// Тост на любую необработанную ошибку JS
window.onerror = function(msg, url, line, col, err) {
    if (typeof App !== 'undefined' && typeof App.showNotify === 'function') {
        App.showNotify('Произошла ошибка');
    }
    return false;
};
