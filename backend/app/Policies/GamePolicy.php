<?php

namespace App\Policies;

use App\Models\Game;
use App\Models\User;

class GamePolicy
{
    public function create(User $user): bool
    {
        return $user->hasAnyRole(['admin', 'organizer']);
    }

    public function update(User $user, Game $game): bool
    {
        return $user->hasRole('admin') || ($user->hasRole('organizer') && $game->organizer_id === $user->id);
    }
}
