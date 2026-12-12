<?php
declare(strict_types=1);
namespace App;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\RequestHandlerInterface as Handler;
use Slim\App;
use Slim\Exception\HttpException;
use Slim\Factory\AppFactory;
use Throwable;

final class Application
{
    public static function json(mixed $data, int $status = 200): Response
    {
        $response = new \Slim\Psr7\Response($status);
        if ($status !== 204) {
            $response->getBody()->write(json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        }
        return $response->withHeader('Content-Type', 'application/json; charset=utf-8');
    }

    public static function create(?Database $db = null, ?SessionStore $session = null, ?LoginLimiter $limiter = null): App
    {
        $db ??= new Database();
        $session ??= new NativeSession();
        $limiter ??= new LoginLimiter(dirname(__DIR__).'/storage/ratelimits');
        $users = new Users($db);
        $football = new Football($db);
        $events = new PlayEvents($db);
        $app = AppFactory::create();

        $csrf = static function () use ($session): Response {
            $token = $session->get('csrf');
            if (!is_string($token)) {
                $token = bin2hex(random_bytes(32));
                $session->set('csrf', $token);
            }
            $cookie = 'XSRF-TOKEN='.$token.'; Path=/; SameSite=Lax'.(Config::boolean('SESSION_SECURE_COOKIE') ? '; Secure' : '');
            return self::json(null, 204)->withHeader('Set-Cookie', $cookie);
        };
        $app->get('/api/csrf-cookie', $csrf);
        $app->get('/sanctum/csrf-cookie', $csrf);
        $app->get('/up', static fn (): Response => self::json(['status' => 'ok']));
        $app->post('/api/login', static function (Request $request) use ($db, $session, $limiter): Response {
            $limiter->hit((string) ($request->getServerParams()['REMOTE_ADDR'] ?? 'unknown'));
            $data = self::body($request);
            $email = Validation::email($data);
            $password = $data['password'] ?? null;
            $user = $db->one('SELECT * FROM users WHERE LOWER(email) = LOWER(?) AND deleted_at IS NULL', [$email]);
            // A fixed valid hash also makes unknown-user attempts perform password verification.
            $hash = $user['password'] ?? '$2y$12$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi.';
            $valid = is_string($password) && strlen($password) <= 4096 && password_verify($password, $hash);
            if (!$valid || $user === null) {
                Validation::fail('email', 'Неверный email или пароль.');
            }
            $session->clear();
            $session->rotate();
            $session->set('user_id', (int) $user['id']);
            $session->set('auth_version', (int) $user['auth_version']);
            $session->set('csrf', bin2hex(random_bytes(32)));
            $cookie = 'XSRF-TOKEN='.$session->get('csrf').'; Path=/; SameSite=Lax'.(Config::boolean('SESSION_SECURE_COOKIE') ? '; Secure' : '');
            return self::json(Users::present($user))->withHeader('Set-Cookie', $cookie);
        });
        $app->get('/api/me', static fn (Request $request): Response => self::json(Users::present($request->getAttribute('user'))));
        $app->patch('/api/me', static fn (Request $request): Response => self::json(Users::present($users->updateProfile(self::body($request), $request->getAttribute('user'), $session))));
        $app->post('/api/logout', static function () use ($session, $csrf): Response {
            $session->clear();
            $session->rotate();
            return $csrf();
        });

        $app->get('/api/users', static function (Request $request) use ($db): Response {
            Users::manager($request->getAttribute('user'));
            $actorId = (int) $request->getAttribute('user')['id'];
            return self::json(self::paginate($db, $request, 'users', 'deleted_at IS NULL AND id <> '.$actorId, 'id DESC', 25, [Users::class, 'present']));
        });
        $app->post('/api/users', static function (Request $request) use ($users): Response {
            Users::manager($request->getAttribute('user'));
            return self::json(Users::present($users->create(self::body($request), $request->getAttribute('user'))), 201);
        });
        $app->map(['PATCH', 'PUT'], '/api/users/{id:[0-9]+}', static function (Request $request, Response $response, array $args) use ($users, $session): Response {
            return self::json(Users::present($users->update((int) $args['id'], self::body($request), $request->getAttribute('user'), $session)));
        });
        $app->delete('/api/users/{id:[0-9]+}', static function (Request $request, Response $response, array $args) use ($users): Response {
            $users->delete((int) $args['id'], $request->getAttribute('user'));
            return self::json(null, 204);
        });
        $app->get('/api/teams', static fn (Request $request): Response => self::json(self::paginate($db, $request, 'teams', '1 = 1', 'name ASC, id ASC', 50)));
        $app->post('/api/teams', static fn (Request $request): Response => self::json($football->createTeam(self::body($request), $request->getAttribute('user')), 201));
        $app->get('/api/games', static fn (Request $request): Response => self::json(self::paginate($db, $request, 'games', 'deleted_at IS NULL', 'starts_at ASC, id ASC', 25, static fn (array $row): array => $football->game((int) $row['id']))));
        $app->post('/api/games', static fn (Request $request): Response => self::json($football->createGame(self::body($request), $request->getAttribute('user')), 201));
        $app->get('/api/games/{id:[0-9]+}', static fn (Request $request, Response $response, array $args): Response => self::json($football->game((int) $args['id'])));
        $app->map(['PATCH', 'PUT'], '/api/games/{id:[0-9]+}', static fn (Request $request, Response $response, array $args): Response => self::json($football->updateGame((int) $args['id'], self::body($request), $request->getAttribute('user'))));

        $app->delete('/api/games/{id:[0-9]+}', static function (Request $request, Response $response, array $args) use ($football): Response {
            $football->deleteGame((int) $args['id'], $request->getAttribute('user'));
            return self::json(null, 204);
        });
        $app->delete('/api/events/{id:[0-9]+}', static function (Request $request, Response $response, array $args) use ($events): Response {
            $events->delete((int) $args['id'], $request->getAttribute('user'));
            return self::json(null, 204);
        });
        $app->get('/api/events', static fn (Request $request): Response => self::json($events->listing(self::pageParameter($request, 'page'))));
        $app->post('/api/events', static fn (Request $request): Response => self::json($events->create(self::body($request), $request->getAttribute('user')), 201));
        $app->get('/api/events/{id:[0-9]+}', static fn (Request $request, Response $response, array $args): Response => self::json($events->detail((int) $args['id'], self::pageParameter($request, 'history_page'))));
        $app->get('/api/events/{id:[0-9]+}/summary', static fn (Request $request, Response $response, array $args): Response => self::json($events->summary((int) $args['id'])));
        $app->post('/api/events/{id:[0-9]+}/start', static fn (Request $request, Response $response, array $args): Response => self::json($events->start((int) $args['id'], self::body($request), $request->getAttribute('user'))));
        $app->post('/api/events/{id:[0-9]+}/matches/{matchId:[0-9]+}/result', static fn (Request $request, Response $response, array $args): Response => self::json($events->result((int) $args['id'], (int) $args['matchId'], self::body($request), $request->getAttribute('user'))));
        $app->post('/api/events/{id:[0-9]+}/finish', static fn (Request $request, Response $response, array $args): Response => self::json($events->finish((int) $args['id'], $request->getAttribute('user'))));
        $app->post('/api/events/{id:[0-9]+}/resume', static fn (Request $request, Response $response, array $args): Response => self::json($events->resume((int) $args['id'], $request->getAttribute('user'))));
        $app->post('/api/events/{id:[0-9]+}/matches/{matchId:[0-9]+}/notes', static fn (Request $request, Response $response, array $args): Response => self::json($events->addNote((int) $args['id'], (int) $args['matchId'], self::body($request), $request->getAttribute('user'))));

        $app->post('/api/events/{id:[0-9]+}/matches/{matchId:[0-9]+}/disputes', static function (Request $request, Response $response, array $args) use ($events): Response {
            $events->dispute((int) $args['id'], (int) $args['matchId'], self::body($request), $request->getAttribute('user'));
            return self::json(['message' => 'Обращение передано администратору.'], 201);
        });
        $app->patch('/api/events/{id:[0-9]+}/matches/{matchId:[0-9]+}/result', static fn (Request $request, Response $response, array $args): Response => self::json($events->correctResult((int) $args['id'], (int) $args['matchId'], self::body($request), $request->getAttribute('user'))));
        $app->patch('/api/events/{id:[0-9]+}/matches/{matchId:[0-9]+}/notes/{noteId:[0-9]+}', static fn (Request $request, Response $response, array $args): Response => self::json($events->changeNote((int) $args['id'], (int) $args['matchId'], (int) $args['noteId'], self::body($request), $request->getAttribute('user'))));
        $app->delete('/api/events/{id:[0-9]+}/matches/{matchId:[0-9]+}/notes/{noteId:[0-9]+}', static fn (Request $request, Response $response, array $args): Response => self::json($events->changeNote((int) $args['id'], (int) $args['matchId'], (int) $args['noteId'], null, $request->getAttribute('user'))));
        $app->get('/api/admin/disputes', static fn (Request $request): Response => self::json($events->disputes(self::pageParameter($request, 'page'), $request->getAttribute('user'))));
        $app->patch('/api/admin/disputes/{id:[0-9]+}', static function (Request $request, Response $response, array $args) use ($events): Response {
            $events->reviewDispute((int) $args['id'], self::body($request), $request->getAttribute('user'));
            return self::json(null, 204);
        });

        $app->get('/{path:.*}', static function (Request $request): Response {
            $path = $request->getUri()->getPath();
            if (preg_match('~(?:^|/)\.|^/(?:api|sanctum|backend|frontend|scripts|dist)(?:/|$)~i', $path)) {
                throw new ApiException(404, 'Страница не найдена.');
            }
            $index = dirname(__DIR__, 2).'/index.html';
            if (!is_file($index)) {
                throw new ApiException(503, 'Сначала соберите фронтенд: scripts/build.ps1');
            }
            $response = new \Slim\Psr7\Response();
            $response->getBody()->write(file_get_contents($index));
            return $response->withHeader('Content-Type', 'text/html; charset=utf-8');
        });

        $app->addBodyParsingMiddleware();
        $app->add(static function (Request $request, Handler $handler) use ($db, $session): Response {
            $path = $request->getUri()->getPath();
            if (str_starts_with($path, '/api/') || $path === '/sanctum/csrf-cookie') {
                $session->start();
                if (!in_array($request->getMethod(), ['GET', 'HEAD', 'OPTIONS'], true)) {
                    $token = $session->get('csrf');
                    if (!is_string($token) || !hash_equals($token, $request->getHeaderLine('X-XSRF-TOKEN'))) {
                        throw new ApiException(419, 'Сессия истекла. Обновите страницу и повторите вход.');
                    }
                }
                if (!in_array($path, ['/api/login', '/api/csrf-cookie', '/sanctum/csrf-cookie'], true)) {
                    $id = $session->get('user_id');
                    $user = $id ? $db->one('SELECT * FROM users WHERE id = ? AND deleted_at IS NULL', [(int) $id]) : null;
                    if ($user === null || (int) $user['auth_version'] !== $session->get('auth_version')) {
                        $session->clear();
                        throw new ApiException(401, 'Требуется вход в приложение.');
                    }
                    $request = $request->withAttribute('user', $user);
                }
            }
            $response = $handler->handle($request)->withHeader('X-Content-Type-Options', 'nosniff')->withHeader('Referrer-Policy', 'same-origin');
            return str_starts_with($path, '/api/') || str_starts_with($path, '/sanctum/') ? $response->withHeader('Cache-Control', 'no-store') : $response;
        });
        $app->addRoutingMiddleware();
        $errors = $app->addErrorMiddleware(false, true, true);
        $errors->setDefaultErrorHandler(static function (Request $request, Throwable $error): Response {
            $status = $error instanceof ApiException ? $error->status : ($error instanceof HttpException ? $error->getCode() : 500);
            if ($status >= 500) {
                error_log(get_class($error).': '.$error->getMessage());
            }
            $message = $error instanceof ApiException ? $error->getMessage() : match ($status) {
                404 => 'Страница не найдена.', 405 => 'Метод не поддерживается.', 400 => 'Некорректный запрос.', default => 'Ошибка сервера. Проверьте настройки и миграции.',
            };
            $payload = ['message' => $message];
            if ($error instanceof ApiException && $error->errors !== []) {
                $payload['errors'] = $error->errors;
            }
            $response = self::json($payload, $status)->withHeader('Cache-Control', 'no-store');
            return $status === 429 ? $response->withHeader('Retry-After', '60') : $response;
        });
        return $app;
    }

    private static function body(Request $request): array
    {
        $body = $request->getParsedBody();
        if (!is_array($body)) {
            throw new ApiException(400, 'Ожидается JSON-объект.');
        }
        return $body;
    }

    private static function pageParameter(Request $request, string $key): int
    {
        $value = $request->getQueryParams()[$key] ?? 1;
        return is_scalar($value) ? max(1, min(1000000, (int) $value)) : 1;
    }

    private static function paginate(Database $db, Request $request, string $table, string $where, string $order, int $size, ?callable $map = null): array
    {
        $value = $request->getQueryParams()['page'] ?? 1;
        $page = is_scalar($value) ? max(1, min(1000000, (int) $value)) : 1;
        $total = (int) $db->one("SELECT COUNT(*) AS total FROM {$table} WHERE {$where}")['total'];
        $last = max(1, (int) ceil($total / $size));
        $offset = ($page - 1) * $size;
        $rows = $db->all("SELECT * FROM {$table} WHERE {$where} ORDER BY {$order} LIMIT {$size} OFFSET {$offset}");
        return ['data' => $map ? array_map($map, $rows) : $rows, 'current_page' => $page, 'last_page' => $last, 'per_page' => $size, 'total' => $total];
    }
}
