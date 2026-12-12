<?php
declare(strict_types=1);
namespace App;

final class Users
{
    public function __construct(private readonly Database $db) {}

    public function find(int $id): array
    {
        $user = $this->db->one('SELECT * FROM users WHERE id = ? AND deleted_at IS NULL', [$id]);
        if ($user === null) {
            throw new ApiException(404, 'Пользователь не найден.');
        }
        return $user;
    }

    public static function present(array $user): array
    {
        return ['id' => (int) $user['id'], 'name' => $user['name'], 'email' => $user['email'], 'created_at' => $user['created_at'], 'updated_at' => $user['updated_at'], 'roles' => [['name' => $user['role']]]];
    }

    public static function admin(array $actor): void
    {
        if ($actor['role'] !== 'admin') {
            throw new ApiException(403, 'Управление пользователями доступно только администратору.');
        }
    }

    public static function manager(array $actor): void
    {
        if (!in_array($actor['role'], ['admin', 'organizer'], true)) {
            throw new ApiException(403, 'Управление пользователями недоступно.');
        }
    }

    private static function manageTarget(array $actor, array $target): void
    {
        self::manager($actor);
        if ($actor['role'] !== 'admin' && $target['role'] !== 'player') {
            throw new ApiException(403, 'Организатор может управлять только аккаунтами игроков.');
        }
    }

    public function create(array $data, ?array $actor = null): array
    {
        if ($actor !== null) {
            self::manager($actor);
            if ($actor['role'] !== 'admin' && ($data['role'] ?? 'player') !== 'player') {
                throw new ApiException(403, 'Организатор может создавать только игроков.');
            }
        }
        $name = Validation::text($data, 'name');
        $email = Validation::email($data);
        $password = Validation::password($data);
        $role = Validation::role($data);
        $this->uniqueEmail($email);
        $now = gmdate('Y-m-d H:i:s');
        try {
            $this->db->run('INSERT INTO users (name, email, password, role, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?)', [$name, $email, password_hash($password, PASSWORD_DEFAULT), $role, $now, $now]);
        } catch (\PDOException $error) {
            if (in_array((string) $error->getCode(), ['23000', '23505'], true)) {
                Validation::fail('email', 'Этот email уже используется.');
            }
            throw $error;
        }
        return $this->find((int) $this->db->connection()->lastInsertId());
    }

    public function update(int $id, array $data, array $actor, SessionStore $session): array
    {
        $user = $this->find($id);
        self::manageTarget($actor, $user);
        if ($actor['role'] !== 'admin' && isset($data['role']) && $data['role'] !== 'player') {
            throw new ApiException(403, 'Организатор не может назначать повышенные права.');
        }
        $updates = [];
        foreach (['name', 'email', 'password', 'role'] as $field) {
            if (!array_key_exists($field, $data)) {
                continue;
            }
            $updates[$field] = match ($field) {
                'name' => Validation::text($data, 'name'),
                'email' => Validation::email($data),
                'password' => password_hash(Validation::password($data), PASSWORD_DEFAULT),
                'role' => Validation::role($data),
            };
        }
        if (isset($updates['email'])) {
            $this->uniqueEmail($updates['email'], $id);
        }
        if ($id === (int) $actor['id'] && isset($updates['role']) && $updates['role'] !== 'admin') {
            throw new ApiException(422, 'Нельзя снять свою роль администратора.');
        }
        return $this->saveUpdates($id, $updates, $actor, $session);
    }

    public function updateProfile(array $data, array $actor, SessionStore $session): array
    {
        if (array_diff(array_keys($data), ['name', 'email', 'password', 'current_password'])) {
            throw new ApiException(422, 'В профиле можно изменять только имя, email и пароль.');
        }
        $id = (int) $actor['id'];
        $user = $this->find($id);
        $updates = [];
        if (array_key_exists('name', $data)) { $updates['name'] = Validation::text($data, 'name'); }
        if (array_key_exists('email', $data)) { $updates['email'] = Validation::email($data); }
        if (isset($data['password']) && $data['password'] !== '') {
            $updates['password'] = password_hash(Validation::password($data), PASSWORD_DEFAULT);
        }
        if (isset($updates['password']) || (isset($updates['email']) && $updates['email'] !== $user['email'])) {
            $password = $data['current_password'] ?? null;
            if (!is_string($password) || strlen($password) > 4096 || !password_verify($password, $user['password'])) {
                Validation::fail('current_password', 'Для смены email или пароля укажите верный текущий пароль.');
            }
        }
        if (isset($updates['email'])) { $this->uniqueEmail($updates['email'], $id); }
        return $this->saveUpdates($id, $updates, $actor, $session);
    }

    private function saveUpdates(int $id, array $updates, array $actor, SessionStore $session): array
    {
        $passwordChanged = isset($updates['password']);
        $updates['updated_at'] = gmdate('Y-m-d H:i:s');
        $columns = implode(', ', array_map(static fn (string $field): string => "$field = ?", array_keys($updates)));
        if ($passwordChanged) {
            $columns .= ', auth_version = auth_version + 1';
        }
        try {
            $this->db->run("UPDATE users SET {$columns} WHERE id = ?", [...array_values($updates), $id]);
        } catch (\PDOException $error) {
            if (in_array((string) $error->getCode(), ['23000', '23505'], true)) {
                Validation::fail('email', 'Этот email уже используется.');
            }
            throw $error;
        }
        $updated = $this->find($id);
        if ($id === (int) $actor['id'] && $passwordChanged) {
            $session->set('auth_version', (int) $updated['auth_version']);
        }
        return $updated;
    }

    public function delete(int $id, array $actor): void
    {
        self::manageTarget($actor, $this->find($id));
        if ($id === (int) $actor['id']) {
            throw new ApiException(422, 'Нельзя удалить собственный аккаунт.');
        }
        $now = gmdate('Y-m-d H:i:s');
        $this->db->run('UPDATE users SET deleted_at = ?, updated_at = ?, auth_version = auth_version + 1 WHERE id = ?', [$now, $now, $id]);
    }

    private function uniqueEmail(string $email, int $except = 0): void
    {
        if ($this->db->one('SELECT id FROM users WHERE LOWER(email) = LOWER(?) AND id <> ?', [$email, $except])) {
            Validation::fail('email', 'Этот email уже используется (включая удаленные аккаунты).');
        }
    }
}
