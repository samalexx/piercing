#!/bin/bash
# Скрипт деплоя piercing-dashboard на хостинг
# Использование: ./deploy.sh user@host:/path/to/www

set -e

DIST="dist"
SERVER="$1"

echo "=== Сборка проекта для деплоя ==="

# Создаём чистую папку dist
rm -rf "$DIST"
mkdir -p "$DIST"

# Копируем фронтенд
echo "Копируем фронтенд..."
cp -r frontend/* "$DIST/"

# Копируем бэкенд
echo "Копируем бэкенд..."
mkdir -p "$DIST/backend"
cp -r backend/api.php "$DIST/backend/"
cp -r backend/.htaccess "$DIST/backend/"
cp -r backend/inc "$DIST/backend/"
cp -r backend/src "$DIST/backend/"
cp -r backend/framework "$DIST/backend/"
cp -r backend/composer.json "$DIST/backend/"
cp -r backend/composer.lock "$DIST/backend/"

# Копируем .env.example как .env (пользователь потом сам поправит)
cp .env.example "$DIST/.env"

# Копируем схему БД для импорта на хостинге
mkdir -p "$DIST/db/init"
cp db/init/example.sql "$DIST/db/init/"

# Создаём корневой .htaccess для маршрутизации API
cat > "$DIST/.htaccess" << 'HTACCESS'
RewriteEngine On

# Перенаправляем /api/v1/* в backend/api.php
RewriteRule ^api/v1/?(.*)$ backend/api.php [L,QSA]

# Если файл или директория существуют — отдаём как есть
RewriteCond %{REQUEST_FILENAME} !-f
RewriteCond %{REQUEST_FILENAME} !-d

# Всё остальное — на index.php
RewriteRule ^(.*)$ index.php [L]

# css/js идут с ?v=<хеш>, поэтому их можно кешировать надолго
<IfModule mod_expires.c>
    ExpiresActive On
    ExpiresByType text/css "access plus 1 year"
    ExpiresByType application/javascript "access plus 1 year"
    ExpiresByType text/javascript "access plus 1 year"
    ExpiresByType image/svg+xml "access plus 1 month"
    ExpiresByType image/png "access plus 1 month"
    ExpiresByType image/jpeg "access plus 1 month"
    ExpiresByType image/webp "access plus 1 month"
</IfModule>

<IfModule mod_headers.c>
    <FilesMatch "\.(css|js)$">
        Header set Cache-Control "public, max-age=31536000, immutable"
    </FilesMatch>

    # Всегда с сервера, иначе браузер не узнает про новую статику
    <FilesMatch "^(index|build)\.php$">
        Header set Cache-Control "no-cache, no-store, must-revalidate"
    </FilesMatch>

    <FilesMatch "sw\.js$">
        Header set Cache-Control "no-cache, no-store, must-revalidate"
    </FilesMatch>
</IfModule>
HTACCESS
# Удаляем пустые и лишние папки из фронтенда
rm -rf "$DIST/ext" 2>/dev/null || true

# Удаляем старые HTML-страницы (теперь используются PHP-шаблоны из app/views/)
rm -f "$DIST/app/pages/login.html" "$DIST/app/pages/dashboard.html" "$DIST/app/pages/records.html" "$DIST/app/pages/admin.html" 2>/dev/null || true
rmdir "$DIST/app/pages" 2>/dev/null || true

# Удаляем лишнее из backend
rm -rf "$DIST/backend/lib/vendor" 2>/dev/null || true

echo "=== Сборка завершена ==="
echo "Папка $DIST готова к загрузке"
echo ""

if [ -n "$SERVER" ]; then
    echo "=== Загружаем на сервер $SERVER ==="
    rsync -avz --delete "$DIST/" "$SERVER/"
    echo "=== Загрузка завершена ==="
    echo ""
    echo "После загрузки на сервере нужно:"
    echo "  1. ssh на сервер"
    echo "  2. cd в папку проекта"
    echo "  3. Отредактировать .env (указать свои данные БД)"
    echo "  4. Установить зависимости: cd backend && composer install --no-dev"
    echo "  5. Импортировать db/init/example.sql в свою БД"
    echo ""
    echo "Если на хостинге Apache, убедись что включён mod_rewrite и AllowOverride All"
    echo "Если на хостинге nginx, используй правила из ReadMe.md"
else
    echo "Чтобы загрузить на сервер, выполни:"
    echo "  ./deploy.sh user@host:/path/to/www"
    echo ""
    echo "Или вручную залей содержимое папки $DIST через FTP/SFTP."
    echo ""
    echo "После загрузки на сервере нужно:"
    echo "  1. Отредактировать .env (указать свои данные БД)"
    echo "  2. Установить зависимости: cd backend && composer install --no-dev"
    echo "  3. Импортировать db/init/example.sql в свою БД"
    echo "  4. Убедись что включён mod_rewrite и AllowOverride All (для Apache)"
fi