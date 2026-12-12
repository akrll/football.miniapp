<?php
declare(strict_types=1);
use Phinx\Migration\AbstractMigration;

final class AddMatchNotes extends AbstractMigration
{
    public function up(): void
    {
        $sqlite = $this->getAdapter()->getAdapterType() === 'sqlite';
        $id = $sqlite ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY';
        $fk = $sqlite ? 'INTEGER' : 'BIGINT UNSIGNED';
        $suffix = $sqlite ? '' : ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
        $this->execute("CREATE TABLE play_match_notes (id {$id}, match_id {$fk} NOT NULL, author_id {$fk} NOT NULL, type VARCHAR(10) NOT NULL, occurred_at DATETIME NOT NULL, created_at DATETIME NOT NULL, FOREIGN KEY (match_id) REFERENCES play_matches(id) ON DELETE RESTRICT, FOREIGN KEY (author_id) REFERENCES users(id) ON DELETE RESTRICT){$suffix}");
        $this->execute('CREATE INDEX play_match_notes_match_time ON play_match_notes (match_id, occurred_at)');
    }
    public function down(): void { $this->table('play_match_notes')->drop()->save(); }
}
