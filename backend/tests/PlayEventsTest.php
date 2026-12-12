<?php
declare(strict_types=1);
namespace Tests;

use App\Application;
use App\Database;
use App\LoginLimiter;
use App\SessionStore;
use App\Users;
use PDO;
use Phinx\Db\Adapter\SQLiteAdapter;
use PHPUnit\Framework\TestCase;
use Slim\App;
use Slim\Psr7\Factory\ServerRequestFactory;
use Symfony\Component\Console\Output\NullOutput;

require_once dirname(__DIR__).'/migrations/20261212090000_initialize_football.php';
require_once dirname(__DIR__).'/migrations/20261213090000_add_play_events.php';
require_once dirname(__DIR__).'/migrations/20261214090000_add_match_outcomes.php';
require_once dirname(__DIR__).'/migrations/20261215090000_add_match_notes.php';
require_once dirname(__DIR__).'/migrations/20261216090000_use_note_time_only.php';
require_once dirname(__DIR__).'/migrations/20261217090000_add_note_goal_side.php';
require_once dirname(__DIR__).'/migrations/20261218090000_add_result_reviews.php';
require_once dirname(__DIR__).'/migrations/20261219090000_add_game_deletion.php';

final class EventSession implements SessionStore
{
    private array $data = [];
    public function start(): void {}
    public function get(string $key): mixed { return $this->data[$key] ?? null; }
    public function set(string $key, mixed $value): void { $this->data[$key] = $value; }
    public function rotate(): void {}
    public function clear(): void { $this->data = []; }
}

final class PlayEventsTest extends TestCase
{
    private Database $db;
    private App $app;
    private EventSession $session;
    private array $organizer;

    protected function setUp(): void
    {
        $this->db = new Database(new PDO('sqlite::memory:'));
        $output = new NullOutput();
        $adapter = new SQLiteAdapter(['adapter' => 'sqlite', 'connection' => $this->db->connection(), 'name' => ':memory:', 'suffix' => ''], null, $output);
        foreach ([new \InitializeFootball('test', 20261212090000, null, $output), new \AddPlayEvents('test', 20261213090000, null, $output), new \AddMatchOutcomes('test', 20261214090000, null, $output)] as $migration) {
            $migration->setAdapter($adapter);
            $migration->up();
        }
        $notesMigration = new \AddMatchNotes('test', 20261215090000, null, $output);
        $notesMigration->setAdapter($adapter);
        $notesMigration->up();
        $timeMigration = new \UseNoteTimeOnly('test', 20261216090000, null, $output);
        $timeMigration->setAdapter($adapter);
        $timeMigration->up();
        $sideMigration = new \AddNoteGoalSide('test', 20261217090000, null, $output);
        $sideMigration->setAdapter($adapter);
        $sideMigration->change();
        $reviewMigration = new \AddResultReviews('test', 20261218090000, null, $output);
        $reviewMigration->setAdapter($adapter);
        $reviewMigration->up();
        $deletion = new \AddGameDeletion('test', 20261219090000, null, $output);
        $deletion->setAdapter($adapter);
        $deletion->up();
        $this->session = new EventSession();
        $this->app = Application::create($this->db, $this->session, new LoginLimiter(sys_get_temp_dir().'/unused-event-limiter'));
        $this->organizer = $this->account('organizer');
        $this->actAs($this->organizer);
    }

    private function account(string $role): array
    {
        return (new Users($this->db))->create(['name' => 'Организатор', 'email' => bin2hex(random_bytes(6)).'@example.com', 'password' => 'example-password-123', 'role' => $role]);
    }

    private function actAs(array $account): void
    {
        $this->session->set('user_id', (int) $account['id']);
        $this->session->set('auth_version', (int) $account['auth_version']);
        $this->session->set('csrf', 'event-test-token');
    }

    private function req(string $method, string $path, ?array $body = null, int $expected = 200): array
    {
        $request = (new ServerRequestFactory())->createServerRequest($method, $path)->withHeader('Accept', 'application/json')->withHeader('X-XSRF-TOKEN', 'event-test-token');
        parse_str(parse_url($path, PHP_URL_QUERY) ?? '', $query);
        $request = $request->withQueryParams($query);
        if ($body !== null) {
            $request = $request->withHeader('Content-Type', 'application/json');
            $request->getBody()->write(json_encode($body, JSON_THROW_ON_ERROR));
        }
        $response = $this->app->handle($request);
        $content = (string) $response->getBody();
        self::assertSame($expected, $response->getStatusCode(), $content);
        return json_decode($content, true) ?? [];
    }

    private function payload(int $teams = 3, int $fields = 1): array
    {
        return ['name' => 'Вечерний футбол', 'starts_at' => '2027-01-01T18:00:00+05:00', 'team_count' => $teams, 'field_count' => $fields];
    }

