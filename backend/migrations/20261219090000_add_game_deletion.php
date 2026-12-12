<?php
declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

final class AddGameDeletion extends AbstractMigration
{
    public function up(): void
    {
        foreach (['play_events', 'games'] as $table) {
            foreach (['deleted_at' => 'DATETIME NULL', 'deleted_by_id' => 'BIGINT NULL'] as $column => $definition) {
                if (!$this->table($table)->hasColumn($column)) {
                    $this->execute("ALTER TABLE {$table} ADD COLUMN {$column} {$definition}");
                }
            }
        }
    }

    public function down(): void
    {
        throw new \Phinx\Migration\IrreversibleMigrationException('Нельзя восстанавливать удаленные игры откатом миграции.');
    }
}
