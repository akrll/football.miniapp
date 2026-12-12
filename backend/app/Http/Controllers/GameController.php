<?php

namespace App\Http\Controllers;

use App\Models\Game;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class GameController extends Controller
{
    public function index()
    {
        return Game::with(['homeTeam', 'awayTeam'])->orderBy('starts_at')->paginate(25);
    }

    public function show(Game $game)
    {
        return $game->load(['homeTeam', 'awayTeam']);
    }

    public function store(Request $request)
    {
        Gate::authorize('create', Game::class);
        $data = $request->validate([
            'home_team_id' => 'required|exists:teams,id',
            'away_team_id' => 'required|exists:teams,id|different:home_team_id',
            'starts_at' => 'required|date', 'venue' => 'nullable|string|max:255',
        ]);
        $game = Game::create([...$data, 'organizer_id' => $request->user()->id]);

        return response()->json($game->load(['homeTeam', 'awayTeam']), 201);
    }

    public function update(Request $request, Game $game)
    {
        Gate::authorize('update', $game);
        $data = $request->validate([
            'starts_at' => 'sometimes|required|date', 'venue' => 'nullable|string|max:255',
            'status' => ['sometimes', Rule::in(['scheduled', 'finished', 'cancelled'])],
            'home_score' => 'required_with:away_score|integer|min:0|max:999',
            'away_score' => 'required_with:home_score|integer|min:0|max:999',
        ]);
        $game->update($data);

        return $game->load(['homeTeam', 'awayTeam']);
    }
}
