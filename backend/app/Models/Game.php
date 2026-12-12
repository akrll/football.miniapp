<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Game extends Model
{
    protected $fillable = ['organizer_id', 'home_team_id', 'away_team_id', 'starts_at', 'venue', 'status', 'home_score', 'away_score'];

    protected function casts(): array
    {
        return ['starts_at' => 'datetime'];
    }

    public function homeTeam()
    {
        return $this->belongsTo(Team::class, 'home_team_id');
    }

    public function awayTeam()
    {
        return $this->belongsTo(Team::class, 'away_team_id');
    }
}
