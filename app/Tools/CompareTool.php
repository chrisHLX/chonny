<?php

namespace App\Tools;

use App\Http\Services\ClassLibraryService;
use App\Models\ArenaRound;
use InvalidArgumentException;

/**
 * Two players of one spec side by side, each from the games picked for them: what they pressed, what
 * they did with it, the gear and PvP talents they ran, and who they played with and against.
 *
 * Rates are per minute free to act (habits.free), as the Classes page reads them, so time spent
 * crowd-controlled doesn't count against anyone. Built 2026-12-01 from a first comparison of two Disc
 * Priests; the four things that run taught are in docs/tools.md and each is handled here:
 *
 * - The sets say what they hold (comps, brackets, ratings, sample size) and cautions name a skew.
 * - One button the log names twice is counted once (SAME_BUTTON).
 * - Defensives are listed by spell, never as one "pressed when needed" share: Fade pressed to dodge
 *   crowd control at full health made one Priest look worse on that share until it was split out.
 *   A count is not a fault (the three questions, match-review.md).
 * - Nothing here says who is better. It shows differences; the reader decides what they mean.
 */
final class CompareTool implements Tool
{
    /**
     * Spells the log names separately that are one button, counted under the button's name. Shadow
     * Mend: spell 1252217 "Flash Heal is upgraded to Shadow Mend", a proc from Shadow Word: Pain
     * damage (1252215). Checked against the spell data 2026-12-01; add a line only with its spell id.
     */
    public const SAME_BUTTON = ['Shadow Mend' => 'Flash Heal'];

    /** Fewer rounds than this on a side and the read says so. */
    public const SMALL = 30;

    /** Team MMR medians this far apart and the read says the two played different opponents. */
    private const MMR_GAP = 150;

    public function name(): string
    {
        return 'Compare two players';
    }

    public function sets(): int
    {
        return 2;
    }

    public function run(GameSet ...$sets): array
    {
        if (count($sets) !== 2) {
            throw new InvalidArgumentException('Compare reads two game sets.');
        }
        $sides = array_map(fn (GameSet $s) => $this->read($s), $sets);

        return [
            'tool' => $this->name(),
            'sides' => array_map(fn ($t) => $t['summary'], $sides),
            'cautions' => $this->cautions($sets, $sides),
            'measures' => $this->measures($sides),
            'presses' => $this->presses($sides),
            'merged' => array_values(array_unique(array_merge($sides[0]['merged'], $sides[1]['merged']))),
            'shares' => [
                'healing' => [$this->share($sides[0]['healing']), $this->share($sides[1]['healing'])],
                'damage' => [$this->share($sides[0]['damage']), $this->share($sides[1]['damage'])],
            ],
            'defensives' => [$this->defensives($sides[0]), $this->defensives($sides[1])],
        ];
    }

