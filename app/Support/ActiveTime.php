<?php

namespace App\Support;

use App\Http\Services\RoundAnalysisService;

/**
 * A player's time in a round, read off the stored analysis: how long they were in it, and how much
 * of it they spent pressing nothing while free to act. One reading for every page and the norms.
 *
 * Why it exists (2026-12-16). The first reading (RoundAnalysisService::idle(), version 5) timed every
 * cast at its end and took one global off each gap over 2.5s. Two things went wrong with it:
 *  - A cast's cast time and a channel's length counted as idle: a Disc Priest's Penance, Mind Blast
 *    and Ultimate Penitence all left "gaps". Skylake read 26% idle in a 0-6 shuffle where the log said
 *    14.3%, the same as the other healer in the lobby (14.7%).
 *  - A Solo Shuffle round ends at its first death, but WoW's log (and so `alive`) runs ~35s past it.
 *    Every share of a shuffle round's time (idle, damage a second, free) was diluted by that tail.
 *
 * Busy time is now each cast's own: its cast time before it and a global after it, or its channel
 * (data/cast-times.json, measured from the archive by wow:cast-times), plus time locked out. Idle is
 * every stretch of nothing over MIN_GAP, from the player's first press to the end of their round.
 *
 * It works from what a stored round already holds (the timeline's casts and control, the deaths), so
 * correcting stored rounds needs no re-measure, and so no measure version bump: a bump makes every
 * player's desktop app send all its kept logs again, which is the load that kept timing out jobs.
 */
final class ActiveTime
{
    /** A stretch of nothing shorter than this is reaction time, not idling. */
    public const MIN_GAP = 1.0;

    /** One global cooldown after an instant. */
    public const GCD = 1.5;

    /** Written into the analysis once a round's breakdown has been read this way. */
    public const MARK = 'activeTime';

    private static ?array $table = null;

    /** Seconds each spell keeps its caster busy: ['Penance' => ['channel' => 1.76], ...]. */
    public static function table(): array
    {
        if (self::$table === null) {
            $path = base_path('data/cast-times.json');
            self::$table = is_file($path) ? (json_decode((string) file_get_contents($path), true)['spells'] ?? []) : [];
        }

        return self::$table;
    }

    /** When the round ended for everyone in it: the first death in a Solo Shuffle, else never. */
    public static function roundEnd(array $analysis, ?string $bracket): float
    {
        if ($bracket === null || ! str_contains(strtolower($bracket), 'shuffle')) {
            return INF;
        }
        $deaths = array_column($analysis['deaths'] ?? [], 't');

        return $deaths ? (float) min($deaths) : INF;
    }

    /**
     * One player's round.
     *
     * @return array{alive: float, idle: float, free: float, gaps: list<array{0: float, 1: float}>}
     */
    public static function of(array $analysis, string $guid, float $alive, float $roundEnd = INF): array
    {
        $end = max(1.0, min($alive, $roundEnd));
        $table = self::table();

        $busy = [];
        $first = null;
        foreach ($analysis['timeline']['casts'][$guid] ?? [] as $c) {
            $t = (float) $c[0];
            if ($t > $end) {
                continue;
            }
            $spell = $table[$c[1] ?? ''] ?? [];
            $from = $t - (float) ($spell['cast'] ?? 0);
            $to = $t + max(self::GCD - (float) ($spell['cast'] ?? 0), (float) ($spell['channel'] ?? 0));
            $busy[] = [$from, $to];
            $first = $first === null ? $from : min($first, $from);
        }
        $locked = [];
        foreach ($analysis['timeline']['control'] ?? [] as $c) {
            if (($c[0] ?? null) === $guid && in_array($c[3] ?? null, RoundAnalysisService::LOCKOUT, true)) {
                $locked[] = [(float) $c[4], (float) $c[5]];
            }
        }
        $locked = self::union($locked);
        $lockedTime = 0.0;
        foreach ($locked as [$f, $t]) {
            $lockedTime += max(0.0, min($t, $end) - max($f, 0.0));
        }

        $gaps = [];
        if ($first !== null) {
            $prev = max(0.0, $first);
            foreach (self::union(array_merge($busy, $locked)) as [$f, $t]) {
                if ($f - $prev > self::MIN_GAP && $prev < $end) {
                    $gaps[] = [round($prev, 2), round(min($f, $end), 2)];
                }
                $prev = max($prev, $t);
            }
            if ($end - $prev > self::MIN_GAP) {
                $gaps[] = [round($prev, 2), round($end, 2)];
            }
        }
        $idle = array_sum(array_map(fn ($g) => max(0.0, $g[1] - $g[0]), $gaps));

        return [
            'alive' => round($end, 1),
            'idle' => round($idle, 1),
            'free' => round(max(0.0, $end - $lockedTime), 1),
            'gaps' => $gaps,
        ];
    }

    /**
     * A round's analysis with every player's `breakdown.alive`, `breakdown.idle` and `habits.free`
     * read this way. Idempotent: the original `alive` is kept beside it (`aliveLogged`) and reused.
     */
    public static function correct(array $analysis, ?string $bracket): array
    {
        if (empty($analysis['breakdown']) || ! isset($analysis['timeline']['casts'])) {
            return $analysis;
        }
        $roundEnd = self::roundEnd($analysis, $bracket);
        foreach ($analysis['breakdown'] as $guid => &$b) {
            $b['aliveLogged'] ??= (float) ($b['alive'] ?? 0);
            $read = self::of($analysis, (string) $guid, (float) $b['aliveLogged'], $roundEnd);
            $b['alive'] = $read['alive'];
            $b['idle'] = $read['idle'];
            if (isset($analysis['habits'][$guid])) {
                $analysis['habits'][$guid]['free'] = $read['free'];
            }
        }
        unset($b);
        $analysis[self::MARK] = 1;

        return $analysis;
    }

    /** @param list<array{0: float, 1: float}> $iv */
    private static function union(array $iv): array
    {
        usort($iv, fn ($a, $b) => $a[0] <=> $b[0]);
        $out = [];
        foreach ($iv as [$f, $t]) {
            if ($out && $f <= $out[count($out) - 1][1]) {
                $out[count($out) - 1][1] = max($out[count($out) - 1][1], $t);
            } else {
                $out[] = [$f, $t];
            }
        }

        return $out;
    }
}
