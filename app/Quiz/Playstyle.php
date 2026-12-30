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

    /** A player's own words: how long, and how many of the ten, so at least half are always counted. */
    public const OWN_LENGTH = 150;

    public const OWN_MOST = 5;

    /** A link, an email or a phone number. The page runs the same pattern, so keep it to what JavaScript also reads. */
    public const CONTACT = '/https?:|www\.|\S@\S+\.|\d[\d ()-]{7,}\d/i';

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
     * @return array<string, list<array{id: string, q: string, play: ?array, options: list<string>}>>
     */
    public static function forPage(string $game): array
    {
        return array_map(
            fn ($role) => array_map(fn ($q) => ['id' => $q['id'], 'q' => $q['q'], 'play' => $q['play'] ?? null, 'options' => array_column($q['options'], 0)], self::questions($game, $role)),
            array_combine($r = array_keys(self::for($game)['roles']), $r),
        );
    }

    /**
     * The answers in question order, each an option number or the player's own words, or null when they
     * aren't one good answer to each question. The page stops all of these itself, so null means a page
     * somebody has changed.
     *
     * @return list<int|string>|null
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
            if (is_string($answers[$i])) {
                $answers[$i] = self::words($answers[$i]);
            }
            if ($answers[$i] === null || (! is_string($answers[$i]) && ! (is_int($answers[$i]) && isset($q['options'][$answers[$i]])))) {
                return null;
            }
        }

        return count(array_filter($answers, 'is_string')) <= self::OWN_MOST ? $answers : null;
    }

    /** A typed answer as one plain line, or null when it's too short, too long, or has a link, an email or a phone number in it. */
    public static function words(string $text): ?string
    {
        if (strlen($text) > self::OWN_LENGTH * 8 || ! mb_check_encoding($text, 'UTF-8')) {
            return null;
        }
        // Control and invisible characters go: they can hide text from a person that an AI still reads.
        $text = preg_replace('/[\p{Cf}\p{Co}\p{Cn}\x{FE00}-\x{FE0F}\x{E0100}-\x{E01EF}]+/u', '', $text);
        $text = trim(preg_replace('/[\p{Cc}\p{Z}]+/u', ' ', $text));
        $length = mb_strlen($text);

        return $length < 3 || $length > self::OWN_LENGTH || preg_match(self::CONTACT, $text) ? null : $text;
    }

    /**
     * What an answer counts for: its option's points, what the player's own words were read as, or null
     * when those couldn't be read. A question with null is left out of everything.
     */
    private static function points(array $q, int|string $answer, ?array $reading): ?array
    {
        if (is_int($answer)) {
            return $q['options'][$answer][1];
        }

        return isset($reading['pick']) ? $q['options'][$reading['pick']][1] : $reading;
    }

    /**
     * Where the answers put the player: each scale from -1 to 1. Nought is what answering at random
     * averages, and an end is every answer leaning that way as hard as these questions allow, so a scale
     * asked about more often is not easier to reach.
     *
     * @param  list<int|string>  $answers
     * @param  array<int, array<string, int>>  $readings
     * @return array<string, float>
     */
    public static function scales(string $game, string $role, array $answers, array $readings = []): array
    {
        $scales = [];
        foreach (self::SCALES as $scale) {
            $sum = $mean = $low = $high = 0.0;
            foreach (self::questions($game, $role) as $i => $q) {
                $points = self::points($q, $answers[$i], $readings[$i] ?? null);
                if ($points === null) {
                    continue;
                }
                $value = $points[$scale] ?? 0;
                $on = array_map(fn ($o) => $o[1][$scale] ?? 0, $q['options']);
                $sum += $value;
                $mean += array_sum($on) / count($on);
                $low += min($value, ...$on);     // their own words can go further than any option does
                $high += max($value, ...$on);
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
     * Where the dot stood on the four styles after each answer, from the middle to where it ended, for the
     * result's replay. The first scale's low end is the left, the second's the top; both out of 100.
     *
     * @param  list<int|string>  $answers
     * @param  array<int, array<string, int>>  $readings
     * @return list<array{x: float, y: float}>
     */
    public static function path(string $game, string $role, array $answers, array $readings, array $final): array
    {
        $sum = ['tempo' => 0.0, 'plan' => 0.0];
        $steps = [$sum];
        foreach (self::questions($game, $role) as $i => $q) {
            $points = self::points($q, $answers[$i], $readings[$i] ?? null);
            if ($points !== null) {
                foreach ($sum as $scale => $_) {
                    $sum[$scale] += ($points[$scale] ?? 0) - array_sum(array_map(fn ($o) => $o[1][$scale] ?? 0, $q['options'])) / count($q['options']);
                }
            }
            $steps[] = $sum;
        }
        // Each step on the ending's own ruler, so the walk arrives exactly where the result says.
        $rule = [];
        foreach ($sum as $scale => $end) {
            $rule[$scale] = abs($end) > 0.01 && $final[$scale] != 0 ? $final[$scale] / $end : 0.06;
        }

        return array_map(fn ($s) => [
            'x' => self::spread($s['tempo'] * $rule['tempo']),
            'y' => self::spread($s['plan'] * $rule['plan']),
        ], $steps);
    }

    /** A scale as a place out of 100. The answers rarely reach an end, so it's spread out to read at a glance. */
    public static function spread(float $value): float
    {
        $value = max(-1, min(1, $value));

        return round(50 + 46 * ($value <=> 0) * sqrt(abs($value)), 1);
    }

    /**
     * The answers that did most to make it this style: what the page shows as the reason for it.
     *
     * @param  list<int|string>  $answers
     * @param  array<int, array<string, int>>  $readings
     * @return list<array{q: string, a: string}>
     */
    public static function because(string $game, string $role, array $answers, array $readings = [], int $limit = 3): array
    {
        $scales = self::scales($game, $role, $answers, $readings);
        $rows = [];
        foreach (self::questions($game, $role) as $i => $q) {
            $points = self::points($q, $answers[$i], $readings[$i] ?? null);
            if ($points === null || $answers[$i] === '') {
                continue;
            }
            $rows[] = [
                'q' => $q['q'],
                'a' => is_int($answers[$i]) ? $q['options'][$answers[$i]][0] : $answers[$i],
                'weight' => ($points['tempo'] ?? 0) * ($scales['tempo'] >= 0 ? 1 : -1) + ($points['plan'] ?? 0) * ($scales['plan'] >= 0 ? 1 : -1),
            ];
        }
        $rows = array_filter($rows, fn ($r) => $r['weight'] > 0);
        usort($rows, fn ($a, $b) => $b['weight'] <=> $a['weight']);

        return array_map(fn ($r) => ['q' => $r['q'], 'a' => $r['a']], array_slice($rows, 0, $limit));
    }

    /**
     * The player's own answers with what each was taken to mean, in the scales' own words.
     *
     * @return array<int, array{q: string, a: string, options: list<string>, pick: ?int, means: list<string>}> by question position
     */
    public static function own(string $game, string $role, array $answers, array $readings = []): array
    {
        $ends = self::for($game)['ends'];
        $own = [];
        foreach (self::questions($game, $role) as $i => $q) {
            if (is_string($answers[$i])) {
                $points = array_filter(self::points($q, $answers[$i], $readings[$i] ?? null) ?? []);
                $own[$i] = [
                    'q' => $q['q'],
                    'a' => $answers[$i],
                    'options' => array_column($q['options'], 0),
                    'pick' => $readings[$i]['pick'] ?? null,
                    'means' => array_values(array_map(fn ($scale) => $ends[$scale][$points[$scale] > 0 ? 1 : 0], array_keys($points))),
                ];
            }
        }

        return $own;
    }
}
