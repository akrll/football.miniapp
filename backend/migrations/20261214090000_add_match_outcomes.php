<?php
declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

final class AddMatchOutcomes extends AbstractMigration
{
    public function up(): void
    {
        $this->table('play_matches')->addColumn('result', 'string', ['limit' => 10, 'null' => true])->update();
        $this->execute("UPDATE play_matches SET result = CASE WHEN home_score > away_score THEN 'home' WHEN home_score < away_score THEN 'away' ELSE 'draw' END WHERE status = 'finished'");
    }

    public function down(): void
    {
        throw new \Phinx\Migration\IrreversibleMigrationException('Результаты без счета нельзя преобразовать обратно в голы.');
    }
}
