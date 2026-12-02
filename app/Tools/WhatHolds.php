<?php

namespace App\Tools;

use InvalidArgumentException;

/**
 * Which differences between two players hold however their games are matched. It runs the compare
 * tool on every game, then under each fair match SameSituation offers, and marks a difference as
 * holding only when it points the same way, by at least RATIO, in every read with enough rounds.
 *
 * Why (2026-12-01, docs/tools.md): over Skylake against Vampembrace, effects dispelled swung from twice
 * as many to half as many with the match, while Shadow Word: Pain and Power Infusion held in every
 * match, even at the same rating. A difference that flips belongs to the situation, not the player.
 * Holding is not proof: every read here can share the same blind spot (both played other ratings, a
 * small sample). It narrows what to look for in the games.
 */
final class WhatHolds implements Tool
{
    /** The reads, by what each matches on; null is every game. */
    public const MATCHES = [
        'Every game' => null,
        'Same teammate classes' => ['teammate-classes'],
        'Same opponents' => ['opponent-dps'],
        'Same teammates and opponents' => ['teammate-classes', 'opponent-dps'],
    ];

    /** One side at least this many times the other for a read to count as a difference. */
    public const RATIO = 1.2;

    /** A read with fewer rounds than this on a side doesn't vote. */
    public const MIN_ROUNDS = 10;

    /** Context, not play: shown by the compare tool, never judged here. */
    private const CONTEXT = ['Team MMR, median', 'Item level, median'];

    /** Presses read, the most pressed in the read of every game. */
    private const PRESSES = 20;

    public function __construct(private CompareTool $compare) {}

    public function name(): string
    {
        return 'Which differences hold';
    }

    public function sets(): int
    {
        return 2;
    }

    public function run(GameSet ...$sets): array
    {
        if (count($sets) !== 2) {
            throw new InvalidArgumentException('Which differences hold reads two game sets.');
        }

        $runs = [];
        $values = [];
        foreach (self::MATCHES as $label => $match) {
            $read = $sets;
            if ($match !== null) {
                ['sets' => $read, 'report' => $report] = (new SameSituation($match))->gather(...$sets);
                if ($report['kept'] === 0) {
                    $runs[$label] = ['rounds' => [0, 0], 'votes' => false];

                    continue;
                }
            }
            $r = $this->compare->run(...$read);
            $rounds = [$r['sides'][0]['rounds'], $r['sides'][1]['rounds']];
            $runs[$label] = ['rounds' => $rounds, 'votes' => min($rounds) >= self::MIN_ROUNDS];

            foreach ($r['measures'] as $m) {
                if (! in_array($m['label'], self::CONTEXT, true)) {
                    $values[$m['label']] ??= ['format' => $m['format'], 'by' => []];
                    $values[$m['label']]['by'][$label] = [$m['a'], $m['b']];
                }
            }
            $presses = $match === null ? array_slice($r['presses'], 0, self::PRESSES) : $r['presses'];
            foreach ($presses as $p) {
                $key = 'Presses a free minute: '.$p['spell'];
                if ($match === null || isset($values[$key])) {
                    $values[$key] ??= ['format' => 'dec', 'by' => []];
                    $values[$key]['by'][$label] = [$p['a'], $p['b']];
                }
            }
        }

        $rows = [];
        foreach ($values as $label => $v) {
            $rows[] = ['label' => $label, 'format' => $v['format'], 'by' => $v['by']] + $this->verdict($v['by'], $runs);
        }
        $order = ['holds' => 0, 'flips' => 1, 'unclear' => 2, 'level' => 3, 'thin' => 4];
        usort($rows, fn ($x, $y) => $order[$x['verdict']] <=> $order[$y['verdict']]);

        return ['tool' => $this->name(), 'runs' => $runs, 'rows' => $rows];
    }

    /**
     * holds: the same side is ahead in every read that votes; flips: each side is ahead in some read;
     * level: no read shows a difference; unclear: some show it and some don't; thin: under two reads vote.
     *
     * @return array{verdict: string, ahead: ?int}
     */
    private function verdict(array $by, array $runs): array
    {
        $dirs = [];
        foreach ($by as $label => [$a, $b]) {
            if (! ($runs[$label]['votes'] ?? false) || $a === null || $b === null) {
                continue;
            }
            $dirs[] = match (true) {
                $a == 0 && $b == 0 => 'same',
                $b == 0 || $a / $b >= self::RATIO => 0,
                $a == 0 || $b / $a >= self::RATIO => 1,
                default => 'same',
            };
        }
        $kinds = array_unique($dirs, SORT_REGULAR);

        return match (true) {
            count($dirs) < 2 => ['verdict' => 'thin', 'ahead' => null],
            $kinds === [0] || $kinds === [1] => ['verdict' => 'holds', 'ahead' => $dirs[0]],
            in_array(0, $dirs, true) && in_array(1, $dirs, true) => ['verdict' => 'flips', 'ahead' => null],
            $kinds === ['same'] => ['verdict' => 'level', 'ahead' => null],
            default => ['verdict' => 'unclear', 'ahead' => null],
        };
    }
}
