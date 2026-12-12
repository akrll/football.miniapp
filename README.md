# Учет футбольных игр

Основа: Laravel API, Sanctum (cookie-сессии), роли Spatie Permission, Vue 3 + Vite. Пользователей создает администратор; публичной регистрации нет.

## Локальный запуск

Нужны PHP 8.5 с расширениями Laravel, PDO SQLite/MySQL, Composer, Node.js 22.12+ (или 24). Текущий composer.lock собран под PHP 8.5; сервер должен поддерживать его зависимости.

Для начала используется SQLite: не требуется настраивать локальный MySQL. Созданный `.env` не коммитится. Для MySQL укажите `DB_CONNECTION=mysql` и параметры подключения в `backend/.env`, затем примените миграции.

Из папки `backend`:

```powershell
composer install
# При первом клонировании: скопируйте .env.example в .env,
# создайте пустой database/database.sqlite и выполните php artisan key:generate.
php artisan migrate --seed
php artisan serve --host=127.0.0.1 --port=8000
```

В другом терминале, из `frontend`:

```powershell
npm ci
npm run dev
```

Открывайте http://127.0.0.1:5173. Vite проксирует API и Sanctum на Laravel. В локальном `backend/.env` добавьте `SANCTUM_STATEFUL_DOMAINS=127.0.0.1:5173,127.0.0.1:8000,football.local`.

Первый администратор создается командой из `backend`:

```powershell
php artisan app:create-admin admin@example.com
```

Команда сама запросит пароль скрытым вводом. Паролей по умолчанию нет.

## Сборка для сервера

Из корня проекта:

```powershell
powershell -ExecutionPolicy Bypass -File scripts/build.ps1
```

Команда работает прямо в **ветке `main`**: собирает фронтенд в корневые `index.html` и `assets/`, устанавливает production PHP-зависимости в `backend/vendor`. Эти готовые файлы коммитятся вместе с исходниками. Отдельных веток и каталогов релизов не требуется. Скрипт не создает коммиты и ничего не отправляет в удаленный репозиторий.

Структура проекта в `main`:

```text
index.php          # точка входа; корень сайта — прямо этот каталог
.htaccess          # маршрутизация Apache, закрытие служебных каталогов
index.html         # собранная оболочка Vue, отдается через index.php
assets/            # готовые JS/CSS
backend/           # Laravel, vendor, миграции, шаблон настроек
```

Node.js и Composer на сервере не нужны. Git учитывает готовые `assets/`, `index.html` и `backend/vendor/`. Локальные `.env`, SQLite, кеши, логи и node_modules игнорируются. Перед каждым коммитом для публикации запускайте сборку, чтобы в vendor оставались только production-зависимости. Для локальных тестов сначала выполните `composer install` в backend (он вернет dev-зависимости), затем после тестов снова запустите сборку.

### Первая загрузка

После сборки добавьте изменения в коммит и отправьте `main`:

```sh
git add .
git commit -m "Build application"
git push origin main
```

На сервере, в пустом каталоге сайта (замените URL своим):

```sh
git clone --branch main --single-branch <URL-репозитория> .
cp backend/.env.production.example backend/.env
```

В `backend/.env` укажите домен, подключение к MySQL и `SANCTUM_STATEFUL_DOMAINS` (домен без протокола). Затем выполните:

```sh
php backend/artisan key:generate
php backend/artisan migrate --force
php backend/artisan db:seed --class=RoleSeeder --force
php backend/artisan app:create-admin admin@example.com
```

Дайте PHP право записи в `backend/storage` и `backend/bootstrap/cache`. Используйте HTTPS. Сайт открывается по `/` и `/index.php`; каталог сайта менять на `backend/public` не требуется.

**Apache:** нужны mod_rewrite, AllowOverride All и Apache 2.4. Корневая `.htaccess` назначает index.php стартовым файлом и закрывает backend, исходники, Git и скрытые файлы. Внутри backend дополнительно размещается запрет доступа. Не удаляйте эти файлы.

**Nginx:** `.htaccess` не применяется. Используйте [шаблон scripts/nginx.conf](scripts/nginx.conf), заменив домен, путь сайта и PHP-FPM socket. Он разрешает выполнение только корневого index.php и закрывает служебные каталоги. На Nginx защиту нужно настроить до публикации каталога.

### Обновления

Локально повторите сборку, закоммитьте изменения и выполните `git push origin main`. На сервере:

```sh
git pull --ff-only origin main
php backend/artisan optimize:clear
php backend/artisan migrate --force
php backend/artisan db:seed --class=RoleSeeder --force
```

`.env`, APP_KEY и данные `backend/storage` остаются на сервере и игнорируются Git. Никогда не выполняйте там `git clean -fdx`: он удалит эти данные. Перед миграциями рабочей БД делайте резервную копию. Если структура БД не менялась, миграция завершится без изменений; веб-запросы сами миграции не запускают.

Изменения страниц и PHP-кода доступны после обновления файлов. Если в PHP включен OPcache с отключенной проверкой времени файлов, настройте перезагрузку PHP-FPM при развертывании. SSH или аналогичный способ выполнения PHP CLI необходим для первоначальной настройки и миграций.

## API

Все ответы JSON. Перед входом браузер получает `/sanctum/csrf-cookie`, затем передает cookie и заголовок `X-XSRF-TOKEN` при изменяющих запросах. Готовый клиент находится в `frontend/src/api.js`.

| Метод и путь | Назначение | Доступ |
| --- | --- | --- |
| POST /api/login | Вход: email, password | Гость, ограничение 5 запросов/мин |
| GET /api/me | Текущий пользователь и роли | Авторизованный |
| POST /api/logout | Выход | Авторизованный |
| GET /api/users | Пользователи, по 25 на страницу | admin |
| POST /api/users | Создание: name, email, password, role | admin |
| PATCH /api/users/{id} | Изменение данных и роли | admin |
| GET /api/teams | Команды, по 50 на страницу | Авторизованный |
| POST /api/teams | Создание: name | admin, organizer |
| GET /api/games | Матчи, по 25 на страницу | Авторизованный |
| GET /api/games/{id} | Матч с командами | Авторизованный |
| POST /api/games | Создание: home_team_id, away_team_id, starts_at, venue? | admin, organizer |
| PATCH /api/games/{id} | Дата, место, статус, счет | admin или организатор этого матча |

Роли: `admin`, `organizer`, `player`. Статусы матчей: `scheduled`, `finished`, `cancelled`. Счет передается парой home_score/away_score. Время API храните и передавайте в UTC, желательно ISO 8601 с `Z`.

Интерфейс основы содержит вход и список матчей. Управление пользователями, командами и матчами уже доступно через API; формы для них, составы и события матчей — следующие этапы разработки.

## Проверки

```powershell
cd backend
php artisan test
```

Тесты работают на отдельной SQLite в памяти: проверяют авторизацию, роли, создание пользователей, владение матчами и валидацию счета.