    private function create(int $teams = 3, int $fields = 1): array
    {
        return $this->req('POST', '/api/events', $this->payload($teams, $fields), 201);
    }

    private function start(array $event, array $positions = [[1, 3]]): array
    {
        $pairs = array_map(static fn (array $pair): array => ['home_team_id' => $event['teams'][$pair[0] - 1]['id'], 'away_team_id' => $event['teams'][$pair[1] - 1]['id']], $positions);
        return $this->req('POST', '/api/events/'.$event['id'].'/start', ['first_pairs' => $pairs]);
    }

    private function active(array $event): array
    {
        return array_values(array_filter($event['matches'], static fn (array $match): bool => $match['status'] === 'playing'));
    }

    private function score(array $event, int $home = 1, int $away = 0, int $index = 0): array
    {
        $match = $this->active($event)[$index];
        return $this->req('POST', '/api/events/'.$event['id'].'/matches/'.$match['id'].'/result', ['result' => $home === $away ? 'draw' : ($home > $away ? 'home' : 'away')]);
    }

    private function pair(array $event): array
    {
        $match = $this->active($event)[0];
        return [$match['home_team']['position'], $match['away_team']['position']];
    }

    private function assertSafe(array $event): void
    {
        $active = $this->active($event);
        self::assertLessThanOrEqual($event['field_count'], count($active));
        $ids = [];
        foreach ($active as $match) {
            array_push($ids, $match['home_team_id'], $match['away_team_id']);
        }
        self::assertCount(count(array_unique($ids)), $ids, 'A team is on two fields at once.');
        self::assertCount(count(array_unique(array_column($active, 'field_no'))), $active, 'A field has two active matches.');
        self::assertCount(intdiv($event['team_count'] * ($event['team_count'] - 1), 2), $event['matches']);
        self::assertCount(count($event['matches']), array_unique(array_column($event['matches'], 'pair_key')), 'A pair is repeated within the round.');
    }

    public function test_creation_rosters_and_validation(): void
    {
        $event = $this->create();
        self::assertSame('planned', $event['status']);
        self::assertSame('2027-01-01T13:00:00Z', $event['starts_at']);
        self::assertSame([], $event['teams'][0]['players']);
        $teams = [['name' => 'А', 'players' => array_fill(0, 8, 'Игрок')], ['name' => 'Б'], ['name' => 'В']];
        $withPlayers = $this->req('POST', '/api/events', [...$this->payload(), 'teams' => $teams], 201);
        self::assertCount(8, $withPlayers['teams'][0]['players']);
        $teams[0]['players'][] = 'Девятый';
        $this->req('POST', '/api/events', [...$this->payload(), 'teams' => $teams], 422);
        foreach ([['team_count' => 1], ['field_count' => 0], ['field_count' => 2], ['teams' => []]] as $invalid) {
            $this->req('POST', '/api/events', [...$this->payload(), ...$invalid], 422);
        }
        self::assertSame(2, $this->req('GET', '/api/events')['total']);
    }

    public function test_three_team_example_and_fixed_following_rounds(): void
    {
        $event = $this->start($this->create());
        self::assertSame([1, 3], $this->pair($event));
        $event = $this->score($event, 2, 0);
        self::assertSame([3, 0, 0], array_column($event['standings'], 'points'));
        self::assertSame([1, 0, 1], array_column($event['standings'], 'played'));
        self::assertSame([1, 2], $this->pair($event));
        $event = $this->score($event, 0, 2);
        self::assertSame([2, 3], $this->pair($event));
        self::assertSame(0, $event['completed_rounds']);
        self::assertSame([2, 1, 1], array_column($event['standings'], 'played'));
        self::assertSame([3, 3, 0], array_column($event['standings'], 'points'));
        $event = $this->score($event);
        self::assertSame(1, $event['completed_rounds']);
        self::assertSame(2, $event['current_round']);
        self::assertSame([2, 2, 2], array_column($event['standings'], 'played'));
        self::assertSame([1, 3], $this->pair($event));
        $event = $this->score($event, 0, 9);
        self::assertSame([1, 2], $this->pair($event), 'Later-round order must not change with winners.');
        $event = $this->score($event, 9, 0);
        self::assertSame([2, 3], $this->pair($event));
        $event = $this->score($event);
        self::assertSame(3, $event['current_round']);
        self::assertSame([1, 3], $this->pair($event));
        self::assertSame([4, 4, 4], array_column($event['standings'], 'played'));
    }

