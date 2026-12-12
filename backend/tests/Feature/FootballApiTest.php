<?php

namespace Tests\Feature;

use App\Models\Team;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FootballApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['sanctum.stateful' => ['localhost']]);
        $this->seed(RoleSeeder::class);
    }

    public function test_guests_cannot_read_games(): void
    {
        $this->getJson('/api/games')->assertUnauthorized();
    }

    public function test_login_and_logout_session(): void
    {
        $user = User::factory()->create(['password' => 'example-password']);
        $user->assignRole('player');
        $headers = ['Origin' => 'http://localhost'];
        $this->withHeaders($headers)->postJson('/api/login', ['email' => $user->email, 'password' => 'wrong'])->assertUnprocessable();
        $this->withHeaders($headers)->postJson('/api/login', ['email' => $user->email, 'password' => 'example-password'])->assertOk()->assertJsonPath('roles.0.name', 'player');
        $this->getJson('/api/me')->assertOk();
        $this->postJson('/api/logout')->assertNoContent();
        $this->assertGuest('web');
    }

    public function test_only_admin_can_manage_users(): void
    {
        $player = User::factory()->create();
        $player->assignRole('player');
        $payload = ['name' => 'Игрок', 'email' => 'player@example.com', 'password' => 'long-password-123', 'role' => 'organizer'];
        $this->actingAs($player)->postJson('/api/users', $payload)->assertForbidden();
        $admin = User::factory()->create();
        $admin->assignRole('admin');
        $id = $this->actingAs($admin)->postJson('/api/users', $payload)->assertCreated()->json('id');
        $this->assertTrue(User::findOrFail($id)->hasRole('organizer'));
        $this->patchJson('/api/users/'.$admin->id, ['role' => 'player'])->assertUnprocessable();
    }

    public function test_organizer_can_only_edit_own_games(): void
    {
        $organizer = User::factory()->create();
        $organizer->assignRole('organizer');
        $other = User::factory()->create();
        $other->assignRole('organizer');
        $home = Team::create(['name' => 'Команда А', 'owner_id' => $organizer->id]);
        $away = Team::create(['name' => 'Команда Б', 'owner_id' => $organizer->id]);
        $payload = ['home_team_id' => $home->id, 'away_team_id' => $away->id, 'starts_at' => '2027-01-01 18:00:00'];
        $this->actingAs($organizer)->postJson('/api/games', [...$payload, 'away_team_id' => $home->id])->assertUnprocessable();
        $id = $this->postJson('/api/games', $payload)->assertCreated()->json('id');
        $this->actingAs($other)->patchJson('/api/games/'.$id, ['venue' => 'Стадион'])->assertForbidden();
        $this->actingAs($organizer)->patchJson('/api/games/'.$id, ['home_score' => 2])->assertUnprocessable();
        $this->patchJson('/api/games/'.$id, ['home_score' => 2, 'away_score' => 1, 'status' => 'finished'])->assertOk();
        $this->assertDatabaseHas('games', ['id' => $id, 'home_score' => 2, 'away_score' => 1]);
    }
}
