<?php
declare(strict_types=1);
namespace Tests;

use App\Application;
use App\Database;
use App\LoginLimiter;
use App\SessionStore;
use App\Users;
use PDO;
use Phinx\Db\Adapter\SQLiteAdapter;
use PHPUnit\Framework\TestCase;
use Slim\App;
use Slim\Psr7\Factory\ServerRequestFactory;
use Symfony\Component\Console\Output\NullOutput;

require_once dirname(__DIR__).'/migrations/20261212090000_initialize_football.php';

final class MemorySession implements SessionStore
{
    public array $data = [];
    public int $rotations = 0;
    public function start(): void {}
    public function get(string $key): mixed { return $this->data[$key] ?? null; }
    public function set(string $key, mixed $value): void { $this->data[$key] = $value; }
    public function rotate(): void { $this->rotations++; }
    public function clear(): void { $this->data = []; }
}

final class ApiTest extends TestCase
{
    private Database $db;
    private MemorySession $session;
    private App $app;
    private string $limiterPath;

    protected function setUp(): void
    {
        $this->db = new Database(new PDO('sqlite::memory:'));
        self::migrate($this->db->connection());
        $this->session = new MemorySession();
        $this->limiterPath = sys_get_temp_dir().'/football-tests-'.bin2hex(random_bytes(6));
        $this->app = Application::create($this->db, $this->session, new LoginLimiter($this->limiterPath));
    }

    protected function tearDown(): void
    {
        if (is_dir($this->limiterPath)) {
            foreach (glob($this->limiterPath.'/*.json') as $file) { unlink($file); }
            rmdir($this->limiterPath);
        }
    }

    private static function migrate(PDO $pdo): void
    {
        $output = new NullOutput();
        $migration = new \InitializeFootball('test', 20261212090000, null, $output);
        $migration->setAdapter(new SQLiteAdapter(['adapter' => 'sqlite', 'connection' => $pdo, 'name' => ':memory:'], null, $output));
        $migration->up();
        // This suite exercises legacy games without the newer event tables.
        foreach (['deleted_at' => 'DATETIME NULL', 'deleted_by_id' => 'BIGINT NULL'] as $column => $definition) {
            if (!$migration->getAdapter()->hasColumn('games', $column)) {
                $pdo->exec("ALTER TABLE games ADD COLUMN {$column} {$definition}");
            }
        }
    }

    private function account(string $role = 'player'): array
    {
        return (new Users($this->db))->create(['name' => 'Тестовый пользователь', 'email' => bin2hex(random_bytes(5)).'@example.com', 'password' => 'example-password-123', 'role' => $role]);
    }

    private function actAs(array $user): void
    {
        $this->session->set('user_id', (int) $user['id']);
        $this->session->set('auth_version', (int) $user['auth_version']);
        $this->session->set('csrf', bin2hex(random_bytes(32)));
    }

    private function request(string $method, string $path, ?array $body = null, bool $csrf = true): array
    {
        $request = (new ServerRequestFactory())->createServerRequest($method, $path, ['REMOTE_ADDR' => '127.0.0.1'])->withHeader('Accept', 'application/json');
        if ($body !== null) {
            $request = $request->withHeader('Content-Type', 'application/json');
            $request->getBody()->write(json_encode($body, JSON_THROW_ON_ERROR));
        }
        if ($csrf && $this->session->get('csrf')) {
            $request = $request->withHeader('X-XSRF-TOKEN', $this->session->get('csrf'));
        }
        $response = $this->app->handle($request);
        return [$response->getStatusCode(), json_decode((string) $response->getBody(), true), $response];
    }

    public function test_guests_and_csrf_boundary(): void
    {
        self::assertSame(401, $this->request('GET', '/api/users')[0]);
        self::assertSame(419, $this->request('POST', '/api/login', ['email' => 'a@example.com', 'password' => 'example-password-123'], false)[0]);
        [$status, , $response] = $this->request('GET', '/api/csrf-cookie');
        self::assertSame(204, $status);
        self::assertStringContainsString('XSRF-TOKEN=', $response->getHeaderLine('Set-Cookie'));
        self::assertNotEmpty($this->session->get('csrf'));
        self::assertSame(401, $this->request('GET', '/api/missing')[0]);
        self::assertSame(404, $this->request('GET', '/backend/composer.json')[0]);
    }

