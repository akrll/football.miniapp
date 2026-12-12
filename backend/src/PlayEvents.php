<?php
declare(strict_types=1);
namespace App;

final class PlayEvents
{
    public function __construct(private readonly Database $db) {}

    public function listing(int $page): array
    {
        $page = max(1, min(1000000, $page));
        $total = (int) $this->db->one('SELECT COUNT(*) AS n FROM play_events WHERE deleted_at IS NULL')['n'];
        $offset = ($page - 1) * 20;
        $rows = $this->db->all("SELECT * FROM play_events WHERE deleted_at IS NULL ORDER BY id DESC LIMIT 20 OFFSET {$offset}");
        return ['data' => array_map($this->formatEvent(...), $rows), 'current_page' => $page, 'last_page' => max(1, (int) ceil($total / 20)), 'total' => $total];
    }

    public function delete(int $id, array $actor): void
    {
        Users::admin($actor);
        $this->mutate($id, $actor, function () use ($id, $actor): void {
            $this->db->run('UPDATE play_events SET deleted_at = ?, deleted_by_id = ? WHERE id = ?', [gmdate('Y-m-d H:i:s'), $actor['id'], $id]);
        });
    }

    public function create(array $data, array $actor): array
    {
        Football::organizer($actor);
        $count = Validation::integer($data, 'team_count', 2, 32);
        $fields = Validation::integer($data, 'field_count', 1, intdiv($count, 2));
        $name = Validation::text($data, 'name', false);
        $starts = Validation::date($data);
        $venue = Validation::text($data, 'venue', false);
        $teams = $data['teams'] ?? null;
        if ($teams === null) {
            $teams = array_fill(0, $count, []);
        }
        if (!is_array($teams) || !array_is_list($teams) || count($teams) !== $count) {
            Validation::fail('teams', 'Количество составов должно совпадать с количеством команд.');
        }
        $validated = [];
        $names = [];
        foreach ($teams as $i => $team) {
            if (!is_array($team)) {
                Validation::fail('teams', 'Некорректные данные команды.');
            }
            $teamName = Validation::text(['name' => $team['name'] ?? 'Команда '.($i + 1)], 'name');
            if (in_array(mb_strtolower($teamName), $names, true)) {
                Validation::fail('teams', 'Названия команд должны отличаться.');
            }
            $names[] = mb_strtolower($teamName);
            $players = $team['players'] ?? [];
            if (!is_array($players) || !array_is_list($players) || count($players) > 8) {
                Validation::fail('players', 'В одной команде может быть не более 8 игроков.');
            }
            $roster = [];
            foreach ($players as $player) {
                if (!is_string($player) || mb_strlen($player) > 255) {
                    Validation::fail('players', 'Имя игрока должно быть строкой не длиннее 255 символов.');
                }
                if (trim($player) !== '') {
                    $roster[] = trim($player);
                }
            }
            $validated[] = ['name' => $teamName, 'players' => $roster];
        }
        $id = $this->db->transaction(function () use ($actor, $name, $starts, $venue, $count, $fields, $validated): int {
            if ($name === null) {
                $base = 'Футбольное мероприятие '.(new \DateTimeImmutable($starts))->format('d.m.Y');
                $name = $base;
                if ($this->db->one('SELECT id FROM play_events WHERE name = ?', [$name])) {
                    $time = new \DateTimeImmutable('now', new \DateTimeZone(Config::get('APP_TIMEZONE', 'UTC')));
                    $name = $base.' '.$time->format('H:i:s');
                    $suffix = 2;
                    $timedName = $name;
                    while ($this->db->one('SELECT id FROM play_events WHERE name = ?', [$name])) {
                        $name = $timedName.' ('.$suffix++.')';
                    }
                }
            }
            $this->db->run('INSERT INTO play_events (organizer_id, name, starts_at, venue, team_count, field_count, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)', [$actor['id'], $name, $starts, $venue, $count, $fields, gmdate('Y-m-d H:i:s')]);
            $id = (int) $this->db->connection()->lastInsertId();
            foreach ($validated as $i => $team) {
                $this->db->run('INSERT INTO play_teams (event_id, position, name, players_json) VALUES (?, ?, ?, ?)', [$id, $i + 1, $team['name'], json_encode($team['players'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)]);
            }
            return $id;
        });
        return $this->detail($id);
    }

    public function start(int $id, array $data, array $actor): array
    {
        $this->mutate($id, $actor, function (array $event) use ($id, $data): void {
            if ($event['status'] !== 'planned') {
                throw new ApiException(409, 'Эта игра уже запущена или завершена. Обновите страницу.');
            }
            $opening = $data['first_pairs'] ?? null;
            if (!is_array($opening) || !array_is_list($opening) || count($opening) !== (int) $event['field_count']) {
                Validation::fail('first_pairs', 'Выберите первую пару для каждого поля.');
            }
            $teamIds = array_map('intval', array_column($this->db->all('SELECT id FROM play_teams WHERE event_id = ? ORDER BY position', [$id]), 'id'));
            $used = [];
            $pairs = [];
            foreach ($opening as $pair) {
                if (!is_array($pair)) {
                    Validation::fail('first_pairs', 'Некорректная первая пара.');
                }
                $home = Validation::integer($pair, 'home_team_id', 1);
                $away = Validation::integer($pair, 'away_team_id', 1);
                if ($home === $away || !in_array($home, $teamIds, true) || !in_array($away, $teamIds, true) || in_array($home, $used, true) || in_array($away, $used, true)) {
                    Validation::fail('first_pairs', 'Выберите разные команды этой игры. Команда не может играть на двух полях одновременно.');
                }
                array_push($used, $home, $away);
                $pairs[] = ['home_team_id' => $home, 'away_team_id' => $away];
            }
            $allPairs = RoundRobin::pairs($teamIds, $pairs);
            $this->createRound($id, 1, $allPairs);
            $this->db->run("UPDATE play_events SET status = 'active', current_round = 1 WHERE id = ?", [$id]);
            foreach ($pairs as $i => $pair) {
                $this->db->run("UPDATE play_matches SET status = 'playing', field_no = ?, sequence_no = ?, started_at = ? WHERE event_id = ? AND round_no = 1 AND template_order = ?", [$i + 1, $i + 1, gmdate('Y-m-d H:i:s'), $id, $i + 1]);
            }
        });
        return $this->detail($id);
    }

    public function result(int $id, int $matchId, array $data, array $actor): array
    {
        $this->mutate($id, $actor, function (array $event) use ($id, $matchId, $data, $actor): void {
            if ($event['status'] !== 'active') {
                throw new ApiException(409, 'Результаты можно вводить только в активной игре.');
            }
            $match = $this->db->one('SELECT * FROM play_matches WHERE id = ? AND event_id = ?', [$matchId, $id]);
            if (!$match) {
                throw new ApiException(404, 'Матч не найден.');
            }
            if ($match['status'] !== 'playing') {
                throw new ApiException(409, 'Матч уже завершен или еще не начат. Обновите страницу.');
            }
            $result = $data['result'] ?? null;
            if (!in_array($result, ['home', 'draw', 'away'], true)) {
                Validation::fail('result', 'Выберите победителя или ничью.');
            }
            $continuing = (int) ($result === 'away' ? $match['away_team_id'] : $match['home_team_id']);
            $this->db->run("UPDATE play_matches SET result = ?, continuing_team_id = ?, status = 'finished', finished_at = ?, saved_by_id = ?, saved_by_name = ? WHERE id = ?", [$result, $continuing, gmdate('Y-m-d H:i:s'), $actor['id'], $actor['name'], $matchId]);
            $remaining = (int) $this->db->one("SELECT COUNT(*) AS n FROM play_matches WHERE event_id = ? AND round_no = ? AND status <> 'finished'", [$id, $event['current_round']])['n'];
            if ($remaining === 0) {
                $this->db->run('UPDATE play_matches SET is_counted = 1 WHERE event_id = ? AND round_no = ?', [$id, $event['current_round']]);
                $template = $event['schedule_json'] === null ? array_map(static fn (array $row): array => ['home_team_id' => (int) $row['home_team_id'], 'away_team_id' => (int) $row['away_team_id']], $this->db->all('SELECT home_team_id, away_team_id FROM play_matches WHERE event_id = ? AND round_no = 1 ORDER BY sequence_no', [$id])) : json_decode($event['schedule_json'], true, 512, JSON_THROW_ON_ERROR);
                $round = (int) $event['current_round'] + 1;
                $this->db->run('UPDATE play_events SET completed_rounds = completed_rounds + 1, current_round = ?, schedule_json = ? WHERE id = ?', [$round, json_encode($template, JSON_THROW_ON_ERROR), $id]);
                $this->createRound($id, $round, $template);
                $event['current_round'] = $round;
                $event['schedule_json'] = json_encode($template, JSON_THROW_ON_ERROR);
                $this->fillFields($event);
            } else {
                $this->fillFields($event, (int) $event['current_round'] === 1 ? $continuing : null, (int) $match['field_no']);
            }
        });
        return $this->detail($id);
    }

    public function finish(int $id, array $actor): array
    {
        $this->mutate($id, $actor, function (array $event) use ($id): void {
            if ($event['status'] === 'finished') {
                throw new ApiException(409, 'Игра уже завершена.');
            }
            $this->db->run("UPDATE play_matches SET status = 'cancelled' WHERE event_id = ? AND status IN ('queued', 'playing')", [$id]);
            $this->db->run("UPDATE play_events SET status = 'finished', finished_at = ? WHERE id = ?", [gmdate('Y-m-d H:i:s'), $id]);
        });
        return $this->detail($id);
    }

    public function resume(int $id, array $actor): array
    {
        Users::admin($actor);
        $this->mutate($id, $actor, function (array $event) use ($id): void {
            if ($event['status'] !== 'finished') {
                throw new ApiException(409, 'Возобновить можно только завершенное мероприятие.');
            }
            // An event finished before its first start still needs opening pairs.
            $status = (int) $event['current_round'] === 0 ? 'planned' : 'active';
            $this->db->run('UPDATE play_events SET status = ?, finished_at = NULL WHERE id = ?', [$status, $id]);
            if ($status === 'active') {
                // Preserve already played matches, assigned fields, sequence and notes.
                $this->db->run("UPDATE play_matches SET status = CASE WHEN started_at IS NULL THEN 'queued' ELSE 'playing' END WHERE event_id = ? AND round_no = ? AND status = 'cancelled'", [$id, $event['current_round']]);
                $event['status'] = 'active';
                $this->fillFields($event);
            }
        });
        return $this->detail($id);
    }

    public function addNote(int $id, int $matchId, array $data, array $actor): array
    {
        if (!in_array($actor['role'], ['admin', 'organizer', 'player'], true)) {
            throw new ApiException(403, 'Добавление пометок недоступно.');
        }
        $this->withEventLock($id, function (array $event) use ($id, $matchId, $data, $actor): void {
            $match = $this->db->one('SELECT * FROM play_matches WHERE id = ? AND event_id = ?', [$matchId, $id]);
            if (!$match) { throw new ApiException(404, 'Матч не найден.'); }
            if (($actor['role'] !== 'admin' && ($event['status'] !== 'active' || $match['status'] !== 'playing')) || $match['started_at'] === null) {
                throw new ApiException(409, 'Пометки можно добавлять только к текущему матчу.');
            }
            $type = $data['type'] ?? null;
            if (!in_array($type, ['foul', 'goal', 'var', 'save'], true)) { Validation::fail('type', 'Выберите тип события: фол, гол, VAR или сейв.'); }
            $time = $data['occurred_time'] ?? null;
            if (!is_string($time) || !preg_match('/\A(?:[01][0-9]|2[0-3]):[0-5][0-9]\z/', $time)) {
                Validation::fail('occurred_time', 'Укажите время в формате ЧЧ:ММ.');
            }
            $side = $data['goal_side'] ?? null;
            if (!in_array($side, ['near', 'far'], true)) {
                Validation::fail('goal_side', 'Выберите ворота: ближние или дальние.');
            }
            $this->db->run('INSERT INTO play_match_notes (match_id, author_id, type, occurred_time, goal_side, created_at) VALUES (?, ?, ?, ?, ?, ?)', [$matchId, $actor['id'], $type, $time, $side, gmdate('Y-m-d H:i:s')]);
            if ($actor['role'] === 'admin') {
                $this->audit($matchId, $actor, 'note_added', null, ['id' => (int) $this->db->connection()->lastInsertId(), 'type' => $type, 'occurred_time' => $time, 'goal_side' => $side]);
            }
        });
        return $this->detail($id);
    }

    public function correctResult(int $id, int $matchId, array $data, array $actor): array
    {
        Users::admin($actor);
        $this->mutate($id, $actor, function () use ($id, $matchId, $data, $actor): void {
            $match = $this->db->one('SELECT * FROM play_matches WHERE id = ? AND event_id = ?', [$matchId, $id]);
            if (!$match) { throw new ApiException(404, 'Матч не найден.'); }
            if ($match['status'] !== 'finished') { throw new ApiException(409, 'Исправлять можно только завершенный матч.'); }
            $result = $data['result'] ?? null;
            if (!in_array($result, ['home', 'draw', 'away'], true)) { Validation::fail('result', 'Выберите победителя или ничью.'); }
            if (isset($data['expected_result']) && $data['expected_result'] !== $match['result']) { throw new ApiException(409, 'Результат уже изменен. Обновите страницу.'); }
            $this->db->run('UPDATE play_matches SET result = ?, continuing_team_id = ?, edited_by_name = ? WHERE id = ?', [$result, $result === 'away' ? $match['away_team_id'] : $match['home_team_id'], $actor['name'], $matchId]);
            $this->audit($matchId, $actor, 'result_changed', ['result' => $match['result']], ['result' => $result]);
        });
        return $this->detail($id);
    }

    public function changeNote(int $id, int $matchId, int $noteId, ?array $data, array $actor): array
    {
        Users::admin($actor);
        $this->mutate($id, $actor, function () use ($id, $matchId, $noteId, $data, $actor): void {
            $note = $this->db->one('SELECT n.* FROM play_match_notes n JOIN play_matches m ON m.id = n.match_id WHERE n.id = ? AND n.match_id = ? AND m.event_id = ?', [$noteId, $matchId, $id]);
            if (!$note) { throw new ApiException(404, 'Пометка не найдена.'); }
            if ($data === null) {
                $this->db->run('DELETE FROM play_match_notes WHERE id = ?', [$noteId]);
                $this->audit($matchId, $actor, 'note_deleted', $note, null);
            } else {
                $type = $data['type'] ?? null;
                $time = $data['occurred_time'] ?? null;
                $side = $data['goal_side'] ?? null;
                if (!in_array($type, ['foul', 'goal', 'var', 'save'], true)) { Validation::fail('type', 'Выберите тип события.'); }
                if (!is_string($time) || !preg_match('/\A(?:[01][0-9]|2[0-3]):[0-5][0-9]\z/', $time)) { Validation::fail('occurred_time', 'Укажите время ЧЧ:ММ.'); }
                if (!in_array($side, ['near', 'far'], true)) { Validation::fail('goal_side', 'Выберите ворота.'); }
                $this->db->run('UPDATE play_match_notes SET type = ?, occurred_time = ?, goal_side = ? WHERE id = ?', [$type, $time, $side, $noteId]);
                $this->audit($matchId, $actor, 'note_changed', $note, ['id' => $noteId, 'type' => $type, 'occurred_time' => $time, 'goal_side' => $side]);
            }
        });
        return $this->detail($id);
    }

    public function dispute(int $id, int $matchId, array $data, array $actor): void
    {
        $reason = Validation::text($data, 'reason', true, 2000);
        $this->db->transaction(function () use ($id, $matchId, $reason, $actor): void {
            $this->db->run('UPDATE play_events SET version = version + 1 WHERE id = ? AND deleted_at IS NULL', [$id]);
            $this->row($id);
            $match = $this->db->one('SELECT status FROM play_matches WHERE id = ? AND event_id = ?', [$matchId, $id]);
            if (!$match) { throw new ApiException(404, 'Матч не найден.'); }
            if ($match['status'] !== 'finished') { throw new ApiException(409, 'Оспорить можно только завершенный матч.'); }
            if ($this->db->one('SELECT id FROM match_disputes WHERE match_id = ? AND reporter_id = ?', [$matchId, $actor['id']])) { throw new ApiException(409, 'Вы уже оспорили этот матч.'); }
            $this->db->run('INSERT INTO match_disputes (match_id, reporter_id, reporter_name, reason, created_at) VALUES (?, ?, ?, ?, ?)', [$matchId, $actor['id'], $actor['name'], $reason, gmdate('Y-m-d H:i:s')]);
        });
    }

    public function disputes(int $page, array $actor): array
    {
        Users::admin($actor);
        $page = max(1, min(1000000, $page));
        $offset = ($page - 1) * 20;
        $total = (int) $this->db->one('SELECT COUNT(*) AS n FROM match_disputes')['n'];
        $rows = $this->db->all("SELECT d.*, m.event_id, m.round_no, m.result, m.saved_by_name, e.name AS event_name, e.deleted_at AS event_deleted_at, h.name AS home_name, a.name AS away_name FROM match_disputes d JOIN play_matches m ON m.id = d.match_id JOIN play_events e ON e.id = m.event_id JOIN play_teams h ON h.id = m.home_team_id JOIN play_teams a ON a.id = m.away_team_id ORDER BY CASE WHEN d.status = 'open' THEN 0 ELSE 1 END, d.id DESC LIMIT 20 OFFSET {$offset}");
        return ['data' => $rows, 'current_page' => $page, 'last_page' => max(1, (int) ceil($total / 20)), 'total' => $total];
    }

    public function reviewDispute(int $disputeId, array $data, array $actor): void
    {
        Users::admin($actor);
        $status = $data['status'] ?? null;
        if (!in_array($status, ['resolved', 'dismissed'], true)) { Validation::fail('status', 'Выберите решение по обращению.'); }
        $resolution = Validation::text($data, 'resolution', false, 2000);
        if (!$this->db->one('SELECT id FROM match_disputes WHERE id = ?', [$disputeId])) { throw new ApiException(404, 'Обращение не найдено.'); }
        if ($this->db->run("UPDATE match_disputes SET status = ?, resolution = ?, reviewed_by_name = ?, reviewed_at = ? WHERE id = ? AND status = 'open'", [$status, $resolution, $actor['name'], gmdate('Y-m-d H:i:s'), $disputeId])->rowCount() === 0) { throw new ApiException(409, 'Обращение уже рассмотрено.'); }
    }

    private function audit(int $matchId, array $actor, string $action, ?array $before, ?array $after): void
    {
        $this->db->run('INSERT INTO match_audit (match_id, actor_id, actor_name, action, before_json, after_json, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)', [$matchId, $actor['id'], $actor['name'], $action, $before === null ? null : json_encode($before, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), $after === null ? null : json_encode($after, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), gmdate('Y-m-d H:i:s')]);
    }

    public function summary(int $id): array
    {
        return $this->db->transaction(function () use ($id): array {
            $event = $this->detail($id);
            if ($event['status'] !== 'finished') {
                throw new ApiException(409, 'Итоги можно сформировать только для завершенной игры.');
            }
            $standings = array_map(static fn (array $row): array => [
                'name' => $row['team']['name'], 'position' => $row['team']['position'],
                'played' => $row['played'], 'wins' => $row['wins'], 'draws' => $row['draws'],
                'losses' => $row['losses'], 'points' => $row['points'],
            ], $event['standings']);
            usort($standings, static fn (array $a, array $b): int => $b['points'] <=> $a['points'] ?: $a['position'] <=> $b['position']);
            $notes = $this->db->all('SELECT m.round_no, m.field_no, h.name AS home_name, a.name AS away_name, m.is_counted, n.occurred_time, n.type, n.goal_side FROM play_match_notes n JOIN play_matches m ON m.id = n.match_id JOIN play_teams h ON h.id = m.home_team_id JOIN play_teams a ON a.id = m.away_team_id WHERE m.event_id = ? ORDER BY m.round_no, m.sequence_no, n.occurred_time, n.id', [$id]);
            foreach ($notes as &$note) {
                $note['round_no'] = (int) $note['round_no'];
                $note['field_no'] = (int) $note['field_no'];
                $note['is_counted'] = (bool) $note['is_counted'];
            }
            unset($note);
            return ['id' => $event['id'], 'name' => $event['name'], 'starts_at' => $event['starts_at'], 'completed_rounds' => $event['completed_rounds'], 'standings' => $standings, 'notes' => $notes];
        });
    }

    public function detail(int $id, int $historyPage = 1): array
    {
        $row = $this->row($id);
        $event = $this->formatEvent($row);
        $teams = $this->db->all('SELECT * FROM play_teams WHERE event_id = ? ORDER BY position', [$id]);
        $byId = [];
        foreach ($teams as &$team) {
            $team['id'] = (int) $team['id'];
            $team['position'] = (int) $team['position'];
            $team['event_id'] = (int) $team['event_id'];
            $team['players'] = json_decode($team['players_json'], true, 512, JSON_THROW_ON_ERROR);
            unset($team['players_json']);
            $byId[$team['id']] = $team;
        }
        unset($team);
        $notesByMatch = [];
        foreach ($this->db->all('SELECT n.* FROM play_match_notes n JOIN play_matches m ON m.id = n.match_id WHERE m.event_id = ? ORDER BY n.id', [$id]) as $note) {
            foreach (['id', 'match_id', 'author_id'] as $key) { $note[$key] = (int) $note[$key]; }
            unset($note['created_at']);
            $notesByMatch[$note['match_id']][] = $note;
        }
        $presentMatch = static function (array $match) use ($byId, $notesByMatch): array {
            foreach (['id', 'event_id', 'round_no', 'template_order', 'sequence_no', 'field_no', 'home_team_id', 'away_team_id', 'home_score', 'away_score', 'continuing_team_id'] as $field) {
                $match[$field] = $match[$field] === null ? null : (int) $match[$field];
            }
            $match['is_counted'] = (bool) $match['is_counted'];
            $match['notes'] = $notesByMatch[$match['id']] ?? [];
            unset($match['home_score'], $match['away_score']);
            $match['home_team'] = $byId[$match['home_team_id']];
            $match['away_team'] = $byId[$match['away_team_id']];
            return $match;
        };
        $event['teams'] = $teams;
        $event['matches'] = array_map($presentMatch, $this->db->all('SELECT * FROM play_matches WHERE event_id = ? AND round_no = ? ORDER BY CASE WHEN sequence_no IS NULL THEN 1 ELSE 0 END, sequence_no, template_order', [$id, $event['current_round']]));
        $historyPage = max(1, min(1000000, $historyPage));
        $total = (int) $this->db->one("SELECT COUNT(*) AS n FROM play_matches WHERE event_id = ? AND status = 'finished'", [$id])['n'];
        $offset = ($historyPage - 1) * 20;
        $event['history'] = ['data' => array_map($presentMatch, $this->db->all("SELECT * FROM play_matches WHERE event_id = ? AND status = 'finished' ORDER BY round_no DESC, sequence_no DESC LIMIT 20 OFFSET {$offset}", [$id])), 'current_page' => $historyPage, 'last_page' => max(1, (int) ceil($total / 20)), 'total' => $total];
        $event['schedule'] = $row['schedule_json'] === null ? [] : array_map(static fn (array $pair): array => ['home_team' => $byId[$pair['home_team_id']], 'away_team' => $byId[$pair['away_team_id']]], json_decode($row['schedule_json'], true, 512, JSON_THROW_ON_ERROR));
        $standingsFilter = $event['status'] === 'active' ? "status = 'finished'" : 'is_counted = 1';
        $stats = $this->db->all("SELECT team_id, COUNT(*) AS played, SUM(won) AS wins, SUM(drawn) AS draws, SUM(lost) AS losses FROM (SELECT home_team_id AS team_id, CASE WHEN result = 'home' THEN 1 ELSE 0 END AS won, CASE WHEN result = 'draw' THEN 1 ELSE 0 END AS drawn, CASE WHEN result = 'away' THEN 1 ELSE 0 END AS lost FROM play_matches WHERE event_id = ? AND {$standingsFilter} UNION ALL SELECT away_team_id AS team_id, CASE WHEN result = 'away' THEN 1 ELSE 0 END AS won, CASE WHEN result = 'draw' THEN 1 ELSE 0 END AS drawn, CASE WHEN result = 'home' THEN 1 ELSE 0 END AS lost FROM play_matches WHERE event_id = ? AND {$standingsFilter}) counted_matches GROUP BY team_id", [$id, $id]);
        $indexed = array_column($stats, null, 'team_id');
        $event['standings'] = array_map(static function (array $team) use ($indexed): array {
            $result = ['team' => $team];
            foreach (['played', 'wins', 'draws', 'losses'] as $field) {
                $result[$field] = (int) ($indexed[$team['id']][$field] ?? 0);
            }
            $result['points'] = $result['wins'] * 3 + $result['draws'];
            return $result;
        }, $teams);
        return $event;
    }

    private function fillFields(array $event, ?int $preferred = null, ?int $preferredField = null): void
    {
        $id = (int) $event['id'];
        $round = (int) $event['current_round'];
        $active = $this->db->all("SELECT * FROM play_matches WHERE event_id = ? AND round_no = ? AND status = 'playing'", [$id, $round]);
        $busy = [];
        $occupied = [];
        foreach ($active as $match) {
            array_push($busy, (int) $match['home_team_id'], (int) $match['away_team_id']);
            $occupied[] = (int) $match['field_no'];
        }
        $fields = array_values(array_diff(range(1, (int) $event['field_count']), $occupied));
        if ($preferredField !== null && in_array($preferredField, $fields, true)) {
            $fields = [$preferredField, ...array_values(array_diff($fields, [$preferredField]))];
        }
        $queued = $this->db->all("SELECT * FROM play_matches WHERE event_id = ? AND round_no = ? AND status = 'queued' ORDER BY template_order", [$id, $round]);
        $sequence = (int) ($this->db->one('SELECT MAX(sequence_no) AS n FROM play_matches WHERE event_id = ? AND round_no = ?', [$id, $round])['n'] ?? 0);
        foreach ($fields as $field) {
            $next = RoundRobin::next($queued, $busy, $preferred);
            if ($next === null) {
                break;
            }
            $this->db->run("UPDATE play_matches SET status = 'playing', home_team_id = ?, away_team_id = ?, field_no = ?, sequence_no = ?, started_at = ? WHERE id = ?", [$next['home_team_id'], $next['away_team_id'], $field, ++$sequence, gmdate('Y-m-d H:i:s'), $next['id']]);
            array_push($busy, (int) $next['home_team_id'], (int) $next['away_team_id']);
            $queued = array_values(array_filter($queued, static fn (array $row): bool => $row['id'] !== $next['id']));
        }
    }

    private function createRound(int $id, int $round, array $pairs): void
    {
        foreach ($pairs as $i => $pair) {
            $this->db->run('INSERT INTO play_matches (event_id, round_no, template_order, pair_key, home_team_id, away_team_id) VALUES (?, ?, ?, ?, ?, ?)', [$id, $round, $i + 1, RoundRobin::pairKey($pair['home_team_id'], $pair['away_team_id']), $pair['home_team_id'], $pair['away_team_id']]);
        }
    }

    private function mutate(int $id, array $actor, callable $callback): void
    {
        Football::organizer($actor);
        $this->withEventLock($id, $callback);
    }

    private function withEventLock(int $id, callable $callback): void
    {
        $this->db->transaction(function () use ($id, $callback): void {
            // Write before reading serializes changes on this event in both MySQL and SQLite.
            if ($this->db->run('UPDATE play_events SET version = version + 1 WHERE id = ? AND deleted_at IS NULL', [$id])->rowCount() === 0) {
                throw new ApiException(404, 'Игра не найдена.');
            }
            $event = $this->row($id);
            $callback($event);
        });
    }

    private function row(int $id): array
    {
        return $this->db->one('SELECT * FROM play_events WHERE id = ? AND deleted_at IS NULL', [$id]) ?? throw new ApiException(404, 'Игра не найдена.');
    }

    private function formatEvent(array $event): array
    {
        foreach (['id', 'organizer_id', 'team_count', 'field_count', 'current_round', 'completed_rounds', 'version'] as $field) {
            $event[$field] = (int) $event[$field];
        }
        $event['starts_at'] = (new \DateTimeImmutable($event['starts_at'], new \DateTimeZone('UTC')))->format('Y-m-d\TH:i:s\Z');
        unset($event['schedule_json']);
        return $event;
    }
}
