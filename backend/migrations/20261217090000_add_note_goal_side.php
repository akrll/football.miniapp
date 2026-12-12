<?php
declare(strict_types=1);
use Phinx\Migration\AbstractMigration;

final class AddNoteGoalSide extends AbstractMigration
{
    public function change(): void
    {
        $this->table('play_match_notes')->addColumn('goal_side', 'string', ['limit' => 10, 'null' => true])->update();
    }
}
