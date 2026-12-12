# Учет футбольных игр

Бэкенд: **Slim 4 + PDO + Phinx**, фронтенд: **Vue 3 + Vite**. Готовый сайт хранится в ветке `main` и открывается через корневой `index.php`. Laravel, Artisan и Sanctum больше не используются.

## Требования

Для текущего lock-файла используйте PHP 8.5 с PDO, pdo_mysql либо pdo_sqlite, mbstring и расширениями, проверяемыми Composer. Локально нужны Composer и Node.js 22.12+ либо 24. На сервере Node.js и Composer не требуются: production-зависимости из `backend/vendor` входят в Git.

## Локальный запуск

При первом клонировании скопируйте `backend/.env.example` в `backend/.env`. По умолчанию используется SQLite `backend/database/database.sqlite`; файл создается при подключении. Для MySQL укажите `DB_CONNECTION=mysql` и параметры подключения в `.env`.

Из корня проекта:

```powershell
composer --working-dir=backend install
php backend/console.php migrate
php backend/console.php user:create-admin admin@example.com
php -S 127.0.0.1:8000 -t . backend/server.php
```

Команда создания администратора запрашивает пароль скрытым вводом. Пароль — минимум 12 символов, максимум 72 байта. Секреты не передаются аргументами командной строки. APP_KEY больше не нужен.

Для разработки интерфейса в другом терминале:

```powershell
cd frontend
npm ci
npm run dev
```

Откройте http://127.0.0.1:5173. Vite проксирует `/api` на локальный PHP-сервер. Для просмотра собранного сайта откройте http://127.0.0.1:8000 после сборки. Локальный PHP-сервер нужно запускать с `backend/server.php`, чтобы он закрывал доступ к служебным файлам.

## Пользователи и права

Администратору доступен раздел **Пользователи** (`/#users`): список с пагинацией, создание, изменение имени/email/пароля/роли, удаление с подтверждением. Email используется как логин. Пустой пароль при редактировании сохраняет прежний пароль.

- `admin`: управление пользователями и всеми матчами.
- `organizer`: создание команд и матчей, изменение своих матчей.
- `player`: просмотр команд и матчей.

Снять собственную роль администратора или удалить собственный аккаунт нельзя. Удаление закрывает доступ и скрывает пользователя из списка, сохраняя историю команд/матчей. Email удаленного пользователя остается занятым. После смены пароля чужие сессии аккаунта прекращают работать; текущая сессия администратора при смене собственного пароля сохраняется.

## Сборка и загрузка через main

Из корня:

```powershell
powershell -ExecutionPolicy Bypass -File scripts/build.ps1
git add .
git commit -m "Build application"
git push origin main
```

Скрипт собирает `index.html` и `assets/` в корне и устанавливает только production-зависимости в `backend/vendor/`. Отдельных веток и каталогов релизов нет. Коммиты и push выполняются явно. `.env`, БД, сессии, кеши, логи и node_modules игнорируются Git. Перед каждым коммитом для публикации запускайте сборку, особенно после установки dev-зависимостей для тестов.

```text
index.php          # точка входа Slim
index.html         # собранная оболочка Vue
assets/            # готовые JS/CSS
backend/src/       # API, авторизация, работа с БД
backend/migrations/# миграции Phinx
backend/vendor/    # готовые production-зависимости
backend/storage/   # локальные сессии и счетчики входа, данные не коммитятся
```

### Первая установка на сервер

В пустом каталоге сайта (замените URL своим):

```sh
git clone --branch main --single-branch <URL-репозитория> .
cp backend/.env.production.example backend/.env
```

Настройте домен и подключение к БД в `backend/.env`. Используйте HTTPS и `SESSION_SECURE_COOKIE=true`. PHP должен иметь право записи в `backend/storage`. Для SQLite также нужна запись в `backend/database`.

```sh
php backend/console.php migrate
php backend/console.php user:create-admin admin@example.com
```

Корнем сайта является каталог с корневым `index.php`. Apache 2.4 требует mod_rewrite и AllowOverride All: `.htaccess` назначает index.php точкой входа и закрывает backend, исходники, Git и скрытые файлы. Внутри backend есть дополнительная `.htaccess` с запретом доступа.

