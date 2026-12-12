<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class UserController extends Controller
{
    public function index(Request $request)
    {
        abort_unless($request->user()->hasRole('admin'), 403);

        return User::with('roles')->latest()->paginate(25);
    }

    public function store(Request $request)
    {
        abort_unless($request->user()->hasRole('admin'), 403);
        $data = $request->validate([
            'name' => 'required|string|max:255', 'email' => 'required|email|max:255|unique:users',
            'password' => ['required', Password::min(12)],
            'role' => ['required', Rule::in(['admin', 'organizer', 'player'])],
        ]);
        $user = DB::transaction(function () use ($data) {
            $user = User::create(collect($data)->except('role')->all());
            $user->assignRole($data['role']);

            return $user;
        });

        return response()->json($user->load('roles'), 201);
    }

    public function update(Request $request, User $user)
    {
        abort_unless($request->user()->hasRole('admin'), 403);
        $data = $request->validate([
            'name' => 'sometimes|required|string|max:255',
            'email' => ['sometimes', 'required', 'email', 'max:255', Rule::unique('users')->ignore($user->id)],
            'password' => ['sometimes', 'required', Password::min(12)],
            'role' => ['sometimes', 'required', Rule::in(['admin', 'organizer', 'player'])],
        ]);
        abort_if($user->id === $request->user()->id && isset($data['role']) && $data['role'] !== 'admin', 422, 'Нельзя снять свою роль администратора.');
        DB::transaction(function () use ($user, $data) {
            $user->update(collect($data)->except('role')->all());
            if (isset($data['role'])) {
                $user->syncRoles([$data['role']]);
            }
        });

        return $user->load('roles');
    }
}
