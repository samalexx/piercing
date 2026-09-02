# Piercing Dashboard

Дашборд для пирсинг-салона. Учёт записей, расчёт дохода мастера, управление ценами и скидками.

## Стек

- **Frontend**: HTML + CSS + JavaScript (Chart.js)
- **Backend**: PHP 8.2 + Symfony Components
- **Database**: MySQL 8.0

## Локальная разработка

Проект использует два репозитория:

| Репозиторий | Описание |
|---|---|
| `piercing_dev` | Docker-инфраструктура |
| `piercing` | Код сайта (этот) |

```bash
# 1. Клонировать Docker
git clone <url-piercing_dev>

# 2. Клонировать код сайта внутрь
cd piercing_dev/projects
git clone <url-piercing>

# 3. Запустить
cd ..
docker-compose up -d
```

**Сайт**: http://localhost:8080  

## Деплой на хостинг

```bash
# Собрать dist/ и залить на сервер
./deploy.sh

# Или сразу на сервер
./deploy.sh user@host:/path/to/www
```

После загрузки на сервере:

1. Отредактировать `.env` — указать данные БД хостинга
2. `cd backend && composer install --no-dev`
3. Импортировать `db/init/example.sql` в свою БД

### Обновление фронтенда у пользователей

Кеш чистить не нужно — статика подключается с версией от содержимого файла:

```html
<link rel="stylesheet" href="app/css/app.css?v=4a14aaf722">
```

Поменяли файл — поменялся URL — браузер качает заново. `index.php` отдаётся
с `no-store`, css/js кешируются на год (правила в корневом `.htaccess`,
его создаёт `deploy.sh`). Хеши считает [`app/inc/assets.php`](frontend/app/inc/assets.php).

Открытые вкладки раз в 5 минут и при возврате на вкладку проверяют `/build.php`
и перезагружаются, если вышла новая версия.

Для nginx правила такие:

```nginx
location ~* \.(css|js)$ {
    expires 1y;
    add_header Cache-Control "public, immutable";
}

location ~ ^/(index|build)\.php$ {
    add_header Cache-Control "no-cache, no-store, must-revalidate";
}

location = /app/sw.js {
    add_header Cache-Control "no-cache, no-store, must-revalidate";
}
```

## Создание пользователя

```bash
# Сгенерировать хеш пароля (в PHP)
php -r "echo password_hash('ваш_пароль', PASSWORD_BCRYPT) . PHP_EOL;"
```

Вставить полученный хеш в таблицу `admins`:

```sql
INSERT INTO admins (username, password_hash) VALUES ('admin', 'хеш_из_php');
```

**Логин** проверяет пароль через `password_verify()` в [`AuthController::login()`](backend/src/Api/V1/Controller/AuthController.php:30).

## API

| Метод | Endpoint | Описание |
|---|---|---|
| POST | `/api/v1/auth/login` | Вход |
| GET | `/api/v1/auth/check` | Проверка токена |
| GET/POST | `/api/v1/piercing-types` | Типы пирсинга |
| PUT/DELETE | `/api/v1/piercing-types/{id}` | — |
| GET/POST | `/api/v1/platforms` | Платформы |
| PUT/DELETE | `/api/v1/platforms/{id}` | — |
| GET/POST | `/api/v1/pricing-periods` | Периоды цен |
| PUT/DELETE | `/api/v1/pricing-periods/{id}` | — |
| GET/POST | `/api/v1/records` | Записи |
| GET/PUT/DELETE | `/api/v1/records/{id}` | — |
| GET | `/api/v1/dashboard/summary` | Сводка |
| GET | `/api/v1/dashboard/chart` | График |

