<?php
declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

final class InitializeFootball extends AbstractMigration
{
    public function up(): void
    {
        $sqlite = $this->getAdapter()->getAdapterType() === 'sqlite';
        $id = $sqlite ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY';
        $foreign = $sqlite ? 'INTEGER' : 'BIGINT UNSIGNED';
        $suffix = $sqlite ? '' : ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
        if (!$this->hasTable('users')) {
            $this->execute("CREATE TABLE users (id {$id}, name VARCHAR(255) NOT NULL, email VARCHAR(255) NOT NULL UNIQUE, password VARCHAR(255) NOT NULL, role VARCHAR(20) NOT NULL DEFAULT 'player', auth_version INTEGER NOT NULL DEFAULT 1, deleted_at DATETIME NULL, created_at DATETIME NULL, updated_at DATETIME NULL){$suffix}");
        } else {
            $table = $this->table('users');
            $importRoles = !$table->hasColumn('role');
            if ($importRoles) {
                $table->addColumn('role', 'string', ['limit' => 20, 'default' => 'player']);
            }
            if (!$table->hasColumn('auth_version')) {
                $table->addColumn('auth_version', 'integer', ['default' => 1]);
            }
            if (!$table->hasColumn('deleted_at')) {
                $table->addColumn('deleted_at', 'datetime', ['null' => true]);
            }
            $table->update();
            if ($importRoles && $this->hasTable('roles') && $this->hasTable('model_has_roles')) {
                $pdo = $this->getAdapter()->getConnection();
                $rows = $pdo->query("SELECT m.model_id, m.model_type, r.name FROM model_has_roles m JOIN roles r ON r.id = m.role_id WHERE r.guard_name = 'web'")->fetchAll(PDO::FETCH_ASSOC);
                $priority = ['player' => 1, 'organizer' => 2, 'admin' => 3];
                $roles = [];
                foreach ($rows as $row) {
                    if ($row['model_type'] !== 'App\\Models\\User' || !isset($priority[$row['name']])) {
                        continue;
                    }
                    if (($priority[$roles[$row['model_id']] ?? 'player']) <= $priority[$row['name']]) {
                        $roles[$row['model_id']] = $row['name'];
                    }
                }
                $update = $pdo->prepare('UPDATE users SET role = ? WHERE id = ?');
                foreach ($roles as $userId => $role) {
                    $update->execute([$role, $userId]);
                }
            }
        }
        if (!$this->hasTable('teams')) {
            $this->execute("CREATE TABLE teams (id {$id}, name VARCHAR(255) NOT NULL, owner_id {$foreign} NOT NULL, created_at DATETIME NULL, updated_at DATETIME NULL, FOREIGN KEY (owner_id) REFERENCES users(id) ON DELETE RESTRICT){$suffix}");
        }
        if (!$this->hasTable('games')) {
            $this->execute("CREATE TABLE games (id {$id}, organizer_id {$foreign} NOT NULL, home_team_id {$foreign} NOT NULL, away_team_id {$foreign} NOT NULL, starts_at DATETIME NOT NULL, venue VARCHAR(255) NULL, status VARCHAR(20) NOT NULL DEFAULT 'scheduled', home_score INTEGER NULL, away_score INTEGER NULL, created_at DATETIME NULL, updated_at DATETIME NULL, FOREIGN KEY (organizer_id) REFERENCES users(id) ON DELETE RESTRICT, FOREIGN KEY (home_team_id) REFERENCES teams(id) ON DELETE RESTRICT, FOREIGN KEY (away_team_id) REFERENCES teams(id) ON DELETE RESTRICT){$suffix}");
            $this->execute('CREATE INDEX games_starts_at_index ON games (starts_at)');
        }
    }

    public function down(): void
    {
        throw new \Phinx\Migration\IrreversibleMigrationException('Перенос сохраняет данные Laravel. Для отката восстановите резервную копию БД.');
    }
}