    /** Everything one side's rounds add up to. */
    private function read(GameSet $set): array
    {
        $rows = $set->rows();
        $rosters = GameSet::rosters($rows);
        $byId = $rows->keyBy('arena_round_id');

        $t = ['rounds' => 0, 'measured' => 0, 'won' => 0, 'logger' => 0, 'free' => 0.0, 'alive' => 0.0, 'idle' => 0.0,
            'locked' => 0.0, 'kicks' => 0, 'control' => 0, 'dispels' => 0, 'deaths' => 0, 'diedFirst' => 0,
            'casts' => [], 'damage' => [], 'healing' => [], 'def' => [], 'merged' => [],
            'mmr' => [], 'ilvl' => [], 'talents' => [], 'brackets' => [], 'specs' => [], 'with' => [], 'against' => [], 'list' => []];

        // Each round's payload is decoded once per tool instance, however many reads use it.
        $missing = $byId->filter(fn ($row, $id) => ! array_key_exists($id.'|'.$row->guid, $this->facts))->keys();
        foreach ($missing->chunk(500) as $ids) {
            foreach (ArenaRound::whereIn('id', $ids->all())->lazyById(50) as $r) {
                $row = $byId[$r->id];
                $this->facts[$r->id.'|'.$row->guid] = $this->facts($r->payload['analysis'] ?? null, $row->guid, $row->side);
            }
        }

        foreach ($byId as $id => $row) {
            $roster = $rosters[$id] ?? ['with' => [], 'against' => []];
            $with = GameSet::compName($roster['with']);
            $against = GameSet::compName($roster['against']);

            $t['rounds']++;
            $t['won'] += (int) $row->won;
            $t['brackets'][$row->bracket] = ($t['brackets'][$row->bracket] ?? 0) + 1;
            $t['specs'][$row->spec_external_id] = ($t['specs'][$row->spec_external_id] ?? 0) + 1;
            $t['with'][$with] = ($t['with'][$with] ?? 0) + 1;
            $t['against'][$against] = ($t['against'][$against] ?? 0) + 1;
            if ($row->mmr) {
                $t['mmr'][] = (int) $row->mmr;
            }
            if ($row->ilvl) {
                $t['ilvl'][] = (int) $row->ilvl;
            }
            foreach (json_decode((string) $row->pvp_talents, true) ?: [] as $pt) {
                $t['talents'][$pt] = ($t['talents'][$pt] ?? 0) + 1;
            }
            $t['list'][] = ['round' => (int) $id, 'played' => substr((string) $row->played_at, 0, 16), 'bracket' => $row->bracket,
                'won' => $row->won === null ? null : (bool) $row->won, 'mmr' => $row->mmr ? (int) $row->mmr : null, 'with' => $with, 'against' => $against];

            $f = $this->facts[$id.'|'.$row->guid] ?? null;
            if (! $f) {
                continue;
            }
            $t['logger'] += $f['logger'];
            $t['name'] ??= $f['name'];
            $t['diedFirst'] += $f['diedFirst'];
            $t['deaths'] += $f['deaths'];
            if (! $f['measured']) {
                continue;
            }
            $t['measured']++;
            foreach (['free', 'alive', 'idle', 'locked', 'kicks', 'control', 'dispels'] as $k) {
                $t[$k] += $f[$k];
            }
            foreach (['casts', 'damage', 'healing'] as $k) {
                foreach ($f[$k] as $spell => $n) {
                    $t[$k][$spell] = ($t[$k][$spell] ?? 0) + $n;
                }
            }
            array_push($t['def'], ...$f['def']);
            array_push($t['merged'], ...$f['merged']);
        }
        $t['merged'] = array_values(array_unique($t['merged']));
        usort($t['list'], fn ($x, $y) => strcmp($x['played'], $y['played']));

        arsort($t['specs']);
        arsort($t['talents']);
        arsort($t['with']);
        arsort($t['against']);
        $specId = array_key_first($t['specs']);
        $first = $rows->first();
        $t['summary'] = [
            'character' => $t['name'] ?? ($first ? $first->name.'-'.$first->realm.'-'.strtoupper($first->region) : $set->character),
            'specId' => $specId,
            'spec' => $specId ? (GameSet::specNames()[$specId] ?? "spec $specId") : null,
            'rounds' => $t['rounds'],
            'measured' => $t['measured'],
            'recordedByThem' => $t['logger'],
            'from' => $first ? substr((string) $first->played_at, 0, 10) : null,
            'to' => $rows->isNotEmpty() ? substr((string) $rows->last()->played_at, 0, 10) : null,
            'brackets' => $t['brackets'],
            'won' => $t['rounds'] ? $t['won'] / $t['rounds'] : null,
            'mmr' => self::median($t['mmr']),
            'mmrMax' => $t['mmr'] ? max($t['mmr']) : null,
            'ilvl' => self::median($t['ilvl']),
            'pvpTalents' => array_map(fn ($n) => $n / max(1, $t['rounds']), array_slice($t['talents'], 0, 6, true)),
            'playedWith' => array_slice($t['with'], 0, 4, true),
            'playedAgainst' => array_slice($t['against'], 0, 4, true),
            'roundList' => $t['list'],
        ];

        return $t;
    }

    /** @var array<string, array|null> "round id|guid" => what that round says about that player */
    private array $facts = [];