    public function test_away_winner_continues_and_draw_uses_first_selected_team(): void
    {
        $event = $this->start($this->create());
        $event = $this->score($event, 0, 1);
        self::assertSame([3, 2], $this->pair($event));
        $event = $this->score($event, 1, 1);
        self::assertSame([1, 2], $this->pair($event));
        $other = $this->start($this->create(), [[3, 1]]);
        $other = $this->score($other, 2, 2);
        self::assertSame([3, 2], $this->pair($other));
    }

    public function test_unfinished_round_is_preserved_in_history_but_excluded_from_totals(): void
    {
        $event = $this->score($this->start($this->create()), 4, 0);
        self::assertSame([3, 0, 0], array_column($event['standings'], 'points'));
        $finished = $this->req('POST', '/api/events/'.$event['id'].'/finish', []);
        self::assertSame('finished', $finished['status']);
        self::assertSame(0, $finished['completed_rounds']);
        self::assertSame([0, 0, 0], array_column($finished['standings'], 'points'));
        self::assertSame(1, $finished['history']['total']);
        self::assertFalse($finished['history']['data'][0]['is_counted']);
        self::assertSame([], $this->active($finished));
        self::assertSame(2, count(array_filter($finished['matches'], static fn (array $row): bool => $row['status'] === 'cancelled')));
        $this->req('POST', '/api/events/'.$event['id'].'/finish', [], 409);
    }

    public function test_previous_full_round_survives_finishing_partway_through_next_round(): void
    {
        $event = $this->start($this->create());
        for ($i = 0; $i < 3; $i++) { $event = $this->score($event); }
        $baseline = $event['standings'];
        $event = $this->score($event, 100, 0);
        $event = $this->req('POST', '/api/events/'.$event['id'].'/finish', []);
        self::assertSame($baseline, $event['standings']);
        self::assertSame(1, $event['completed_rounds']);
        self::assertFalse($event['history']['data'][0]['is_counted']);
        self::assertCount(3, array_filter($event['history']['data'], static fn (array $row): bool => $row['is_counted']));
    }

    public function test_multiple_fields_even_and_odd_team_counts_complete_without_conflicts(): void
    {
        foreach ([4, 5, 6, 7] as $count) {
            $fields = min(3, intdiv($count, 2));
            $opening = [];
            for ($i = 0; $i < $fields; $i++) { $opening[] = [$i + 1, $count - $i]; }
            $event = $this->start($this->create($count, $fields), $opening);
            $pairCount = intdiv($count * ($count - 1), 2);
            for ($i = 0; $i < $pairCount * 2; $i++) {
                $this->assertSafe($event);
                self::assertNotEmpty($this->active($event), 'Schedule deadlocked.');
                $index = count($this->active($event)) - 1;
                $event = $this->score($event, $i % 3, ($i + 1) % 3, $index);
            }
            self::assertSame(2, $event['completed_rounds']);
            self::assertSame(3, $event['current_round']);
            self::assertSame(array_fill(0, $count, 2 * ($count - 1)), array_column($event['standings'], 'played'));
            $first = $this->db->all('SELECT home_team_id, away_team_id FROM play_matches WHERE event_id = ? AND round_no = 1 ORDER BY sequence_no', [$event['id']]);
            $second = $this->db->all('SELECT home_team_id, away_team_id FROM play_matches WHERE event_id = ? AND round_no = 2 ORDER BY template_order', [$event['id']]);
            self::assertSame($first, $second);
            $this->req('POST', '/api/events/'.$event['id'].'/finish', []);
        }
    }

    public function test_start_validation_and_duplicate_result_are_atomic(): void
    {
        $event = $this->create(4, 2);
        $one = $event['teams'][0]['id'];
        $two = $event['teams'][1]['id'];
        $three = $event['teams'][2]['id'];
        $this->req('POST', '/api/events/'.$event['id'].'/start', ['first_pairs' => [['home_team_id' => $one, 'away_team_id' => $two], ['home_team_id' => $one, 'away_team_id' => $three]]], 422);
        $this->req('POST', '/api/events/'.$event['id'].'/start', ['first_pairs' => [['home_team_id' => $one, 'away_team_id' => $two]]], 422);
        self::assertSame(0, (int) $this->db->one('SELECT COUNT(*) AS n FROM play_matches')['n']);
        $event = $this->start($event, [[1, 4], [2, 3]]);
        $match = $this->active($event)[0];
        $this->req('POST', '/api/events/'.$event['id'].'/matches/'.$match['id'].'/result', ['home_score' => 1], 422);
        $event = $this->score($event);
        $version = $event['version'];
        $this->req('POST', '/api/events/'.$event['id'].'/matches/'.$match['id'].'/result', ['home_score' => 5, 'away_score' => 0], 409);
        self::assertSame($version, $this->req('GET', '/api/events/'.$event['id'])['version']);
        $this->req('POST', '/api/events/'.$event['id'].'/start', ['first_pairs' => []], 409);
    }