Для Nginx примените [scripts/nginx.conf](scripts/nginx.conf), заменив домен, путь сайта и PHP-FPM socket, и подключите HTTPS. Nginx не читает `.htaccess`; защиту служебных каталогов необходимо настроить в конфигурации сервера до публикации каталога.

### Обновления

После локальной сборки и push:

```sh
git pull --ff-only origin main
php backend/console.php migrate
```

Для повторного применения миграций изменений не будет. Сохраняйте серверную `.env` и `storage`; не используйте `git clean -fdx`. Перед изменением рабочей БД сделайте резервную копию. При отключенной проверке времени файлов OPcache перезапускайте PHP-FPM после обновления PHP-кода.

### Переход с прежнего Laravel-бэкенда

Первая Phinx-миграция поддерживает как пустую БД, так и схему прежней версии проекта. Она сохраняет пользователей, хеши паролей, команды и матчи, добавляет `users.role`, `auth_version` и `deleted_at` и переносит роли из таблиц Spatie. При нескольких ролях выбирается наиболее широкая: admin, organizer, player. Старые служебные таблицы и история Laravel-миграций не удаляются.

Старую `.env` можно сохранить: параметры `DB_*`, `SESSION_LIFETIME`, `SESSION_SECURE_COOKIE` продолжают использоваться. Остальные настройки Laravel игнорируются. Пользователям нужно войти заново: новый бэкенд использует отдельную PHP-сессию. После `git pull` обязательно запустите `php backend/console.php migrate`. Откат преобразования схемы — из резервной копии БД.

## Миграции

```sh
php backend/console.php status
php backend/console.php create AddPlayers
php backend/console.php migrate
```

Новые миграции создаются в `backend/migrations`. Используйте API Phinx. Команда rollback доступна для обратимых будущих миграций; начальная миграция переноса намеренно запрещает откат, чтобы не удалять существующие данные.

## API

JSON; авторизация через PHP-сессию с HttpOnly cookie и SameSite=Lax. Перед входом запросите `GET /api/csrf-cookie`. Для POST/PATCH/PUT/DELETE передавайте cookie и `X-XSRF-TOKEN` из cookie `XSRF-TOKEN`. При входе и выходе токен обновляется. Клиент реализован в `frontend/src/api.js`. Старый адрес `/sanctum/csrf-cookie` оставлен только как совместимый псевдоним; Sanctum не установлен.

| Метод и путь | Назначение | Доступ |
| --- | --- | --- |
| GET /api/csrf-cookie | Получить CSRF cookie | Гость |
| POST /api/login | Вход: email, password; 5 запросов в минуту с IP | Гость |
| GET /api/me | Текущий пользователь и роли | Авторизованный |
| POST /api/logout | Выход | Авторизованный |
| GET /api/users | Пользователи, по 25 на страницу | admin |
| POST /api/users | Создание: name, email, password, role | admin |
| PATCH /api/users/{id} | Изменение имени, email, пароля и роли | admin |
| DELETE /api/users/{id} | Закрыть доступ, сохранив историю | admin |
| GET /api/teams | Команды, по 50 на страницу | Авторизованный |
| POST /api/teams | Создание: name | admin, organizer |
| GET /api/games | Матчи, по 25 на страницу | Авторизованный |
| GET /api/games/{id} | Матч с командами | Авторизованный |
| POST /api/games | home_team_id, away_team_id, starts_at, venue? | admin, organizer |
| PATCH /api/games/{id} | Дата, место, статус, счет | admin или организатор этого матча |

Пагинация: `?page=2`. Статусы матчей: scheduled, finished, cancelled. Счет передается парой home_score/away_score (0–999). Время хранится в UTC; передавайте ISO 8601 с часовым поясом. Неавторизованные запросы возвращают 401, отсутствие прав — 403, неверный CSRF — 419, неверные данные — 422, превышение лимита входа — 429. Пароли и внутренние параметры авторизации в JSON не возвращаются.

## Проверки

```powershell
composer --working-dir=backend install
php backend/vendor/phpunit/phpunit/phpunit --configuration backend/phpunit.xml
```

Тесты работают на SQLite в памяти и проверяют API, права, CSRF, вход/выход, смену паролей, удаление, матчи и перенос старой схемы. После тестов повторно запустите сборку для восстановления production vendor.