    /** What one round says about one player: null when it was never measured. */
    private function facts(?array $a, string $g, string $side): ?array
    {
        if (! $a) {
            return null;
        }
        $p = collect($a['players'] ?? [])->firstWhere('guid', $g);
        $deaths = $a['deaths'] ?? [];
        $f = ['logger' => ! empty($p['logger']) ? 1 : 0, 'name' => $p['name'] ?? null, 'measured' => false,
            'diedFirst' => ($deaths[0]['who'] ?? null) === $g ? 1 : 0, 'deaths' => collect($deaths)->where('who', $g)->count()];

        $h = $a['habits'][$g] ?? null;
        $b = $a['breakdown'][$g] ?? null;
        if (! $h || ! $b) {
            return $f;
        }
        $f += ['measured' => true, 'free' => (float) ($h['free'] ?? 0), 'alive' => (float) ($b['alive'] ?? 0), 'idle' => (float) ($b['idle'] ?? 0),
            'locked' => (float) ($a['lockout'][$g] ?? 0), 'kicks' => (int) ($h['kicks'] ?? 0), 'control' => (int) ($h['control'] ?? 0),
            'casts' => [], 'damage' => [], 'healing' => [], 'merged' => [], 'def' => [], 'dispels' => 0];
        $f['measured'] = true;
        foreach ($h['casts'] ?? [] as $spell => $n) {
            if (isset(self::SAME_BUTTON[$spell])) {
                $f['merged'][] = $spell;
                $spell = self::SAME_BUTTON[$spell];
            }
            $f['casts'][$spell] = ($f['casts'][$spell] ?? 0) + $n;
        }
        foreach (['damage' => 'damage', 'healing' => 'healing', 'absorbs' => 'healing'] as $kind => $into) {
            foreach ($b[$kind] ?? [] as $x) {
                $f[$into][$x['spell']] = ($f[$into][$x['spell']] ?? 0) + (float) $x['amount'];
            }
        }
        foreach ($a['defensives'][$side]['rows'] ?? [] as $d) {
            if (($d['who'] ?? null) === $g) {
                $f['def'][] = array_intersect_key($d, array_flip(['spell', 'hp', 'needed', 'outside']));
            }
        }
        foreach ($a['dispels'] ?? [] as $d) {
            $f['dispels'] += ($d['by'] ?? null) === $g ? 1 : 0;
        }

        return $f;
    }

    /** @return list<string> what could skew this read, in plain words */
    private function cautions(array $sets, array $sides): array
    {
        [$a, $b] = [$sides[0]['summary'], $sides[1]['summary']];
        $out = [];
        if ($a['specId'] && $b['specId'] && $a['specId'] !== $b['specId']) {
            $out[] = "They played different specs ({$a['spec']} and {$b['spec']}), so most of these numbers can't be set side by side.";
        }
        foreach ([$a, $b] as $i => $s) {
            if ($s['rounds'] === 0) {
                $out[] = "No rounds found for {$s['character']} with these filters.";
            } elseif ($s['rounds'] < self::SMALL) {
                $out[] = "{$s['character']} has {$s['rounds']} rounds. That's a small sample: one comp or one bad night moves every number.";
            }
            if (! $sets[$i]->bracket && count($s['brackets']) > 1) {
                $out[] = "{$s['character']}'s rounds mix brackets (".implode(', ', array_keys($s['brackets'])).'). Pick one bracket.';
            }
        }
        $top = fn ($s) => $s['rounds'] ? [array_key_first($s['playedWith']), reset($s['playedWith']) / $s['rounds']] : [null, 0];
        [$ca, $pa] = $top($a);
        [$cb, $pb] = $top($b);
        if ($ca && $cb && $ca !== $cb && max($pa, $pb) >= 0.5) {
            $out[] = "{$a['character']} mostly played with {$ca} (".round($pa * 100)."% of rounds), {$b['character']} with {$cb} (".round($pb * 100).'%). Purges, kills and damage depend on the comp as much as the player, so compare with the same teammates where you can.';
        }
        if ($a['mmr'] && $b['mmr'] && abs($a['mmr'] - $b['mmr']) >= self::MMR_GAP) {
            $out[] = "{$a['character']} played at a median {$a['mmr']} team MMR and {$b['character']} at {$b['mmr']}, so they met different opponents.";
        }

        return $out;
    }

