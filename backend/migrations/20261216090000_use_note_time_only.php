<?php
declare(strict_types=1);
use Phinx\Migration\AbstractMigration;

final class UseNoteTimeOnly extends AbstractMigration
{
    public function up(): void
    {
        $this->table('play_match_notes')->addColumn('occurred_time', 'string', ['limit' => 5, 'null' => true])->update();
        $pdo = $this->getAdapter()->getConnection();
        $rows = $pdo->query('SELECT id, occurred_at FROM play_match_notes')->fetchAll(PDO::FETCH_ASSOC);
        $update = $pdo->prepare('UPDATE play_match_notes SET occurred_time = ? WHERE id = ?');
        foreach ($rows as $row) {
            $update->execute([(new DateTimeImmutable($row['occurred_at'], new DateTimeZone('UTC')))->format('H:i'), $row['id']]);
        }
        $this->table('play_match_notes')->removeIndex(['match_id', 'occurred_at'])->update();
        $this->table('play_match_notes')->removeColumn('occurred_at')->changeColumn('occurred_time', 'string', ['limit' => 5, 'null' => false])->update();
        $this->table('play_match_notes')->addIndex(['match_id', 'occurred_time'])->update();
    }
    public function down(): void { throw new \Phinx\Migration\IrreversibleMigrationException('Дата события больше не сохраняется.'); }
}
