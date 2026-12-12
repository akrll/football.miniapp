<?php
declare(strict_types=1);
namespace App;

final class Football
{
    public function __construct(private readonly Database $db) {}

    public function game(int $id): array
    {
        $game = $this->db->one('SELECT * FROM games WHERE id = ? AND deleted_at IS NULL', [$id]);
        if ($game === null) {
            throw new ApiException(404, 'Матч не найден.');
        }
        foreach (['id', 'organizer_id', 'home_team_id', 'away_team_id', 'home_score', 'away_score'] as $key) {
            $game[$key] = $game[$key] === null ? null : (int) $game[$key];
        }
        $game['starts_at'] = (new \DateTimeImmutable($game['starts_at'], new \DateTimeZone('UTC')))->format('Y-m-d\TH:i:s\Z');
        $game['home_team'] = $this->db->one('SELECT * FROM teams WHERE id = ?', [$game['home_team_id']]);
        $game['away_team'] = $this->db->one('SELECT * FROM teams WHERE id = ?', [$game['away_team_id']]);
        return $game;
    }

    public static function organizer(array $actor): void
    {
        if (!in_array($actor['role'], ['admin', 'organizer'], true)) {
            throw new ApiException(403, 'Для этого действия нужны права организатора.');
        }
    }

    public function createTeam(array $data, array $actor): array
    {
        self::organizer($actor);
        $name = Validation::text($data, 'name');
        $now = gmdate('Y-m-d H:i:s');
        $this->db->run('INSERT INTO teams (name, owner_id, created_at, updated_at) VALUES (?, ?, ?, ?)', [$name, $actor['id'], $now, $now]);
        return $this->db->one('SELECT * FROM teams WHERE id = ?', [(int) $this->db->connection()->lastInsertId()]);
    }

    public function createGame(array $data, array $actor): array
    {
        self::organizer($actor);
        $home = Validation::integer($data, 'home_team_id', 1);
        $away = Validation::integer($data, 'away_team_id', 1);
        foreach (['home_team_id' => $home, 'away_team_id' => $away] as $field => $id) {
            if (!$this->db->one('SELECT id FROM teams WHERE id = ?', [$id])) {
                Validation::fail($field, 'Команда не найдена.');
            }
        }
        if ($home === $away) {
            Validation::fail('away_team_id', 'Команды матча должны отличаться.');
        }
        $starts = Validation::date($data);
        $venue = Validation::text($data, 'venue', false);
        $now = gmdate('Y-m-d H:i:s');
        $this->db->run('INSERT INTO games (organizer_id, home_team_id, away_team_id, starts_at, venue, status, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)', [$actor['id'], $home, $away, $starts, $venue, 'scheduled', $now, $now]);
        return $this->game((int) $this->db->connection()->lastInsertId());
    }

    public function deleteGame(int $id, array $actor): void
    {
        Users::admin($actor);
        if ($this->db->run('UPDATE games SET deleted_at = ?, deleted_by_id = ? WHERE id = ? AND deleted_at IS NULL', [gmdate('Y-m-d H:i:s'), $actor['id'], $id])->rowCount() === 0) {
            throw new ApiException(404, 'Матч не найден.');
        }
    }

    public function updateGame(int $id, array $data, array $actor): array
    {
        $game = $this->game($id);
        self::organizer($actor);
        $updates = [];
        if (array_key_exists('starts_at', $data)) {
            $updates['starts_at'] = Validation::date($data);
        }
        if (array_key_exists('venue', $data)) {
            $updates['venue'] = Validation::text($data, 'venue', false);
        }
        if (array_key_exists('status', $data)) {
            if (!in_array($data['status'], ['scheduled', 'finished', 'cancelled'], true)) {
                Validation::fail('status', 'Неизвестный статус матча.');
            }
            $updates['status'] = $data['status'];
        }
        if (array_key_exists('home_score', $data) || array_key_exists('away_score', $data)) {
            $updates['home_score'] = Validation::integer($data, 'home_score', 0, 999);
            $updates['away_score'] = Validation::integer($data, 'away_score', 0, 999);
        }
        $updates['updated_at'] = gmdate('Y-m-d H:i:s');
        $columns = implode(', ', array_map(static fn (string $field): string => "$field = ?", array_keys($updates)));
        $this->db->run("UPDATE games SET {$columns} WHERE id = ?", [...array_values($updates), $id]);
        return $this->game($id);
    }
}