    public function test_any_organizer_manages_events_and_players_cannot_manage_results(): void
    {
        $event = $this->create();
        $other = $this->account('organizer');
        $this->actAs($other);
        $event = $this->start($event);
        self::assertSame($this->organizer['id'], $event['organizer_id']);
        $match = $this->active($event)[0];
        $player = $this->account('player');
        $this->actAs($player);
        $this->req('GET', '/api/events/'.$event['id']);
        $this->req('POST', '/api/events', $this->payload(), 403);
        $this->req('POST', '/api/events/'.$event['id'].'/finish', [], 403);
        $this->req('POST', '/api/events/'.$event['id'].'/matches/'.$match['id'].'/result', ['result' => 'home'], 403);
        $this->actAs($other);
        $event = $this->score($event);
        self::assertSame($other['name'], $event['history']['data'][0]['saved_by_name']);
        $event = $this->req('POST', '/api/events/'.$event['id'].'/finish', []);
        self::assertSame('finished', $event['status']);
        $this->actAs($this->account('admin'));
        $this->start($this->create());
    }

    public function test_two_teams_repeat_and_draws_count_as_draws(): void
    {
        $event = $this->start($this->create(2), [[2, 1]]);
        $event = $this->score($event, 0, 0);
        self::assertSame(1, $event['completed_rounds']);
        self::assertSame([2, 1], $this->pair($event));
        self::assertSame([1, 1], array_column($event['standings'], 'draws'));
        self::assertSame([0, 0], array_column($event['standings'], 'wins'));
        self::assertSame([1, 1], array_column($event['standings'], 'points'));
    }

    public function test_points_are_three_for_win_one_for_draw_zero_for_loss(): void
    {
        $event = $this->start($this->create());
        $event = $this->score($event, 1, 0);
        $event = $this->score($event, 0, 0);
        self::assertSame([4, 1, 0], array_column($event['standings'], 'points'));
        $event = $this->score($event, 0, 1);
        self::assertSame([4, 1, 3], array_column($event['standings'], 'points'));
        self::assertArrayNotHasKey('home_score', $event['history']['data'][0]);
        self::assertSame('away', $event['history']['data'][0]['result']);
    }

    public function test_notes_validate_time_and_type_and_survive_match_completion(): void
    {
        $event = $this->start($this->create());
        $match = $this->active($event)[0];
        $url = '/api/events/'.$event['id'].'/matches/'.$match['id'].'/notes';
        $this->req('POST', $url, ['type' => 'unknown'], 422);
        $this->req('POST', $url, ['type' => 'goal', 'occurred_time' => '25:60'], 422);
        foreach (['foul', 'goal', 'var', 'save'] as $type) {
            $event = $this->req('POST', $url, ['type' => $type, 'occurred_time' => '18:12', 'goal_side' => 'near']);
        }
        self::assertCount(4, $event['matches'][0]['notes']);
        self::assertSame('save', $event['matches'][0]['notes'][3]['type']);
        self::assertSame('18:12', $event['matches'][0]['notes'][0]['occurred_time']);
        self::assertSame('near', $event['matches'][0]['notes'][0]['goal_side']);
        $this->req('POST', $url, ['type' => 'goal', 'occurred_time' => '18:12'], 422);
        $this->req('POST', $url, ['type' => 'goal', 'occurred_time' => '18:12', 'goal_side' => 'invalid'], 422);
        self::assertSame([0, 0, 0], array_column($event['standings'], 'points'));
        $this->actAs($this->account('organizer'));
        $event = $this->req('POST', $url, ['type' => 'goal', 'occurred_time' => '18:13', 'goal_side' => 'far']);
        self::assertCount(5, $event['matches'][0]['notes']);
        $this->actAs($this->account('player'));
        $this->req('POST', $url, ['type' => 'goal'], 422);
        $this->actAs($this->organizer);
        $event = $this->req('POST', $url, ['type' => 'foul', 'occurred_time' => '00:01', 'goal_side' => 'far']);
        self::assertSame('far', $event['matches'][0]['notes'][5]['goal_side']);
        self::assertCount(6, $event['matches'][0]['notes']);
        $event = $this->score($event);
        self::assertCount(6, $event['history']['data'][0]['notes']);
        $this->req('POST', $url, ['type' => 'goal'], 409);
    }

