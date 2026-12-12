<?php
declare(strict_types=1);
use Phinx\Migration\AbstractMigration;

final class AddResultReviews extends AbstractMigration
{
    public function up(): void
    {
        // Native ADD COLUMN preserves existing foreign-key references on SQLite.
        foreach (['saved_by_id' => 'BIGINT NULL', 'saved_by_name' => 'VARCHAR(255) NULL', 'edited_by_name' => 'VARCHAR(255) NULL'] as $column => $definition) {
            if (!$this->table('play_matches')->hasColumn($column)) {
                $this->execute("ALTER TABLE play_matches ADD COLUMN {$column} {$definition}");
            }
        }
        $sqlite = $this->getAdapter()->getAdapterType() === 'sqlite';
        $id = $sqlite ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY';
        $fk = $sqlite ? 'INTEGER' : 'BIGINT UNSIGNED';
        $suffix = $sqlite ? '' : ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
        $this->execute("CREATE TABLE match_disputes (id {$id}, match_id {$fk} NOT NULL, reporter_id {$fk} NOT NULL, reporter_name VARCHAR(255) NOT NULL, reason TEXT NOT NULL, status VARCHAR(20) NOT NULL DEFAULT 'open', resolution TEXT NULL, reviewed_by_name VARCHAR(255) NULL, created_at DATETIME NOT NULL, reviewed_at DATETIME NULL, FOREIGN KEY (match_id) REFERENCES play_matches(id) ON DELETE RESTRICT, FOREIGN KEY (reporter_id) REFERENCES users(id) ON DELETE RESTRICT, UNIQUE (match_id, reporter_id)){$suffix}");
        $this->execute("CREATE TABLE match_audit (id {$id}, match_id {$fk} NOT NULL, actor_id {$fk} NOT NULL, actor_name VARCHAR(255) NOT NULL, action VARCHAR(30) NOT NULL, before_json TEXT NULL, after_json TEXT NULL, created_at DATETIME NOT NULL, FOREIGN KEY (match_id) REFERENCES play_matches(id) ON DELETE RESTRICT, FOREIGN KEY (actor_id) REFERENCES users(id) ON DELETE RESTRICT){$suffix}");
    }
    public function down(): void { throw new \Phinx\Migration\IrreversibleMigrationException('История изменений должна сохраняться.'); }
}
