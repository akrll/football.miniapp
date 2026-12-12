<?php
declare(strict_types=1);
namespace App;

final class RoundRobin
{
    public static function pairKey(int $home, int $away): string
    {
        return min($home, $away).':'.max($home, $away);
    }

    /** Every unordered pair occurs exactly once; selected opening pairs come first. */
    public static function pairs(array $teamIds, array $opening): array
    {
        $pairs = [];
        foreach ($opening as $pair) {
            $pairs[self::pairKey($pair['home_team_id'], $pair['away_team_id'])] = $pair;
        }
        foreach ($teamIds as $i => $home) {
            foreach (array_slice($teamIds, $i + 1) as $away) {
                $key = self::pairKey($home, $away);
                $pairs[$key] ??= ['home_team_id' => $home, 'away_team_id' => $away];
            }
        }
        return array_values($pairs);
    }

    /** Prefer the previous winner during the first round, without double-booking teams. */
    public static function next(array $queued, array $busyTeams, ?int $preferred = null): ?array
    {
        $available = array_values(array_filter($queued, static fn (array $match): bool =>
            !in_array((int) $match['home_team_id'], $busyTeams, true) && !in_array((int) $match['away_team_id'], $busyTeams, true)
        ));
        if ($preferred !== null) {
            foreach ($available as $match) {
                if (in_array($preferred, [(int) $match['home_team_id'], (int) $match['away_team_id']], true)) {
                    if ((int) $match['away_team_id'] === $preferred) {
                        [$match['home_team_id'], $match['away_team_id']] = [$match['away_team_id'], $match['home_team_id']];
                    }
                    return $match;
                }
            }
        }
        return $available[0] ?? null;
    }
}