    public function test_player_can_add_notes_only_to_playing_matches_without_other_management_rights(): void
    {
        $event = $this->start($this->create());
        $match = $this->active($event)[0];
        $queued = array_values(array_filter($event['matches'], static fn (array $row): bool => $row['status'] === 'queued'))[0];
        $url = '/api/events/'.$event['id'];
        $notesUrl = $url.'/matches/'.$match['id'].'/notes';
        $data = ['type' => 'save', 'occurred_time' => '19:20', 'goal_side' => 'near'];
        $player = $this->account('player');
        $this->actAs($player);
        $event = $this->req('POST', $notesUrl, $data);
        $note = $this->active($event)[0]['notes'][0];
        self::assertSame($player['id'], $note['author_id']);
        self::assertSame('save', $note['type']);
        self::assertSame([0, 0, 0], array_column($event['standings'], 'points'));
        $this->req('POST', $url.'/matches/'.$queued['id'].'/notes', $data, 409);
        $this->req('POST', $url.'/matches/999999/notes', $data, 404);
        $this->req('PATCH', $notesUrl.'/'.$note['id'], $data, 403);
        $this->req('DELETE', $notesUrl.'/'.$note['id'], null, 403);
        $this->req('POST', $url.'/matches/'.$match['id'].'/result', ['result' => 'home'], 403);
        $this->req('POST', $url.'/finish', [], 403);
        $this->req('POST', $url.'/start', ['first_pairs' => []], 403);
        $this->actAs($this->organizer);
        $event = $this->score($event);
        $nextMatch = $this->active($event)[0];
        $this->actAs($player);
        $this->req('POST', $notesUrl, $data, 409);
        $this->actAs($this->organizer);
        $this->req('POST', $url.'/finish', []);
        $this->actAs($player);
        $this->req('POST', $url.'/matches/'.$nextMatch['id'].'/notes', $data, 409);
        $this->session->clear();
        $this->session->set('csrf', 'event-test-token');
        $this->req('POST', $notesUrl, $data, 401);
    }

    public function test_result_author_snapshot_and_admin_correction_recalculate_points_without_changing_schedule(): void
    {
        $event = $this->start($this->create());
        $matchId = $this->active($event)[0]['id'];
        $url = '/api/events/'.$event['id'].'/matches/'.$matchId.'/result';
        $event = $this->req('POST', $url, ['result' => 'home', 'saved_by_name' => 'Подмена']);
        self::assertSame($this->organizer['name'], $event['history']['data'][0]['saved_by_name']);
        $this->db->run('UPDATE users SET name = ? WHERE id = ?', ['Новое имя', $this->organizer['id']]);
        $event = $this->score($this->score($event));
        self::assertSame([6, 3, 0], array_column($event['standings'], 'points'));
        $schedule = $event['schedule'];
        $activeIds = array_column($this->active($event), 'id');
        $this->req('PATCH', $url, ['result' => 'away'], 403);
        $admin = $this->account('admin');
        $this->actAs($admin);
        $this->req('PATCH', $url, ['result' => 'invalid'], 422);
        $this->req('PATCH', $url, ['result' => 'away', 'expected_result' => 'draw'], 409);
        $event = $this->req('PATCH', $url, ['result' => 'away', 'expected_result' => 'home']);
        self::assertSame([3, 3, 3], array_column($event['standings'], 'points'));
        self::assertSame($schedule, $event['schedule']);
        self::assertSame($activeIds, array_column($this->active($event), 'id'));
        $match = $this->db->one('SELECT * FROM play_matches WHERE id = ?', [$matchId]);
        self::assertSame($this->organizer['name'], $match['saved_by_name']);
        self::assertSame($admin['name'], $match['edited_by_name']);
        self::assertSame('result_changed', $this->db->one('SELECT action FROM match_audit WHERE match_id = ?', [$matchId])['action']);
    }

    public function test_review_migration_preserves_existing_matches_and_notes_with_foreign_keys(): void
    {
        $db = new Database(new PDO('sqlite::memory:'));
        $output = new NullOutput();
        $adapter = new SQLiteAdapter(['adapter' => 'sqlite', 'connection' => $db->connection(), 'name' => ':memory:', 'suffix' => ''], null, $output);
        foreach ([new \InitializeFootball('test', 20261212090000, null, $output), new \AddPlayEvents('test', 20261213090000, null, $output), new \AddMatchOutcomes('test', 20261214090000, null, $output), new \AddMatchNotes('test', 20261215090000, null, $output), new \UseNoteTimeOnly('test', 20261216090000, null, $output)] as $migration) {
            $migration->setAdapter($adapter);
            $migration->up();
        }
        $sides = new \AddNoteGoalSide('test', 20261217090000, null, $output);
        $sides->setAdapter($adapter); $sides->change();
        $deletion = new \AddGameDeletion('test', 20261219090000, null, $output);
        $deletion->setAdapter($adapter); $deletion->up();
        $actor = (new Users($db))->create(['name' => 'Существующий организатор', 'email' => 'existing@example.com', 'password' => 'test-password-123', 'role' => 'organizer']);
        $events = new \App\PlayEvents($db);
        $event = $events->create($this->payload(2), $actor);
        $event = $events->start($event['id'], ['first_pairs' => [['home_team_id' => $event['teams'][0]['id'], 'away_team_id' => $event['teams'][1]['id']]]], $actor);
        $matchId = $event['matches'][0]['id'];
        $db->run('INSERT INTO play_match_notes (match_id, author_id, type, occurred_time, goal_side, created_at) VALUES (?, ?, ?, ?, ?, ?)', [$matchId, $actor['id'], 'goal', '18:30', 'near', '2026-12-12 18:30:00']);
        $upgrade = new \AddResultReviews('test', 20261218090000, null, $output);
        $upgrade->setAdapter($adapter); $upgrade->up();
        self::assertSame('18:30', $events->detail($event['id'])['matches'][0]['notes'][0]['occurred_time']);
        self::assertNull($db->one('SELECT saved_by_name FROM play_matches WHERE id = ?', [$matchId])['saved_by_name']);
        self::assertSame([], $db->all('PRAGMA foreign_key_check'));
    }

