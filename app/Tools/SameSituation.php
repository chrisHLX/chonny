<?php

namespace App\Tools;

use InvalidArgumentException;

/**
 * Two players' games narrowed to the situations both of them played, so a comparison reads like with
 * like. A situation is what has to match (teammates, opponents, or both, by spec or by class). Inside
 * each situation both shared, rounds are paired one to one, closest team MMR first, so each side
 * keeps the same number of rounds of each situation at as near the same rating as the games allow.
 *
 * Why it exists: Skylake against Vampembrace over all their 3v3 rounds showed Vampembrace removing
 * twice the effects; with both beside a Feral it was level (docs/tools.md). Matching by hand found
 * that; this does it for every comparison.
 *
 * The stricter the match, the fewer rounds survive: exact teammate specs kept 14 of 265 and 38 for
 * that pair, and none at all for Skylake against Jmjay. The report says how many were kept from how
 * many, so the reader can loosen it.
 */
final class SameSituation implements Gatherer
{
    /** What can be made to match, and how each is described. */
    public const KEYS = [
        'teammates' => 'the same teammate specs',
        'teammate-classes' => 'the same teammate classes',
        'opponents' => 'the same opponent specs',
        'opponent-classes' => 'the same opponent classes',
        'opponent-dps' => 'the same opponent classes, their healer left out',
    ];

    /**
     * @param  list<string>  $match  keys of KEYS, every one of which must match
     * @param  int|null  $mmrGap  paired rounds at most this far apart in team MMR; a round without a team MMR then pairs with nothing
     */
    public function __construct(private array $match = ['teammate-classes'], private ?int $mmrGap = null)
    {
        if ($match === [] || array_diff($match, array_keys(self::KEYS))) {
            throw new InvalidArgumentException('Match on '.implode(', ', array_keys(self::KEYS)).'.');
        }
    }

    public function name(): string
    {
        return 'Same situation';
    }

    public function gather(GameSet ...$sets): array
    {
        if (count($sets) !== 2) {
            throw new InvalidArgumentException('Same situation gathers two game sets.');
        }
        $rows = [$sets[0]->rows(), $sets[1]->rows()];
        $by = [[], []];
        foreach ([0, 1] as $i) {
            $rosters = GameSet::rosters($rows[$i]);
            foreach ($rows[$i] as $r) {
                $key = $this->situation($rosters[$r->arena_round_id] ?? ['with' => [], 'against' => [], 'againstDps' => []]);
                $by[$i][$key][] = ['round' => (int) $r->arena_round_id, 'mmr' => $r->mmr ? (int) $r->mmr : null, 'played' => substr((string) $r->played_at, 0, 16)];
            }
        }

        $pairs = [];
        $situations = [];
        foreach (array_keys(array_intersect_key($by[0], $by[1])) as $key) {
            foreach ($this->pair($by[0][$key], $by[1][$key]) as [$a, $b]) {
                $pairs[] = ['situation' => (string) $key, 'a' => $a, 'b' => $b];
                $situations[$key] = ($situations[$key] ?? 0) + 1;
            }
        }
        arsort($situations);
        $gaps = array_values(array_filter(array_map(
            fn ($p) => $p['a']['mmr'] !== null && $p['b']['mmr'] !== null ? abs($p['a']['mmr'] - $p['b']['mmr']) : null, $pairs,
        ), fn ($g) => $g !== null));
        sort($gaps);

        return [
            'sets' => [
                $sets[0]->copy(only: array_map(fn ($p) => $p['a']['round'], $pairs)),
                $sets[1]->copy(only: array_map(fn ($p) => $p['b']['round'], $pairs)),
            ],
            'report' => [
                'gatherer' => $this->name(),
                'match' => array_map(fn ($k) => self::KEYS[$k], $this->match),
                'mmrGap' => $this->mmrGap,
                'from' => [$rows[0]->count(), $rows[1]->count()],
                'kept' => count($pairs),
                'situations' => $situations,
                'medianMmrGap' => $gaps ? $gaps[intdiv(count($gaps), 2)] : null,
                'pairs' => $pairs,
            ],
        ];
    }

    /** A round's situation in words: "with Druid + Hunter · against Mage + Warlock". */
    private function situation(array $roster): string
    {
        $classes = fn (array $specs) => implode(' + ', collect($specs)->map(fn ($s) => GameSet::specClasses()[$s] ?? "spec $s")->sort()->values()->all()) ?: 'nobody';
        $parts = [];
        foreach ($this->match as $m) {
            $parts[] = match ($m) {
                'teammates' => 'with '.GameSet::compName($roster['with']),
                'teammate-classes' => 'with '.$classes($roster['with']),
                'opponents' => 'against '.GameSet::compName($roster['against']),
                'opponent-classes' => 'against '.$classes($roster['against']),
                'opponent-dps' => 'against '.$classes($roster['againstDps']).' + any healer',
            };
        }

        return implode(' · ', $parts);
    }

    /**
     * One round from each side per pair, closest team MMR first, each round used once.
     *
     * @return list<array{0: array, 1: array}>
     */
    private function pair(array $x, array $y): array
    {
        $candidates = [];
        foreach ($x as $i => $p) {
            foreach ($y as $j => $q) {
                $gap = $p['mmr'] !== null && $q['mmr'] !== null ? abs($p['mmr'] - $q['mmr']) : null;
                if ($this->mmrGap !== null && ($gap === null || $gap > $this->mmrGap)) {
                    continue;
                }
                $candidates[] = [$gap ?? PHP_INT_MAX, $i, $j];
            }
        }
        sort($candidates);

        $usedX = $usedY = [];
        $out = [];
        foreach ($candidates as [, $i, $j]) {
            if (isset($usedX[$i]) || isset($usedY[$j])) {
                continue;
            }
            $usedX[$i] = $usedY[$j] = true;
            $out[] = [$x[$i], $y[$j]];
        }

        return $out;
    }
}