    public function test_login_rotates_session_and_logout_revokes_access(): void
    {
        $user = $this->account('admin');
        $this->request('GET', '/api/csrf-cookie');
        $oldToken = $this->session->get('csrf');
        self::assertSame(422, $this->request('POST', '/api/login', ['email' => $user['email'], 'password' => 'wrong'])[0]);
        [$status, $data] = $this->request('POST', '/api/login', ['email' => strtoupper($user['email']), 'password' => 'example-password-123']);
        self::assertSame(200, $status);
        self::assertSame('admin', $data['roles'][0]['name']);
        self::assertArrayNotHasKey('password', $data);
        self::assertArrayNotHasKey('auth_version', $data);
        self::assertNotSame($oldToken, $this->session->get('csrf'));
        self::assertSame(1, $this->session->rotations);
        self::assertSame(200, $this->request('GET', '/api/me')[0]);
        self::assertSame(204, $this->request('POST', '/api/logout', [])[0]);
        self::assertSame(401, $this->request('GET', '/api/me')[0]);
    }

    public function test_login_limit_is_shared_across_sessions(): void
    {
        $this->request('GET', '/api/csrf-cookie');
        for ($i = 0; $i < 5; $i++) {
            self::assertSame(422, $this->request('POST', '/api/login', ['email' => 'unknown@example.com', 'password' => 'wrong'])[0]);
        }
        $this->session->clear();
        $this->request('GET', '/api/csrf-cookie');
        [$status, , $response] = $this->request('POST', '/api/login', ['email' => 'unknown@example.com', 'password' => 'wrong']);
        self::assertSame(429, $status);
        self::assertSame('60', $response->getHeaderLine('Retry-After'));
    }

    public function test_admin_user_management_and_self_protection(): void
    {
        $admin = $this->account('admin');
        $this->actAs($admin);
        [$status, $created] = $this->request('POST', '/api/users', ['name' => 'Игрок', 'email' => 'player@example.com', 'password' => 'initial-password-123', 'role' => 'player']);
        self::assertSame(201, $status);
        $id = $created['id'];
        self::assertArrayNotHasKey('password', $created);
        [$status, $updated] = $this->request('PATCH', '/api/users/'.$id, ['name' => 'Организатор', 'email' => 'updated@example.com', 'role' => 'organizer', 'password' => 'updated-password-123']);
        self::assertSame(200, $status);
        self::assertSame('organizer', $updated['roles'][0]['name']);
        self::assertSame('updated@example.com', $updated['email']);
        self::assertTrue(password_verify('updated-password-123', $this->db->one('SELECT password FROM users WHERE id = ?', [$id])['password']));
        self::assertSame(200, $this->request('PATCH', '/api/users/'.$id, ['name' => 'Новое имя'])[0]);
        self::assertSame(422, $this->request('PATCH', '/api/users/'.$admin['id'], ['role' => 'player'])[0]);
        self::assertSame(422, $this->request('DELETE', '/api/users/'.$admin['id'])[0]);
        self::assertSame(204, $this->request('DELETE', '/api/users/'.$id)[0]);
        self::assertSame(0, $this->request('GET', '/api/users')[1]['total']);
        self::assertSame(404, $this->request('PATCH', '/api/users/'.$id, ['name' => 'Возврат'])[0]);
        self::assertNotNull($this->db->one('SELECT deleted_at FROM users WHERE id = ?', [$id])['deleted_at']);
    }

    public function test_all_roles_can_edit_their_own_profile_without_changing_permissions(): void
    {
        foreach (['admin', 'organizer', 'player'] as $role) {
            $user = $this->account($role);
            $this->actAs($user);
            self::assertSame(419, $this->request('PATCH', '/api/me', ['name' => 'Новое имя'], false)[0]);
            [$status, $profile] = $this->request('PATCH', '/api/me', ['name' => 'Новое имя', 'password' => '']);
            self::assertSame(200, $status);
            self::assertSame('Новое имя', $profile['name']);
            self::assertSame($role, $profile['roles'][0]['name']);
            self::assertArrayNotHasKey('password', $profile);
            self::assertSame(422, $this->request('PATCH', '/api/me', ['role' => 'admin'])[0]);
            self::assertSame(422, $this->request('PATCH', '/api/me', ['id' => 999])[0]);
            self::assertSame(422, $this->request('PATCH', '/api/me', ['password' => 'new-profile-password-123'])[0]);
            self::assertSame(422, $this->request('PATCH', '/api/me', ['email' => 'profile-'.$role.'@example.com', 'current_password' => 'wrong'])[0]);
            $other = $this->account();
            self::assertSame(422, $this->request('PATCH', '/api/me', ['email' => $other['email'], 'current_password' => 'example-password-123'])[0]);
            [$status, $profile] = $this->request('PATCH', '/api/me', ['email' => 'profile-'.$role.'@example.com', 'password' => 'new-profile-password-123', 'current_password' => 'example-password-123']);
            self::assertSame(200, $status);
            self::assertSame('profile-'.$role.'@example.com', $profile['email']);
            self::assertSame(200, $this->request('GET', '/api/me')[0]);
            self::assertTrue(password_verify('new-profile-password-123', $this->db->one('SELECT password FROM users WHERE id = ?', [$user['id']])['password']));
            $this->actAs($user);
            self::assertSame(401, $this->request('GET', '/api/me')[0]);
        }
    }