    public function test_only_admin_can_resume_and_preserve_unfinished_round_matches_and_notes(): void
    {
        $event = $this->score($this->start($this->create()));
        $points = array_column($event['standings'], 'points');
        $match = $this->active($event)[0];
        $url = '/api/events/'.$event['id'];
        $this->req('POST', $url.'/matches/'.$match['id'].'/notes', ['type' => 'save', 'occurred_time' => '18:30', 'goal_side' => 'far']);
        $event = $this->req('POST', $url.'/finish', []);
        $history = $event['history'];
        $this->req('POST', $url.'/resume', [], 403);
        $this->actAs($this->account('player'));
        $this->req('POST', $url.'/resume', [], 403);
        $this->actAs($this->account('admin'));
        $event = $this->req('POST', $url.'/resume', []);
        self::assertSame('active', $event['status']);
        self::assertNull($event['finished_at']);
        self::assertSame(1, $event['current_round']);
        self::assertSame(0, $event['completed_rounds']);
        self::assertSame($points, array_column($event['standings'], 'points'));
        self::assertSame($history, $event['history']);
        $restored = $this->active($event)[0];
        foreach (['id', 'home_team_id', 'away_team_id', 'field_no', 'sequence_no', 'started_at'] as $field) {
            self::assertSame($match[$field], $restored[$field]);
        }
        self::assertSame('save', $restored['notes'][0]['type']);
        $this->req('POST', $url.'/resume', [], 409);
        $this->req('GET', $url.'/summary', null, 409);
        $event = $this->score($this->score($event));
        self::assertSame(1, $event['completed_rounds']);
        $schedule = $event['schedule'];
        $event = $this->req('POST', $url.'/finish', []);
        $event = $this->req('POST', $url.'/resume', []);
        self::assertSame(2, $event['current_round']);
        self::assertSame(1, $event['completed_rounds']);
        self::assertSame($schedule, $event['schedule']);
        self::assertSame(3, $event['history']['total']);
        $this->req('DELETE', $url, null, 204);
        $this->req('POST', $url.'/resume', [], 404);
    }

    public function test_resume_restores_all_fields_without_booking_a_team_twice(): void
    {
        $event = $this->start($this->create(5, 2), [[1, 2], [3, 4]]);
        $event = $this->score($event);
        $matches = $this->active($event);
        $url = '/api/events/'.$event['id'];
        $this->req('POST', $url.'/finish', []);
        $this->actAs($this->account('admin'));
        $event = $this->req('POST', $url.'/resume', []);
        self::assertSame($matches, $this->active($event));
        while ($event['completed_rounds'] === 0) {
            $active = $this->active($event);
            self::assertNotEmpty($active);
            $teams = [...array_column($active, 'home_team_id'), ...array_column($active, 'away_team_id')];
            self::assertCount(count($teams), array_unique($teams));
            $event = $this->score($event);
        }
        self::assertSame(10, $event['history']['total']);
    }

    public function test_event_finished_before_start_returns_to_preparation_on_resume(): void
    {
        $event = $this->create();
        $url = '/api/events/'.$event['id'];
        $this->actAs($this->account('admin'));
        $this->req('POST', $url.'/resume', [], 409);
        $this->req('POST', $url.'/finish', []);
        $event = $this->req('POST', $url.'/resume', []);
        self::assertSame('planned', $event['status']);
        self::assertNull($event['finished_at']);
        self::assertSame([], $event['matches']);
        $event = $this->start($event);
        self::assertSame('active', $event['status']);
    }