    /** @return list<array{label: string, a: ?float, b: ?float, format: string}> */
    private function measures(array $sides): array
    {
        $perFree = fn ($t, $v) => $t['free'] >= 60 ? $v / ($t['free'] / 60) : null;
        $ofAlive = fn ($t, $v) => $t['alive'] >= 60 ? $v / $t['alive'] : null;
        $perRound = fn ($t, $v) => $t['rounds'] ? $v / $t['rounds'] : null;
        $rows = [
            ['Won', fn ($t) => $t['summary']['won'], 'pct'],
            ['Team MMR, median', fn ($t) => $t['summary']['mmr'], 'int'],
            ['Item level, median', fn ($t) => $t['summary']['ilvl'], 'int'],
            ['Healing and absorbs a free minute', fn ($t) => $perFree($t, array_sum($t['healing'])), 'big'],
            ['Damage a free minute', fn ($t) => $perFree($t, array_sum($t['damage'])), 'big'],
            ['Time not pressing', fn ($t) => $ofAlive($t, $t['idle']), 'pct'],
            ['Time crowd-controlled', fn ($t) => $ofAlive($t, $t['locked']), 'pct'],
            ['Kicks a free minute', fn ($t) => $perFree($t, $t['kicks']), 'dec'],
            ['Crowd control and kicks landed a free minute', fn ($t) => $perFree($t, $t['control']), 'dec'],
            ['Effects dispelled or purged a free minute', fn ($t) => $perFree($t, $t['dispels']), 'dec'],
            ['Deaths a round', fn ($t) => $perRound($t, $t['deaths']), 'dec'],
            ['Died first', fn ($t) => $perRound($t, $t['diedFirst']), 'pct'],
        ];

        return array_map(fn ($r) => ['label' => $r[0], 'a' => $r[1]($sides[0]), 'b' => $r[1]($sides[1]), 'format' => $r[2]], $rows);
    }

    /** @return list<array{spell: string, a: float, b: float}> presses a free minute, the most pressed first */
    private function presses(array $sides): array
    {
        $minutes = [$sides[0]['free'] / 60, $sides[1]['free'] / 60];
        $rate = fn ($i, $spell) => $minutes[$i] > 0 ? ($sides[$i]['casts'][$spell] ?? 0) / $minutes[$i] : 0.0;
        $out = [];
        foreach (array_unique(array_merge(array_keys($sides[0]['casts']), array_keys($sides[1]['casts']))) as $spell) {
            [$a, $b] = [$rate(0, $spell), $rate(1, $spell)];
            if ($a > ClassLibraryService::FASTEST_PRESS || $b > ClassLibraryService::FASTEST_PRESS) {
                continue;
            }
            $out[] = ['spell' => (string) $spell, 'a' => $a, 'b' => $b];
        }
        usort($out, fn ($x, $y) => ($y['a'] + $y['b']) <=> ($x['a'] + $x['b']));

        return $out;
    }

    /** @return array<string, float> each spell's share of the total, the largest eight */
    private function share(array $amounts): array
    {
        $total = array_sum($amounts) ?: 1;
        arsort($amounts);

        return array_map(fn ($v) => $v / $total, array_slice($amounts, 0, 8, true));
    }

    /** @return list<array{spell: string, perRound: float, pressed: int, needed: int, health: ?float}> */
    private function defensives(array $t): array
    {
        return collect($t['def'])->groupBy('spell')
            ->map(fn ($rows, $spell) => [
                'spell' => (string) $spell,
                'perRound' => $rows->count() / max(1, $t['rounds']),
                'pressed' => $rows->count(),
                'needed' => $rows->where('needed', true)->count(),
                'health' => self::median($rows->pluck('hp')->filter(fn ($v) => is_numeric($v))->all()),
            ])
            ->sortByDesc('pressed')->values()->all();
    }

    /** A value as the measures show it. */
    public static function format(?float $v, string $format): string
    {
        return match (true) {
            $v === null => '-',
            $format === 'pct' => round($v * 100).'%',
            $format === 'int' => (string) round($v),
            $format === 'big' => $v >= 1e6 ? round($v / 1e6, 2).'M' : round($v / 1e3).'k',
            default => number_format($v, 2),
        };
    }

    private static function median(array $values): ?float
    {
        $v = array_values(array_filter($values, fn ($x) => $x !== null));
        if (! $v) {
            return null;
        }
        sort($v);
        $n = count($v);

        return $n % 2 ? (float) $v[intdiv($n, 2)] : ($v[$n / 2 - 1] + $v[$n / 2]) / 2;
    }
}
