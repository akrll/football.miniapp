<?php
declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

final class AddPlayEvents extends AbstractMigration
{
    public function up(): void
    {
        $sqlite = $this->getAdapter()->getAdapterType() === 'sqlite';
        $id = $sqlite ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY';
        $fk = $sqlite ? 'INTEGER' : 'BIGINT UNSIGNED';
        $suffix = $sqlite ? '' : ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
        $this->execute("CREATE TABLE play_events (id {$id}, organizer_id {$fk} NOT NULL, name VARCHAR(255) NOT NULL, starts_at DATETIME NOT NULL, venue VARCHAR(255) NULL, team_count INTEGER NOT NULL, field_count INTEGER NOT NULL, status VARCHAR(20) NOT NULL DEFAULT 'planned', current_round INTEGER NOT NULL DEFAULT 0, completed_rounds INTEGER NOT NULL DEFAULT 0, schedule_json TEXT NULL, version INTEGER NOT NULL DEFAULT 0, created_at DATETIME NOT NULL, finished_at DATETIME NULL, FOREIGN KEY (organizer_id) REFERENCES users(id) ON DELETE RESTRICT){$suffix}");
        $this->execute("CREATE TABLE play_teams (id {$id}, event_id {$fk} NOT NULL, position INTEGER NOT NULL, name VARCHAR(255) NOT NULL, players_json TEXT NOT NULL, FOREIGN KEY (event_id) REFERENCES play_events(id) ON DELETE RESTRICT, UNIQUE (event_id, position)){$suffix}");
        $this->execute("CREATE TABLE play_matches (id {$id}, event_id {$fk} NOT NULL, round_no INTEGER NOT NULL, template_order INTEGER NOT NULL, sequence_no INTEGER NULL, field_no INTEGER NULL, pair_key VARCHAR(64) NOT NULL, home_team_id {$fk} NOT NULL, away_team_id {$fk} NOT NULL, status VARCHAR(20) NOT NULL DEFAULT 'queued', home_score INTEGER NULL, away_score INTEGER NULL, continuing_team_id {$fk} NULL, is_counted INTEGER NOT NULL DEFAULT 0, started_at DATETIME NULL, finished_at DATETIME NULL, FOREIGN KEY (event_id) REFERENCES play_events(id) ON DELETE RESTRICT, FOREIGN KEY (home_team_id) REFERENCES play_teams(id) ON DELETE RESTRICT, FOREIGN KEY (away_team_id) REFERENCES play_teams(id) ON DELETE RESTRICT, FOREIGN KEY (continuing_team_id) REFERENCES play_teams(id) ON DELETE RESTRICT, UNIQUE (event_id, round_no, pair_key), UNIQUE (event_id, round_no, sequence_no), UNIQUE (event_id, round_no, template_order)){$suffix}");
        $this->execute('CREATE INDEX play_matches_event_status ON play_matches (event_id, round_no, status)');
    }

    public function down(): void
    {
        $this->table('play_matches')->drop()->save();
        $this->table('play_teams')->drop()->save();
        $this->table('play_events')->drop()->save();
    }
}