    public function test_default_event_names_use_the_game_date_and_time_for_duplicates(): void
    {
        $payload = $this->payload();
        unset($payload['name']);
        $first = $this->req('POST', '/api/events', $payload, 201);
        self::assertSame('Футбольное мероприятие 01.01.2027', $first['name']);
        $names = [$first['name']];
        for ($i = 0; $i < 3; $i++) {
            $next = $this->req('POST', '/api/events', $payload, 201);
            self::assertMatchesRegularExpression('/^Футбольное мероприятие 01\.01\.2027 \d{2}:\d{2}:\d{2}(?: \(\d+\))?$/u', $next['name']);
            $names[] = $next['name'];
        }
        self::assertCount(4, array_unique($names));
        $otherDate = $this->req('POST', '/api/events', [...$payload, 'starts_at' => '2027-01-02'], 201);
        self::assertSame('Футбольное мероприятие 02.01.2027', $otherDate['name']);
        self::assertSame($first['name'], $this->req('GET', '/api/events/'.$first['id'])['name']);
    }

    public function test_summary_exports_all_notes_without_authors_and_only_after_finish(): void
    {
        $event = $this->create(2);
        $url = '/api/events/'.$event['id'];
        $this->req('GET', $url.'/summary', null, 409);
        $event = $this->start($event, [[1, 2]]);
        for ($i = 0; $i < 23; $i++) {
            $match = $this->active($event)[0];
            $this->req('POST', $url.'/matches/'.$match['id'].'/notes', ['type' => 'save', 'occurred_time' => '18:30', 'goal_side' => 'far']);
            $event = $this->score($event, 0, 1);
        }
        $match = $this->active($event)[0];
        $this->req('POST', $url.'/matches/'.$match['id'].'/notes', ['type' => 'var', 'occurred_time' => '18:31', 'goal_side' => 'near']);
        $this->req('GET', $url.'/summary', null, 409);
        $this->req('POST', $url.'/finish', []);
        $this->actAs($this->account('player'));
        $report = $this->req('GET', $url.'/summary');
        self::assertCount(24, $report['notes']);
        self::assertSame(23, $report['completed_rounds']);
        self::assertSame([true, false], array_values(array_unique(array_column($report['notes'], 'is_counted'), SORT_REGULAR)));
        self::assertSame([24, 'var'], [$report['notes'][23]['round_no'], $report['notes'][23]['type']]);
        self::assertSame(23, array_sum(array_column($report['standings'], 'wins')));
        self::assertGreaterThanOrEqual($report['standings'][1]['points'], $report['standings'][0]['points']);
        self::assertSame(['id', 'name', 'starts_at', 'completed_rounds', 'standings', 'notes'], array_keys($report));
        foreach ($report['notes'] as $note) {
            self::assertSame(['round_no', 'field_no', 'home_name', 'away_name', 'is_counted', 'occurred_time', 'type', 'goal_side'], array_keys($note));
        }
        $this->actAs($this->account('admin'));
        $this->req('DELETE', $url, null, 204);
        $this->req('GET', $url.'/summary', null, 404);
        $empty = $this->start($this->create(2), [[1, 2]]);
        $this->req('POST', '/api/events/'.$empty['id'].'/finish', []);
        self::assertSame([], $this->req('GET', '/api/events/'.$empty['id'].'/summary')['notes']);
    }

    public function test_only_admin_can_delete_events_and_their_history_is_preserved(): void
    {
        $event = $this->start($this->create());
        $matchId = $this->active($event)[0]['id'];
        $url = '/api/events/'.$event['id'];
        $this->req('POST', $url.'/matches/'.$matchId.'/notes', ['type' => 'goal', 'occurred_time' => '12:30', 'goal_side' => 'near']);
        $event = $this->score($event);
        $this->req('POST', $url.'/matches/'.$matchId.'/disputes', ['reason' => 'Проверить'], 201);
        $this->req('DELETE', $url, null, 403);
        $this->actAs($this->account('player'));
        $this->req('DELETE', $url, null, 403);
        $admin = $this->account('admin');
        $this->actAs($admin);
        $this->req('PATCH', $url.'/matches/'.$matchId.'/result', ['result' => 'draw']);
        $this->req('DELETE', $url, null, 204);
        self::assertSame(0, $this->req('GET', '/api/events')['total']);
        $this->req('GET', $url, null, 404);
        $this->req('DELETE', $url, null, 404);
        $this->req('POST', $url.'/finish', [], 404);
        $this->req('POST', $url.'/start', ['first_pairs' => []], 404);
        $this->req('POST', $url.'/matches/'.$matchId.'/notes', ['type' => 'goal'], 404);
        $this->req('POST', $url.'/matches/'.$matchId.'/disputes', ['reason' => 'Повтор'], 404);
        $this->req('PATCH', $url.'/matches/'.$matchId.'/result', ['result' => 'away'], 404);
        $row = $this->db->one('SELECT deleted_at, deleted_by_id FROM play_events WHERE id = ?', [$event['id']]);
        self::assertNotNull($row['deleted_at']);
        self::assertSame($admin['id'], (int) $row['deleted_by_id']);
        foreach (['play_match_notes', 'match_disputes', 'match_audit'] as $table) {
            self::assertSame(1, (int) $this->db->one("SELECT COUNT(*) AS n FROM {$table} WHERE match_id = ?", [$matchId])['n']);
        }
        self::assertSame([], $this->db->all('PRAGMA foreign_key_check'));
        foreach (['planned', 'finished'] as $status) {
            $other = $this->create();
            if ($status === 'finished') { $other = $this->start($other); $this->req('POST', '/api/events/'.$other['id'].'/finish', []); }
            $this->req('DELETE', '/api/events/'.$other['id'], null, 204);
        }
    }

