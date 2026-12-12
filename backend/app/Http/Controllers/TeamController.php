<?php

namespace App\Http\Controllers;

use App\Models\Team;
use Illuminate\Http\Request;

class TeamController extends Controller
{
    public function index()
    {
        return Team::orderBy('name')->paginate(50);
    }

    public function store(Request $request)
    {
        abort_unless($request->user()->hasAnyRole(['admin', 'organizer']), 403);
        $data = $request->validate(['name' => 'required|string|max:255']);

        return response()->json(Team::create([...$data, 'owner_id' => $request->user()->id]), 201);
    }
}