    public function test_users_list_excludes_current_account_from_rows_and_totals(): void
    {
        $admin = $this->account('admin');
        $organizer = $this->account('organizer');
        $player = $this->account();
        foreach ([$admin, $organizer] as $actor) {
            $this->actAs($actor);
            [$status, $list] = $this->request('GET', '/api/users');
            self::assertSame(200, $status);
            self::assertSame(2, $list['total']);
            self::assertCount(2, $list['data']);
            self::assertNotContains($actor['id'], array_column($list['data'], 'id'));
            self::assertContains($player['id'], array_column($list['data'], 'id'));
        }
    }

    public function test_non_admin_roles_cannot_manage_users(): void
    {
        $target = $this->account();
        foreach (['player'] as $role) {
            $this->actAs($this->account($role));
            self::assertSame(403, $this->request('GET', '/api/users')[0]);
            self::assertSame(403, $this->request('POST', '/api/users', [])[0]);
            self::assertSame(403, $this->request('PATCH', '/api/users/'.$target['id'], ['role' => 'admin'])[0]);
            self::assertSame(403, $this->request('DELETE', '/api/users/'.$target['id'])[0]);
        }
    }

    public function test_user_validation_and_password_session_revocation(): void
    {
        $admin = $this->account('admin');
        $target = $this->account();
        $this->actAs($admin);
        self::assertSame(422, $this->request('POST', '/api/users', [])[0]);
        self::assertSame(422, $this->request('PATCH', '/api/users/'.$target['id'], ['role' => 'root'])[0]);
        self::assertSame(422, $this->request('PATCH', '/api/users/'.$target['id'], ['email' => $admin['email']])[0]);
        self::assertSame(422, $this->request('PATCH', '/api/users/'.$target['id'], ['password' => 'short'])[0]);
        self::assertSame(200, $this->request('PATCH', '/api/users/'.$target['id'], ['password' => 'new-password-123'])[0]);
        $this->actAs($target);
        self::assertSame(401, $this->request('GET', '/api/me')[0]);
        $this->actAs($admin);
        self::assertSame(200, $this->request('PATCH', '/api/users/'.$admin['id'], ['password' => 'new-admin-password-123'])[0]);
        self::assertSame(200, $this->request('GET', '/api/me')[0]);
    }

    public function test_organizer_manages_players_without_elevating_privileges(): void
    {
        $organizer = $this->account('organizer');
        $admin = $this->account('admin');
        $this->actAs($organizer);
        self::assertSame(200, $this->request('GET', '/api/users')[0]);
        $data = ['name' => 'Игрок', 'email' => 'managed@example.com', 'password' => 'example-password-123', 'role' => 'player'];
        [$status, $player] = $this->request('POST', '/api/users', $data);
        self::assertSame(201, $status);
        self::assertSame(200, $this->request('PATCH', '/api/users/'.$player['id'], ['name' => 'Новое имя'])[0]);
        foreach (['admin', 'organizer'] as $role) {
            self::assertSame(403, $this->request('POST', '/api/users', [...$data, 'role' => $role])[0]);
            self::assertSame(403, $this->request('PATCH', '/api/users/'.$player['id'], ['role' => $role])[0]);
        }
        foreach ([$admin['id'], $organizer['id']] as $id) {
            self::assertSame(403, $this->request('PATCH', '/api/users/'.$id, ['password' => 'reset-password-123'])[0]);
            self::assertSame(403, $this->request('DELETE', '/api/users/'.$id)[0]);
        }
        self::assertSame(204, $this->request('DELETE', '/api/users/'.$player['id'])[0]);
    }

    public function test_deleted_account_loses_access_but_team_history_survives(): void
    {
        $admin = $this->account('admin');
        $target = $this->account('organizer');
        $this->actAs($target);
        $teamId = $this->request('POST', '/api/teams', ['name' => 'История команды'])[1]['id'];
        $this->actAs($admin);
        self::assertSame(204, $this->request('DELETE', '/api/users/'.$target['id'])[0]);
        self::assertNotNull($this->db->one('SELECT id FROM teams WHERE id = ?', [$teamId]));
        $this->actAs($target);
        self::assertSame(401, $this->request('GET', '/api/me')[0]);
        $this->request('GET', '/api/csrf-cookie');
        self::assertSame(422, $this->request('POST', '/api/login', ['email' => $target['email'], 'password' => 'example-password-123'])[0]);
    }