    public function test_disputes_are_private_to_admin_and_cannot_be_duplicated(): void
    {
        $event = $this->start($this->create());
        $matchId = $this->active($event)[0]['id'];
        $url = '/api/events/'.$event['id'].'/matches/'.$matchId.'/disputes';
        $this->req('POST', $url, ['reason' => 'Проверка'], 409);
        $event = $this->score($event);
        $points = array_column($event['standings'], 'points');
        $this->actAs($this->account('player'));
        $this->req('POST', $url, ['reason' => '   '], 422);
        $this->req('POST', $url, ['reason' => 'Секретная причина спора'], 201);
        $this->req('POST', $url, ['reason' => 'Повтор'], 409);
        $this->req('GET', '/api/admin/disputes', null, 403);
        $public = $this->req('GET', '/api/events/'.$event['id']);
        self::assertStringNotContainsString('Секретная причина', json_encode($public, JSON_UNESCAPED_UNICODE));
        self::assertArrayNotHasKey('disputes', $public);
        self::assertSame($points, array_column($public['standings'], 'points'));
        $this->actAs($this->organizer);
        $this->req('GET', '/api/admin/disputes', null, 403);
        $this->req('PATCH', '/api/admin/disputes/1', ['status' => 'resolved'], 403);
        $this->actAs($this->account('admin'));
        $list = $this->req('GET', '/api/admin/disputes');
        self::assertSame(1, $list['total']);
        self::assertSame('Секретная причина спора', $list['data'][0]['reason']);
        $id = $list['data'][0]['id'];
        $this->req('PATCH', '/api/admin/disputes/'.$id, ['status' => 'bad'], 422);
        $this->req('PATCH', '/api/admin/disputes/'.$id, ['status' => 'resolved', 'resolution' => 'Проверено'], 204);
        $this->req('PATCH', '/api/admin/disputes/'.$id, ['status' => 'dismissed'], 409);
        self::assertSame('resolved', $this->req('GET', '/api/admin/disputes')['data'][0]['status']);
    }

    public function test_only_admin_can_manage_notes_on_finished_matches_with_audit_trail(): void
    {
        $event = $this->start($this->create());
        $matchId = $this->active($event)[0]['id'];
        $event = $this->score($event);
        $event = $this->req('POST', '/api/events/'.$event['id'].'/finish', []);
        $url = '/api/events/'.$event['id'].'/matches/'.$matchId.'/notes';
        $data = ['type' => 'goal', 'occurred_time' => '18:30', 'goal_side' => 'near'];
        $this->req('POST', $url, $data, 409);
        $this->actAs($this->account('admin'));
        $event = $this->req('POST', $url, $data);
        $noteId = $event['history']['data'][0]['notes'][0]['id'];
        $this->actAs($this->organizer);
        $this->req('PATCH', $url.'/'.$noteId, $data, 403);
        $this->req('DELETE', $url.'/'.$noteId, null, 403);
        $this->actAs($this->account('admin'));
        $this->req('PATCH', $url.'/'.$noteId, [...$data, 'occurred_time' => '25:01'], 422);
        $event = $this->req('PATCH', $url.'/'.$noteId, ['type' => 'save', 'occurred_time' => '18:32', 'goal_side' => 'far']);
        self::assertSame('save', $event['history']['data'][0]['notes'][0]['type']);
        $event = $this->req('DELETE', $url.'/'.$noteId);
        self::assertSame([], $event['history']['data'][0]['notes']);
        self::assertSame(['note_added', 'note_changed', 'note_deleted'], array_column($this->db->all('SELECT action FROM match_audit ORDER BY id'), 'action'));
        self::assertSame([0, 0, 0], array_column($event['standings'], 'points'));
    }
}
