<?php

namespace App\Quiz;

/**
 * "How do you play?" for a game MindCollector has no game reviews for yet (2026-12-29): SC2 and League.
 * Ten questions, each a choice with no right answer, from data/playstyle/{game}.json.
 *
 * It took over from the learning platform's diagnostic (DiagnosticQuizRunner) at the same addresses. That
 * added up twelve overlapping traits and asked an AI to name the player from the totals alone. Patience and
 * reactivity were on offer far more often than the rest, so clicking at random came out as one of those two
 * over half the time, and the race or role picked changed nothing. Here the style is worked out from the
 * answers, the same way every time, and the questions change with the race or role.
 *
 * Four scales. Tempo and plan make the style (a two by two); risk and split are shown beside it.
 */
class Playstyle
{
    public const GAMES = ['sc2', 'lol'];

    public const SCALES = ['tempo', 'plan', 'risk', 'split'];

    /** Closer to the middle than this on tempo or plan, and the page says so. */
    public const MIDDLE = 0.15;

    /** @var array<string, array> */
    private static array $loaded = [];

    public static function for(string $game): array
    {
        abort_unless(in_array($game, self::GAMES, true), 404);

        return self::$loaded[$game] ??= json_decode(file_get_contents(base_path("data/playstyle/{$game}.json")), true, flags: JSON_THROW_ON_ERROR);
    }

    /** The questions a race or role is asked, in the order a game runs. @return list<array{id: string, q: string, options: array}> */
    public static function questions(string $game, string $role): array
    {
        return array_values(array_filter(self::for($game)['questions'], fn ($q) => ! isset($q['for']) || in_array($role, $q['for'], true)));
    }

    /**
     * Every role's questions as the page needs them: no scores, which would show what each answer counts for.
     *
     * @return array<string, list<array{id: string, q: string, options: list<string>}>>
     */
    public static function forPage(string $game): array
    {
        return array_map(
            fn ($role) => array_map(fn ($q) => ['id' => $q['id'], 'q' => $q['q'], 'options' => array_column($q['options'], 0)], self::questions($game, $role)),
            array_combine($r = array_keys(self::for($game)['roles']), $r),
        );
    }

    /**
     * The answers as option numbers in question order, or null when they aren't one answer to each question.
     *
     * @return list<int>|null
     */
    public static function clean(string $game, string $role, array $answers): ?array
    {
        if (! isset(self::for($game)['roles'][$role])) {
            return null;
        }
        $questions = self::questions($game, $role);
        $answers = array_values($answers);
        if (count($answers) !== count($questions)) {
            return null;
        }
        foreach ($questions as $i => $q) {
            if (! is_int($answers[$i]) || ! isset($q['options'][$answers[$i]])) {
                return null;
            }
        }

        return $answers;
    }

    /**
     * Where the answers put the player: each scale from -1 to 1. Nought is what answering at random
     * averages, and an end is every answer leaning that way as hard as these questions allow, so a scale
     * asked about more often is not easier to reach.
     *
     * @param  list<int>  $answers
     * @return array<string, float>
     */
    public static function scales(string $game, string $role, array $answers): array
    {
        $scales = [];
        foreach (self::SCALES as $scale) {
            $sum = $mean = $low = $high = 0.0;
            foreach (self::questions($game, $role) as $i => $q) {
                $on = array_map(fn ($o) => $o[1][$scale] ?? 0, $q['options']);
                $sum += $on[$answers[$i]];
                $mean += array_sum($on) / count($on);
                $low += min($on);
                $high += max($on);
            }
            $gap = $sum - $mean;
            $reach = $gap >= 0 ? $high - $mean : $mean - $low;
            $scales[$scale] = $reach > 0 ? round($gap / $reach, 3) : 0.0;
        }

        return $scales;
    }

    /** @param array<string, float> $scales */
    public static function style(array $scales): string
    {
        return ($scales['tempo'] >= 0 ? 'force' : 'wait').'_'.($scales['plan'] >= 0 ? 'read' : 'plan');
    }

    /**
     * The answers that did most to make it this style: what the page shows as the reason for it.
     *
     * @param  list<int>  $answers
     * @return list<array{q: string, a: string}>
     */
    public static function because(string $game, string $role, array $answers, int $limit = 3): array
    {
        $scales = self::scales($game, $role, $answers);
        $rows = [];
        foreach (self::questions($game, $role) as $i => $q) {
            [$text, $points] = $q['options'][$answers[$i]];
            $rows[] = [
                'q' => $q['q'],
                'a' => $text,
                'weight' => ($points['tempo'] ?? 0) * ($scales['tempo'] >= 0 ? 1 : -1) + ($points['plan'] ?? 0) * ($scales['plan'] >= 0 ? 1 : -1),
            ];
        }
        $rows = array_filter($rows, fn ($r) => $r['weight'] > 0);
        usort($rows, fn ($a, $b) => $b['weight'] <=> $a['weight']);

        return array_map(fn ($r) => ['q' => $r['q'], 'a' => $r['a']], array_slice($rows, 0, $limit));
    }
}