    public function test_games_permissions_and_validation(): void
    {
        $organizer = $this->account('organizer');
        $this->actAs($organizer);
        $home = $this->request('POST', '/api/teams', ['name' => 'Команда А'])[1]['id'];
        $away = $this->request('POST', '/api/teams', ['name' => 'Команда Б'])[1]['id'];
        $payload = ['home_team_id' => $home, 'away_team_id' => $away, 'starts_at' => '2027-01-01T18:00:00+05:00'];
        self::assertSame(422, $this->request('POST', '/api/games', [...$payload, 'away_team_id' => $home])[0]);
        self::assertSame(422, $this->request('POST', '/api/games', [...$payload, 'home_team_id' => 999])[0]);
        [$status, $game] = $this->request('POST', '/api/games', $payload);
        self::assertSame(201, $status);
        self::assertSame('2027-01-01T13:00:00Z', $game['starts_at']);
        self::assertSame('Команда А', $game['home_team']['name']);
        $id = $game['id'];
        self::assertSame(422, $this->request('PATCH', '/api/games/'.$id, ['home_score' => 2])[0]);
        self::assertSame(200, $this->request('PATCH', '/api/games/'.$id, ['home_score' => 2, 'away_score' => 1, 'status' => 'finished'])[0]);
        $this->actAs($this->account('organizer'));
        [$status, $updated] = $this->request('PATCH', '/api/games/'.$id, ['venue' => 'Чужой матч']);
        self::assertSame(200, $status);
        self::assertSame('Чужой матч', $updated['venue']);
        $this->actAs($this->account());
        self::assertSame(403, $this->request('POST', '/api/teams', ['name' => 'Нет прав'])[0]);
        self::assertSame(403, $this->request('POST', '/api/games', $payload)[0]);
        self::assertSame(1, $this->request('GET', '/api/games')[1]['total']);
        self::assertSame(404, $this->request('GET', '/api/games/999')[0]);
        self::assertSame(403, $this->request('DELETE', '/api/games/'.$id)[0]);
        $this->actAs($organizer);
        self::assertSame(403, $this->request('DELETE', '/api/games/'.$id)[0]);
        $this->actAs($this->account('admin'));
        self::assertSame(419, $this->request('DELETE', '/api/games/'.$id, null, false)[0]);
        self::assertSame(204, $this->request('DELETE', '/api/games/'.$id)[0]);
        self::assertSame(0, $this->request('GET', '/api/games')[1]['total']);
        self::assertSame(404, $this->request('GET', '/api/games/'.$id)[0]);
        self::assertSame(404, $this->request('PATCH', '/api/games/'.$id, ['venue' => 'Недоступно'])[0]);
        self::assertSame(404, $this->request('DELETE', '/api/games/'.$id)[0]);
    }

    public function test_legacy_migration_preserves_passwords_and_selects_highest_role(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT, email TEXT, password TEXT, created_at TEXT, updated_at TEXT)');
        $hash = password_hash('old-password-123', PASSWORD_BCRYPT);
        $pdo->prepare('INSERT INTO users VALUES (1, ?, ?, ?, NULL, NULL)')->execute(['Старый администратор', 'old@example.com', $hash]);
        $pdo->exec('CREATE TABLE roles (id INTEGER PRIMARY KEY, name TEXT, guard_name TEXT)');
        $pdo->exec("INSERT INTO roles VALUES (1, 'organizer', 'web'), (2, 'admin', 'web')");
        $pdo->exec('CREATE TABLE model_has_roles (model_id INTEGER, role_id INTEGER, model_type TEXT)');
        $insert = $pdo->prepare('INSERT INTO model_has_roles VALUES (1, ?, ?)');
        $insert->execute([1, 'App\\Models\\User']);
        $insert->execute([2, 'App\\Models\\User']);
        self::migrate($pdo);
        $user = $pdo->query('SELECT * FROM users')->fetch(PDO::FETCH_ASSOC);
        self::assertSame($hash, $user['password']);
        self::assertSame('admin', $user['role']);
        self::assertNull($user['deleted_at']);
        self::migrate($pdo);
        self::assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn());
        self::assertSame('admin', $pdo->query('SELECT role FROM users')->fetchColumn());
    }
}
