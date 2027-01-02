<?php

namespace App\Http\Services;

use App\Models\Specialization;
use App\Support\DefensiveFit;
use App\Support\DesktopAsset;
use Illuminate\Support\Str;

/**
 * Plays (2026-12-28): the deliberate actions a spec's stronger players take when a chance comes up,
 * and how often you take them. One system behind both the Improve page (every game) and a game
 * card's Improve tab (that game). It replaces "a measure over there, a moment over here": a moment
 * is the evidence for a play.
 *
 * A play is a chance (an enemy finishes a Cyclone on you with Fade ready) and whether it was taken,
 * so it is a decision, not presses per minute. data/plays/{spec}.json lists a spec's plays, most telling
 * first, with what stronger players (a Gladiator season, or 2400 in 3v3) and weaker ones (under 1800)
 * do; the study is docs/learning/population-findings-2026-12-28-players.md. The measures here follow the
 * study's definitions exactly, or the comparison means nothing: change one and work the numbers out again.
 *
 * Read from the stored `timeline` (RoundAnalysisService version 16 on) as kept in RoundSlim, so no round
 * is measured again.
 *
 * Drawn like the card's Summary (Chriso, 28 Dec: "simplify the wording and represent it as visually as we
 * can"): a chance carries icons and a health bar, not a sentence. `cue` is what came at you, `you` your answer,
 * lit when it was pressed. It describes, never blames: stronger players leave most of these chances too.
 */
class PlaysService
{
    /** Chances (or games, for a rate) before a play is judged. */
    public const ENOUGH = 20;

    /** "You" is your latest chances, so practice shows: three years of old games would hide it. */
    private const LATEST = 200;

    /** The same, for a play counted by the minute: its latest rounds. */
    private const LATEST_ROUNDS = 50;

    /** A play is worked on below this share of the stronger players' rate, and ahead above the other. */
    private const BEHIND = 0.88;

    private const AHEAD = 1.1;

    /** Crowd control that stops a player acting. */
    private const LOCKOUT = ['Stun', 'Silence', 'Disorient', 'Incapacitate'];

    /** Crowd control with a cast time, by its diminishing returns. */
    private const CAST_CONTROL = ['Polymorph' => 'Incapacitate', 'Hex' => 'Incapacitate', 'Fear' => 'Disorient', 'Cyclone' => 'Disorient',
        'Sleep Walk' => 'Disorient', 'Seduction' => 'Disorient', 'Mind Control' => 'Disorient'];

    /** The log never shows a Seduction kicked or grounded (0 of 1,061), so it is no chance to do either. */
    private const NEVER_STOPPED = ['Seduction'];

    /** Not played to win, or not an arena team: left out of every rate. */
    private const NOT_RATED = ['Skirmish', 'Rated BG'];

    /** What a missed chance under a cooldown says on the card (Chriso, 2 Jan: the icons alone were "a bit hard to understand"). */
    private const MISSED = ['stunnedAtCooldown' => 'No stun', 'healerInCooldown' => 'No crowd control', 'controlInCooldown' => 'None of yours', 'withCooldown' => 'Not pressed'];

    /** Plays that are crowd control while your cooldown runs: together they are headed "Crowd control during cooldowns" (Chriso's words, 2 Jan). */
    private const CONTROL = ['stunnedAtCooldown', 'healerInCooldown', 'controlInCooldown'];

    /** A round this long with the main cooldown never pressed is worth saying. */
    private const TIME_TO_PRESS = 45;

    /** A defensive pressed this long before you died was an answer to what killed you. */
    private const ANSWERED = 12;

    /** Failed casts that cost a button press and not a cast that was never tried. */
    private const LOST_PRESSES = ['Out of range' => 'Out of range', 'Target not in line of sight' => 'No line of sight', 'Target needs to be in front of you.' => 'Not facing'];

    public function __construct(private SpellIconIndex $icons) {}

    /** @var array<string, ?array> spec => its file */
    private static array $definitions = [];

    public static function definition(string $spec): ?array
    {
        return self::$definitions[$spec] ??= (is_file($f = base_path('data/plays/'.Str::slug($spec).'.json')) ? json_decode(file_get_contents($f), true) : null);
    }

    /**
     * Every spec's plays with their published rates and icons, for the website's own page (/wow/whats-new).
     *
     * @return array<int, array{name: string, icon: ?string, plays: array<int, array<string, mixed>>}>
     */
    public function catalogue(): array
    {
        $files = array_filter(array_map(fn ($f) => json_decode((string) file_get_contents($f), true), glob(base_path('data/plays/*.json')) ?: []));
        $icons = $this->icons->for(array_values(array_unique(array_merge(...array_map(fn ($d) => array_column($d['plays'], 'icon'), array_values($files))))));
        $specs = Specialization::query()->with('gameClass')->get()->keyBy(fn ($s) => $s->name.' '.$s->gameClass?->name);

        return array_values(array_map(fn ($d) => [
            'name' => $d['spec'],
            'icon' => ($specs[$d['spec']] ?? null)?->icon_name ? '/storage/spec-icons/'.$specs[$d['spec']]->icon_name : null,
            'plays' => array_map(fn ($p) => [
                'title' => $p['title'],
                // the app shows the cooldowns beside this line; the website has no room for them
                'how' => $p['how'] === 'Keep it for these.' ? 'Keep it for their big cooldowns.' : $p['how'],
                'unit' => $p['unit'], 'strong' => $p['strong'], 'weaker' => $p['weaker'],
                'icon' => ($icons[$p['icon']] ?? null)?->icon_name ? '/storage/spell-icons/'.$icons[$p['icon']]->icon_name : null,
            ], $d['plays']),
        ], $files));
    }

    /**
     * Your plays for the team in front of you, the ones they give you most chances at first (2026-12-28). What an enemy
     * brings decides which plays come up (three chances a round to kick a Balance Druid's control, 0.2 against a
     * Discipline Priest), while how often stronger players make a play mostly follows the play: so this picks and
     * orders, and quotes each play's own rate. data/plays/shared/enemy-cues.json; docs/plays.md, "Against a team".
     *
     * @param  array<int, string>  $them  the enemy specs
     * @return array<int, array{title: string, how: string, icon: ?string, unit: string, strong: float|int, cues: array<int, array{spell: ?string, icon: ?string, spec: string, color: string}>}>
     */
    public function against(string $spec, array $them, int $most = 4): array
    {
        $brings = self::$cues ??= json_decode(file_get_contents(base_path('data/plays/shared/enemy-cues.json')), true)['specs'];
        $healer = collect($them)->first(fn ($s) => in_array($s, self::HEALERS, true));
        $rows = [];
        foreach (self::definition($spec)['plays'] ?? [] as $n => $play) {
            if (isset($play['sides']) && $play['sides'] !== count($them)) {
                continue;
            }
            $cues = [];
            foreach (array_unique($them) as $foe) {
                $spells = match ($play['measure']) {
                    'avoidCast' => $brings[$foe]['casts'] ?? [],
                    'kickControl', 'groundCast' => array_diff_key($brings[$foe]['casts'] ?? [], array_flip(self::NEVER_STOPPED)),
                    'dispelControl' => array_intersect_key($brings[$foe]['removable'] ?? [], array_flip($play['removes'])),
                    'answerCooldown' => isset($play['cooldowns'][$foe]) ? [$play['cooldowns'][$foe] => 100] : [],
                    default => [],
                };
                foreach ($spells as $spell => $share) {
                    $cues[] = ['spell' => $spell, 'spec' => $foe, 'share' => $share];
                }
            }
            if ($cues === [] && $healer !== null && in_array($play['measure'], ['healerInGoes', 'controlInPartner', 'healerInCooldown', 'controlInCooldown'], true)) {
                $cues[] = ['spell' => null, 'spec' => $healer, 'share' => 0];   // always there: after what this team in particular brings
            }
            if ($cues !== []) {
                usort($cues, fn ($a, $b) => $b['share'] <=> $a['share']);
                $rows[] = ['play' => $play, 'cues' => $cues, 'order' => [-array_sum(array_column($cues, 'share')), $n]];
            }
        }
        usort($rows, fn ($a, $b) => $a['order'] <=> $b['order']);
        $rows = array_slice($rows, 0, $most);

        $icons = $this->icons->for(array_values(array_unique(array_filter(array_merge(...array_map(fn ($r) => [$r['play']['icon'], ...array_column($r['cues'], 'spell')], $rows ?: [['play' => ['icon' => null], 'cues' => []]]))))));
        $specs = Specialization::query()->with('gameClass')->get()->keyBy(fn ($s) => $s->name.' '.$s->gameClass?->name);

        return array_map(fn ($r) => [
            'title' => $r['play']['title'],
            'how' => $r['play']['how'],
            'icon' => DesktopAsset::icon(($icons[$r['play']['icon']] ?? null)?->icon_name),
            'unit' => $r['play']['unit'],
            'strong' => $r['play']['strong'],
            'cues' => array_map(fn ($c) => [
                'spell' => $c['spell'],
                'icon' => $c['spell'] !== null ? DesktopAsset::icon(($icons[$c['spell']] ?? null)?->icon_name)
                    : (($specs[$c['spec']] ?? null)?->icon_name ? DesktopAsset::url('spec-icons/'.$specs[$c['spec']]->icon_name) : null),
                'spec' => $c['spec'],
                'color' => config('wow_classes.colors')[($specs[$c['spec']] ?? null)?->gameClass?->slug] ?? '#B3B3B3',
            ], array_slice($r['cues'], 0, 4)),
        ], $rows);
    }

    private static ?array $cues = null;

    private const HEALERS = ['Discipline Priest', 'Holy Priest', 'Holy Paladin', 'Restoration Druid', 'Restoration Shaman', 'Mistweaver Monk', 'Preservation Evoker'];

    /** The files a page of plays is drawn from, for the pages' signatures. */
    public static function files(): array
    {
        return array_merge([__FILE__], glob(base_path('data/plays/*.json')) ?: [], glob(base_path('data/plays/shared/*.json')) ?: [],
            glob(resource_path('views/desktop/partials/*play*.blade.php')) ?: [], [resource_path('views/desktop/partials/improve-measures.blade.php')]);
    }

    // ------------------------------------------------------------------ one round

    /**
     * The uploader's chances in one round, by play: `['chances' => [...]]`, or `['rate' => n]` for a
     * play counted by the minute. A chance: t, done, `who` (the enemy it is about), `cue` and `you` (spells), `hp` (whose
     * health paid for it), and `cost`, which orders the missed ones.
     *
     * @return array<string, array>
     */
    public function forRound(array $a, ?string $bracket = null): array
    {
        $me = collect($a['players'] ?? [])->firstWhere('logger', true);
        $def = $me ? self::definition($me['spec']) : null;
        if (! $def || ($a['version'] ?? 0) < 16 || empty($a['timeline']['casts'][$me['guid']]) || in_array($bracket, self::NOT_RATED, true)) {
            return [];
        }

        return $this->measured($a, $me['guid'], $def['plays']);
    }

    /**
     * The same for any player and any list of plays: the study that sets the stronger and weaker numbers
     * reads everybody through this, so the app and the study can't define a play differently.
     *
     * @return array<string, array>
     */
    public function measured(array $a, string $guid, array $plays): array
    {
        $r = $this->read($a, collect($a['players'])->firstWhere('guid', $guid));
        $out = [];
        foreach ($plays as $play) {
            if (isset($play['sides']) && count($r['players']) !== 2 * $play['sides']) {
                continue;
            }
            $found = $this->{$play['measure']}($r, $play);
            if ($found !== null) {
                foreach ($found['chances'] ?? [] as $i => $c) {
                    $found['chances'][$i]['who'] = $this->who($r, $c['who']);
                }
                $out[$play['key']] = $found;
            }
        }

        return $out;
    }

    /** What the measures read, once per round. */
    private function read(array $a, array $me): array
    {
        $players = collect($a['players'])->keyBy('guid')->all();
        $tl = $a['timeline'];
        $side = array_map(fn ($p) => $p['side'], $players);
        $locks = [];
        foreach ($tl['control'] ?? [] as [$on, $by, $spell, $kind, $from, $to]) {
            if (isset($side[$on]) && in_array($kind, self::LOCKOUT, true) && ($side[$by] ?? null) !== $side[$on]) {
                $locks[$on][] = ['by' => $by, 'spell' => $spell, 'kind' => $kind, 'from' => (float) $from, 'to' => (float) $to];
            }
        }
        foreach ($locks as &$l) {
            usort($l, fn ($x, $y) => $x['from'] <=> $y['from']);
        }
        unset($l);
        $died = [];
        foreach ($a['deaths'] ?? [] as $d) {
            $died[$d['who']] ??= (float) $d['t'];
        }
        $foes = array_keys(array_filter($side, fn ($s) => $s !== $me['side']));

        return [
            'a' => $a, 'me' => $me['guid'], 'players' => $players, 'side' => $side, 'casts' => $tl['casts'], 'mine' => $tl['casts'][$me['guid']],
            'hp' => $tl['hp'] ?? [], 'locks' => $locks, 'died' => $died, 'foes' => $foes,
            'team' => array_keys(array_filter($side, fn ($s) => $s === $me['side'])),
            'healer' => collect($foes)->first(fn ($g) => $players[$g]['healer']),
        ];
    }

    // ------------------------------------------------------------------ the measures

    /** Enemy cast control that finished on you with the button ready: did it land in the last second of the cast? */
    private function avoidCast(array $r, array $play): ?array
    {
        if (! $this->talented($r, $play)) {
            return null;
        }
        $presses = $this->times($r['mine'], $play['button']);
        $locks = $r['locks'][$r['me']] ?? [];
        $out = [];
        foreach ($r['foes'] as $foe) {
            $prev = null;
            foreach ($r['casts'][$foe] ?? [] as [$t, $spell, $on]) {
                if ($on !== $r['me'] || ! isset(self::CAST_CONTROL[$spell]) || ($prev && $prev[0] === $spell && $t - $prev[1] < 1)) {
                    continue;
                }
                $prev = [$spell, $t];
                // Already locked, or at a level where it lands for nothing: no decision to make.
                if (collect($locks)->contains(fn ($l) => $l['from'] < $t - 0.2 && $t - 0.2 < $l['to']) || $this->diminished($locks, self::CAST_CONTROL[$spell], $t) >= 2) {
                    continue;
                }
                $ages = array_filter(array_map(fn ($p) => round($t - $p, 2), $presses), fn ($g) => $g >= -0.3);
                $done = (bool) array_filter($ages, fn ($g) => $g <= $play['window']);
                if (! $done && array_filter($ages, fn ($g) => $g > 3 && $g < $play['cooldown'])) {
                    continue;   // on cooldown
                }
                $landed = collect($locks)->first(fn ($l) => $l['by'] === $foe && $l['spell'] === $spell && (($l['from'] >= $t - 0.4 && $l['from'] <= $t + 2.5) || ($l['from'] < $t && $t < $l['to'] - 0.5)));
                $held = $landed ? $landed['to'] - $landed['from'] : null;
                [$hp, $cost] = $this->teamAfter($r, $t, 8, 12);
                $out[] = $this->chance($t, $done, $foe, [$this->spell($spell, $done ? null : $held)], [$this->spell($play['button'], null, $done)], $hp, $held ? $cost + $held : 0);
            }
        }

        return $this->chances($out);
    }

    /**
     * Enemy cast control aimed at your team with Grounding Totem ready: did the totem take it? A cast the totem
     * takes has no target in the log (308 of 365 such casts had one down), so those are the taken ones.
     */
    private function groundCast(array $r, array $play): ?array
    {
        if (! $this->talented($r, $play)) {
            return null;
        }
        $presses = $this->times($r['mine'], $play['button']);
        $out = [];
        foreach ($r['foes'] as $foe) {
            foreach ($r['casts'][$foe] ?? [] as [$t, $spell, $on]) {
                if (! isset(self::CAST_CONTROL[$spell]) || in_array($spell, self::NEVER_STOPPED, true) || $t >= ($r['died'][$r['me']] ?? INF) || ($on !== null && ! in_array($on, $r['team'], true))) {
                    continue;
                }
                $done = $on === null && (bool) array_filter($presses, fn ($p) => $t - $p >= -0.3 && $t - $p <= $play['window']);
                if (! $done && ($on === null || ! $this->ready($presses, $t, $play['buttonCooldown']) || $this->lockedAt($r, $r['me'], $t - 1)
                    || $this->diminished($r['locks'][$on] ?? [], self::CAST_CONTROL[$spell], $t) >= 2)) {
                    continue;
                }
                $held = $done ? null : $this->landed($r['locks'][$on] ?? [], $foe, $spell, $t);
                [$hp, $cost] = $this->teamAfter($r, $t, 8, 12);
                $out[] = $this->chance($t, $done, $foe, [$this->spell($spell, $held)], [$this->spell($play['button'], null, $done)], $hp, $held ? $cost + $held : 0);
            }
        }

        return $this->chances($out);
    }

    /** Enemy cast control on your team with your kick ready: did you stop it? One a teammate kicked was not yours to kick. */
    private function kickControl(array $r, array $play): ?array
    {
        $presses = $this->times($r['mine'], $play['button']);
        $out = [];
        foreach ($r['a']['timeline']['kicks'] ?? [] as [$t, $by, $on, , $stopped]) {
            if ($by === $r['me'] && isset(self::CAST_CONTROL[$stopped]) && in_array($on, $r['foes'], true)) {
                [$hp] = $this->teamAfter($r, (float) $t, 8, 12);
                $out[] = $this->chance((float) $t, true, $on, [$this->spell($stopped)], [$this->spell($play['button'])], $hp);
            }
        }
        foreach ($r['foes'] as $foe) {
            foreach ($r['casts'][$foe] ?? [] as [$t, $spell, $on]) {
                if (! isset(self::CAST_CONTROL[$spell]) || in_array($spell, self::NEVER_STOPPED, true) || ! in_array($on, $r['team'], true) || $t >= ($r['died'][$r['me']] ?? INF)
                    || ! $this->ready($presses, $t, $play['buttonCooldown']) || $this->lockedAt($r, $r['me'], $t - 0.5)
                    || $this->diminished($r['locks'][$on] ?? [], self::CAST_CONTROL[$spell], $t) >= 2) {
                    continue;
                }
                $held = $this->landed($r['locks'][$on] ?? [], $foe, $spell, $t);
                if ($held === null) {
                    continue;   // it did nothing
                }
                [$hp, $cost] = $this->teamAfter($r, $t, 8, 12);
                $out[] = $this->chance($t, false, $foe, [$this->spell($spell, $held)], [$this->spell($play['button'], null, false)], $hp, $cost + $held);
            }
        }

        return $this->chances($out);
    }

    /** A teammate held by crowd control you can remove, with your dispel ready and your hands free: did you remove it? */
    private function dispelControl(array $r, array $play): ?array
    {
        $presses = $this->times($r['mine'], $play['button']);
        $out = [];
        foreach ($r['team'] as $mate) {
            foreach ($mate === $r['me'] ? [] : ($r['locks'][$mate] ?? []) as $l) {
                if (! in_array($l['spell'], $play['removes'], true) || $l['from'] >= ($r['died'][$r['me']] ?? INF)) {
                    continue;
                }
                $by = collect($r['a']['dispels'] ?? [])->first(fn ($d) => $d['on'] === $mate && $d['removed'] === $l['spell'] && $d['t'] >= $l['from'] - 0.1 && $d['t'] <= $l['to'] + 0.3);
                $done = $by !== null && $by['by'] === $r['me'];
                // Gone by itself in under 3 seconds, or somebody else's: nothing to decide.
                if (! $done && ($by !== null || $l['to'] - $l['from'] < 3 || ! $this->ready($presses, $l['from'] + 0.5, $play['buttonCooldown'])
                    || $this->covered($r['locks'][$r['me']] ?? [], $l['from'], $l['from'] + 2) > 0.5)) {
                    continue;
                }
                [$hp, $cost] = $this->teamAfter($r, $l['from'], 8, 12);
                $out[] = $this->chance($l['from'], $done, $mate, [$this->spell($l['spell'], $l['to'] - $l['from'])], [$this->spell($play['button'], null, $done)], $hp, $cost + $l['to'] - $l['from']);
            }
        }

        return $this->chances($out);
    }

    /** Their goes on you with a defensive ready: did you press one? */
    private function answerGo(array $r, array $play): ?array
    {
        $out = [];
        foreach ($r['a']['goes'] ?? [] as $g) {
            $from = (float) $g['from'];
            if ($g['side'] === $r['players'][$r['me']]['side'] || ($g['target'] ?? null) !== $r['me'] || $from >= ($r['died'][$r['me']] ?? INF)) {
                continue;
            }
            $used = $ready = null;
            foreach ($play['buttons'] as $button => $cd) {
                $presses = $this->times($r['mine'], $button);
                if (array_filter($presses, fn ($p) => $p >= $from - 1 && $p <= $from + 12)) {
                    $used ??= $button;
                } elseif ($this->ready($presses, $from, $cd)) {
                    $ready ??= $button;
                }
            }
            if ($used === null && $ready === null) {
                continue;
            }
            $big = [];
            foreach ($r['foes'] as $foe) {
                [$main] = self::mains()[$r['players'][$foe]['spec']] ?? [null];
                if ($main && array_filter($this->times($r['casts'][$foe] ?? [], $main), fn ($p) => $p >= $from - 3 && $p <= $from + 8)) {
                    $big[$foe] = $main;
                }
            }
            $foe = array_key_first($big) ?? collect($g['links'] ?? [])->pluck('by')->first(fn ($x) => in_array($x, $r['foes'], true)) ?? $r['foes'][0];
            $hp = $this->health($r, $r['me'], $from, 12, 15);
            $out[] = $this->chance($from, $used !== null, $foe, isset($big[$foe]) ? [$this->spell($big[$foe])] : [], [$this->spell($used ?? $ready, null, $used !== null)], $hp, $hp['died'] ? 200 : 100 - $hp['to']);
        }

        return $this->chances($out);
    }

    /** Your cooldown with a partner's big one ready: did you go together? */
    private function withPartner(array $r, array $play): ?array
    {
        $out = [];
        foreach ($this->pressed($r, $play['cooldown'], false) as $c) {
            $best = null;
            foreach ($r['team'] as $mate) {
                [$main, $cd] = $mate === $r['me'] ? [null, 0] : (self::mains()[$r['players'][$mate]['spec']] ?? [null, 0]);
                if ($main === null || ($r['died'][$mate] ?? INF) < $c['t']) {
                    continue;
                }
                $theirs = $this->times($r['casts'][$mate] ?? [], $main);
                $done = (bool) array_filter($theirs, fn ($p) => abs($p - $c['t']) <= $play['within']);
                if ($done || $this->ready($theirs, $c['t'], $cd, $play['within'])) {
                    $best = $best && $best[1] ? $best : [$main, $done];
                }
            }
            if ($best) {
                $out[] = $this->chance($c['t'], $best[1], $c['target'], [], [$this->spell($best[0], null, $best[1])], $c['hp'], $c['cost']);
            }
        }

        return $this->chances($out);
    }

    /** A partner's big cooldown: was your own control on their healer as it ran? */
    private function controlInPartner(array $r, array $play): ?array
    {
        $out = [];
        $stop = $r['died'][$r['me']] ?? INF;
        foreach ($r['healer'] === null ? [] : $r['team'] as $mate) {
            [$main] = $mate === $r['me'] ? [null] : (self::mains()[$r['players'][$mate]['spec']] ?? [null]);
            $last = -99.0;
            foreach ($main === null ? [] : $this->times($r['casts'][$mate] ?? [], $main) as $t) {
                if ($t - $last < 12 || $t >= $stop || ($r['died'][$r['healer']] ?? INF) < $t) {
                    continue;
                }
                $last = $t;
                $hit = collect($r['locks'][$r['healer']] ?? [])->first(fn ($l) => $l['by'] === $r['me'] && $l['to'] > $t + 0.5 && $l['from'] < $t + 8);
                $low = null;
                foreach ($r['foes'] as $foe) {
                    $hp = ($r['died'][$foe] ?? INF) <= $t ? null : $this->health($r, $foe, $t, 12, 15);
                    $low = $hp && (! $low || $hp['to'] < $low['to']) ? $hp : $low;
                }
                $out[] = $this->chance($t, $hit !== null, $r['healer'], [$this->spell($main)], [$this->spell($hit['spell'] ?? $play['icon'], $hit ? $hit['to'] - $hit['from'] : null, $hit !== null)], $low, $low && ! $low['died'] ? 100 - $low['to'] : 0);
            }
        }

        return $this->chances($out);
    }

    /** Your team's goes: was your crowd control on their healer in it? */
    private function healerInGoes(array $r, array $play): ?array
    {
        if ($r['healer'] === null) {
            return null;
        }
        $out = [];
        foreach ($r['a']['goes'] ?? [] as $g) {
            if ($g['side'] !== $r['players'][$r['me']]['side']) {
                continue;
            }
            $done = in_array($r['me'], $g['healerCcBy'] ?? [], true);
            $link = collect($g['links'] ?? [])->first(fn ($l) => ($l['by'] ?? null) === $r['me'] && ($l['cat'] ?? null) === 'control' && ($l['role'] ?? null) === 'healer');
            $on = $this->held($r['locks'][$r['healer']] ?? [], (float) $g['from'] - 1, (float) $g['to']);
            $mine = array_values(array_filter($on, fn ($l) => $l['by'] === $r['me']));
            $theirs = array_values(array_filter($on, fn ($l) => $l['by'] !== $r['me']));
            $kill = ! empty($g['kill']) || ! empty($g['killLater']);
            $hp = isset($g['target'], $r['players'][$g['target']]) ? $this->health($r, $g['target'], (float) $g['from'], max(1, (int) ($g['to'] - $g['from']))) : null;
            $out[] = $this->chance((float) $g['from'], $done, $r['healer'], array_map(fn ($l) => $this->spell($l['spell'], $l['secs']), array_slice($theirs, 0, 2)),
                $done && $mine ? array_map(fn ($l) => $this->spell($l['spell'], $l['secs'], true), array_slice($mine, 0, 2)) : [$this->spell($link['spell'] ?? $play['button'], null, $done)],
                $hp, ($theirs ? 0 : 2) + ($kill ? 0 : 1));
        }

        return $this->chances($out);
    }

    /** The enemy cooldowns that hurt most: was the button pressed as one ran? */
    private function answerCooldown(array $r, array $play): ?array
    {
        $presses = $this->times($r['mine'], $play['button']);
        $stop = $r['died'][$r['me']] ?? INF;
        $out = [];
        foreach ($r['foes'] as $foe) {
            $spec = $r['players'][$foe]['spec'];
            $spell = $play['cooldowns'][$spec] ?? null;
            $last = -99.0;
            foreach ($spell === null ? [] : $this->times($r['casts'][$foe] ?? [], $spell) as $t) {
                if ($t >= $stop || $t - $last < 12) {
                    continue;
                }
                $last = $t;
                $done = (bool) array_filter($presses, fn ($p) => $p - $t >= $play['from'] && $p - $t <= $play['to']);
                if (! $done && isset($play['buttonCooldown']) && ! $this->ready($presses, $t, $play['buttonCooldown'], 1)) {
                    continue;   // on cooldown
                }
                [$hp, $cost] = $this->teamAfter($r, $t, 12, 15);
                $out[] = $this->chance($t, $done, $foe, [$this->spell($spell)], [$this->spell($play['button'], null, $done)], $hp, $cost);
            }
        }

        return $this->chances($out);
    }

    /** Your cooldown: was their healer locked for long enough as it ran, by anyone? */
    private function healerInCooldown(array $r, array $play): ?array
    {
        return $this->chances(array_map(function ($c) use ($r, $play) {
            $on = $this->held($r['locks'][$r['healer']] ?? [], $c['t'], $c['t'] + $play['seconds']);
            $done = $this->covered($r['locks'][$r['healer']] ?? [], $c['t'], $c['t'] + $play['seconds']) >= $play['least'];

            return $this->chance($c['t'], $done, $r['healer'], [], $on ? array_map(fn ($l) => $this->spell($l['spell'], $l['secs'], $done), array_slice($on, 0, 3)) : [$this->spell($play['button'], null, false)], $c['hp'], $c['cost']);
        }, $this->pressed($r, $play['cooldown'], true)));
    }

    /** Your cooldown: did your own control of this name land on their healer as it ran? */
    private function controlInCooldown(array $r, array $play): ?array
    {
        return $this->chances(array_map(function ($c) use ($r, $play) {
            $hit = collect($r['locks'][$r['healer']] ?? [])->first(fn ($l) => $l['by'] === $r['me'] && (! isset($play['control']) || $l['spell'] === $play['control']) && $l['to'] > $c['t'] - 1 && $l['from'] < $c['t'] + 10);

            return $this->chance($c['t'], $hit !== null, $r['healer'], [], [$this->spell(isset($play['control']) ? $play['icon'] : ($hit['spell'] ?? $play['icon']), $hit ? $hit['to'] - $hit['from'] : null, $hit !== null)], $c['hp'], $c['cost']);
        }, $this->pressed($r, $play['cooldown'], true)));
    }

    /** Your cooldown: was the target stunned when you pressed it? */
    private function stunnedAtCooldown(array $r, array $play): ?array
    {
        return $this->chances(array_map(function ($c) use ($r, $play) {
            $stun = collect($r['locks'][$c['target']] ?? [])->first(fn ($l) => $l['kind'] === 'Stun' && $l['from'] <= $c['t'] + 0.1 && $l['to'] > $c['t'] + 0.3);

            return $this->chance($c['t'], $stun !== null, $c['target'], [], [$this->spell($stun['spell'] ?? $play['button'], $stun ? $stun['to'] - $stun['from'] : null, $stun !== null)], $c['hp'], $c['cost']);
        }, $this->pressed($r, $play['cooldown'], false)));
    }

    /** Your cooldown with another button ready: were the two pressed together? */
    private function withCooldown(array $r, array $play): ?array
    {
        $presses = $this->times($r['mine'], $play['button']);
        $out = [];
        foreach ($this->pressed($r, $play['cooldown'], false) as $c) {
            $done = (bool) array_filter($presses, fn ($p) => abs($p - $c['t']) <= $play['within']);
            if (! $done && array_filter($presses, fn ($p) => $p > $c['t'] - $play['buttonCooldown'] + $play['within'] && $p < $c['t'] - $play['within'])) {
                continue;   // on cooldown
            }
            $out[] = $this->chance($c['t'], $done, $c['target'], [], [$this->spell($play['button'], null, $done)], $c['hp'], $c['cost']);
        }

        return $this->chances($out);
    }

    /** Presses a minute you were free to act. */
    private function perMinute(array $r, array $play): ?array
    {
        $free = (float) ($r['a']['habits'][$r['me']]['free'] ?? 0);
        if ($free < 30 || (float) ($r['a']['breakdown'][$r['me']]['alive'] ?? 0) < 45) {
            return null;
        }
        $n = 0;
        foreach ($r['mine'] as [, $spell, $on]) {
            $at = $on !== null ? ($r['side'][$on] ?? null) : null;
            $side = $r['players'][$r['me']]['side'];
            $fits = match ($play['at']) {
                'enemy' => $at !== null && $at !== $side,
                'notAlly' => $at !== $side,
                default => true,
            };
            $n += $fits && ($play['spells'] === null ? ! in_array($spell, $play['except'] ?? [], true) : in_array($spell, $play['spells'], true)) ? 1 : 0;
        }

        return ['rate' => $n / ($free / 60)];
    }

    // ------------------------------------------------------------------ pieces of a measure

    /** @return array<string, array{0: string, 1: int}> spec => its main cooldown and how long it takes to return */
    private static function mains(): array
    {
        return self::$mains ??= json_decode(file_get_contents(base_path('data/plays/shared/main-cooldowns.json')), true)['specs'];
    }

    private static ?array $mains = null;

    /** Plays built on a PvP talent need it taken. */
    private function talented(array $r, array $play): bool
    {
        return ! isset($play['pvpTalent']) || in_array($play['pvpTalent'], $r['players'][$r['me']]['pvpTalents'] ?? [], true);
    }

    /** Not pressed in the time it takes to come back. `$near`: presses this close to t are the answer itself. */
    private function ready(array $presses, float $t, float $cooldown, float $near = 0): bool
    {
        return ! array_filter($presses, fn ($p) => $p > $t - $cooldown && $p < $t - $near);
    }

    private function lockedAt(array $r, string $g, float $t): bool
    {
        return (bool) array_filter($r['locks'][$g] ?? [], fn ($l) => $l['from'] < $t && $t < $l['to']);
    }

    /** How long this cast held its target, or null when it did nothing. */
    private function landed(array $locks, string $by, string $spell, float $t): ?float
    {
        foreach ($locks as $l) {
            if ($l['by'] === $by && $l['spell'] === $spell && $l['from'] >= $t - 0.4 && $l['from'] <= $t + 2.5) {
                return $l['to'] - $l['from'];
            }
        }

        return null;
    }

    /** Your presses of a cooldown, each with its target: the enemy you cast on most from 2s before to 8s after. */
    private function pressed(array $r, string $spell, bool $healerInPlay): array
    {
        $stop = $r['died'][$r['me']] ?? max(1, count($r['hp'][$r['me']] ?? []));
        $out = [];
        $prev = null;
        foreach ($this->times($r['mine'], $spell) as $t) {
            $again = $prev !== null && $t - $prev <= 3;
            $prev = $t;
            if ($again || $stop - $t < 8) {
                continue;
            }
            $on = [];
            foreach ($r['mine'] as [$ct, , $dst]) {
                if ($ct >= $t - 2 && $ct <= $t + 8 && in_array($dst, $r['foes'], true)) {
                    $on[$dst] = ($on[$dst] ?? 0) + 1;
                }
            }
            arsort($on);
            $target = array_key_first($on);
            if ($target === null || ($healerInPlay && ($r['healer'] === null || $target === $r['healer'] || ($r['died'][$r['healer']] ?? INF) < $t))) {
                continue;
            }
            $hp = $this->health($r, $target, $t, 12, 15);
            // The ones worth watching first: the target nearly died and didn't.
            $out[] = ['t' => $t, 'target' => $target, 'hp' => $hp, 'cost' => $hp['died'] ? 0 : 100 - $hp['to']];
        }

        return $out;
    }

    /** What the next seconds cost your team: the teammate who fell lowest, and a number that orders the chances. */
    private function teamAfter(array $r, float $t, int $secs, int $deathWithin): array
    {
        $worst = null;
        foreach ($r['team'] as $g) {
            if (($r['died'][$g] ?? INF) <= $t) {
                continue;
            }
            $hp = $this->health($r, $g, $t, $secs, $deathWithin);
            if ($worst === null || [$hp['died'] ? 0 : 1, $hp['to']] < [$worst['died'] ? 0 : 1, $worst['to']]) {
                $worst = $hp;
            }
        }
        $cost = match (true) {
            $worst === null => 0,
            $worst['died'] => 200,
            $worst['from'] - $worst['to'] >= 10 || $worst['to'] < 60 => 100 - $worst['to'],
            default => 0,
        };

        return [$worst, $cost];
    }

    /** One player's health from t to its lowest over the next seconds, as the Summary's goes draw it. */
    private function health(array $r, string $g, float $t, int $secs, int $deathWithin = 0): array
    {
        $hp = $r['hp'][$g] ?? [];
        $at = fn (int $k) => $hp === [] ? 100 : (int) round($hp[max(0, min($k, count($hp) - 1))] ?? 100);
        $d = $r['died'][$g] ?? null;
        $died = $d !== null && $d >= $t && $d <= $t + max($secs, $deathWithin);
        $from = $at((int) $t);
        $to = $from;
        for ($k = (int) $t; $k <= (int) $t + $secs; $k++) {
            $to = min($to, $at($k));
        }

        return ['who' => $this->who($r, $g), 'from' => $from, 'to' => $died ? 0 : $to, 'died' => $died];
    }

    private function who(array $r, string $g): array
    {
        $p = $r['players'][$g];

        return ['name' => $g === $r['me'] ? 'You' : Str::before($p['name'], '-'), 'spec' => $p['spec'], 'ext' => $p['specExternalId'] ?? 0, 'class' => $p['classSlug'] ?? ''];
    }

    /** The controls that ran in a window, one of each spell and caster, with its seconds inside it. */
    private function held(array $locks, float $from, float $to): array
    {
        $in = array_filter($locks, fn ($l) => $l['to'] > $from && $l['from'] < $to);

        $out = [];
        foreach ($in as $l) {
            $k = $l['by'].$l['spell'];
            $out[$k] = ['secs' => ($out[$k]['secs'] ?? 0) + min($to, $l['to']) - max($from, $l['from'])] + ($out[$k] ?? $l);
        }

        return array_values($out);
    }

    /** How many controls of a kind are behind the next one: 0, 1 or 2 (the next lands for a quarter or nothing). */
    private function diminished(array $locks, string $kind, float $t): int
    {
        $n = 0;
        $end = null;
        foreach ($locks as $l) {
            if ($l['kind'] !== $kind || $l['from'] >= $t - 0.05) {
                continue;
            }
            $n = $end !== null && $l['from'] - $end <= 20 ? $n + 1 : 1;
            $end = max($end ?? 0, $l['to']);
        }

        return $end === null || $t - $end > 20 ? 0 : min($n, 2);
    }

    private function covered(array $locks, float $from, float $to): float
    {
        $sum = 0.0;
        $end = $from;
        foreach ($locks as $l) {
            $sum += max(0, min($to, $l['to']) - max($end, $l['from']));
            $end = max($end, $l['to']);
        }

        return $sum;
    }

    /** @return array<int, float> */
    private function times(array $casts, string $spell): array
    {
        return array_values(array_map(fn ($c) => (float) $c[0], array_filter($casts, fn ($c) => $c[1] === $spell)));
    }

    private function spell(string $name, ?float $secs = null, bool $lit = true): array
    {
        return ['spell' => $name, 'secs' => $secs, 'lit' => $lit];
    }

    private function chance(float $t, bool $done, string $about, array $cue, array $you, ?array $hp, float $cost = 0): array
    {
        return ['t' => $t, 'done' => $done, 'who' => $about, 'cue' => $cue, 'you' => $you, 'hp' => $hp, 'cost' => $cost];
    }

    private function chances(array $rows): ?array
    {
        usort($rows, fn ($x, $y) => $x['t'] <=> $y['t']);

        return $rows === [] ? null : ['chances' => $rows];
    }

    // ------------------------------------------------------------------ the page: every game

    /**
     * The Improve page's plays for one character, or null when there is too little to say.
     *
     * @param  array<int, array{at: string, lobby: string, r: int, of: int, foes: array<int, string>, plays: array}>  $rounds  oldest first
     */
    public function model(string $spec, array $rounds): ?array
    {
        $plays = [];
        foreach (self::definition($spec)['plays'] ?? [] as $def) {
            if ($p = $this->play($def, $rounds)) {
                $plays[] = $p;
            }
        }
        $judged = array_values(array_filter($plays, fn ($p) => $p['status'] !== 'few'));
        if ($judged === []) {
            return null;
        }
        // The file lists what separates players most first: the first you're behind on is the one to practise.
        $focus = collect($judged)->firstWhere('status', 'next') ?? collect($judged)->sortBy(fn ($p) => $p['you'] / $p['strong'])->first();
        $order = ['next' => 0, 'level' => 1, 'ahead' => 2, 'few' => 3];

        return $this->dress([
            'focus' => $focus,
            'others' => collect($plays)->reject(fn ($p) => $p['key'] === $focus['key'])->sortBy(fn ($p) => $order[$p['status']])->values()->all(),
        ]);
    }

    private function play(array $def, array $rounds): ?array
    {
        $key = $def['key'];
        $perMinute = $def['measure'] === 'perMinute';
        $all = [];
        foreach ($rounds as $r) {
            $game = array_diff_key($r, ['plays' => true]);
            if ($perMinute && isset($r['plays'][$key])) {
                $all[] = $r['plays'][$key] + ['day' => substr($r['at'], 0, 10), 'game' => $game];
            }
            foreach ($r['plays'][$key]['chances'] ?? [] as $c) {
                $all[] = $c + ['day' => substr($r['at'], 0, 10), 'game' => $game];
            }
        }
        // Never once in every game: a talent not taken, not a habit.
        if ($all === [] || ($def['measure'] === 'withCooldown' && ! array_filter(array_column($all, 'done')))) {
            return null;
        }

        $value = fn (array $rows) => $perMinute ? array_sum(array_column($rows, 'rate')) / count($rows)
            : 100 * count(array_filter(array_column($rows, 'done'))) / count($rows);
        $latest = array_slice($all, -($perMinute ? self::LATEST_ROUNDS : self::LATEST));
        $you = $value($latest);
        $days = [];
        foreach ($all as $c) {
            $days[$c['day']][] = $c;
        }
        $day = array_key_last($days);
        $last = $days[$day];

        return $this->about($def) + [
            'you' => $you, 'n' => count($latest), 'every' => count($latest) === count($all),
            'status' => count($latest) < self::ENOUGH ? 'few' : ($you < self::BEHIND * $def['strong'] ? 'next' : ($you > self::AHEAD * $def['strong'] ? 'ahead' : 'level')),
            'session' => ['day' => $day, 'n' => count($last), 'done' => $perMinute ? null : count(array_filter(array_column($last, 'done'))), 'value' => $value($last)],
            'sessions' => array_map(fn ($d, $rows) => ['day' => $d, 'n' => count($rows), 'done' => $perMinute ? null : count(array_filter(array_column($rows, 'done'))), 'value' => $value($rows)],
                array_slice(array_keys($days), -5, 4), array_slice($days, -5, 4)),
            'games' => $perMinute ? $this->byRate($last) : $this->byGame($last, $all),
        ];
    }

    private function about(array $def): array
    {
        return ['key' => $def['key'], 'title' => $def['title'], 'how' => $def['how'], 'unit' => $def['unit'], 'icon' => ['spell' => $def['icon']],
            'heads' => $def['heads'] ?? null, 'during' => is_string($def['cooldown'] ?? null) ? $def['cooldown'] : null, 'perMinute' => $def['measure'] === 'perMinute', 'control' => in_array($def['measure'], self::CONTROL, true),
            'picture' => $def['picture'] ?? null, 'keepFor' => array_map(fn ($s) => ['spell' => $s], array_values($def['cooldowns'] ?? [])), 'strong' => $def['strong'], 'weaker' => $def['weaker']];
    }

    /**
     * The last session's missed chances that cost most, and one that was taken: yours, from that day or the
     * latest before it. By game, in the order they were played.
     */
    private function byGame(array $last, array $all): array
    {
        $missed = array_filter($last, fn ($c) => ! $c['done']);
        usort($missed, fn ($x, $y) => $y['cost'] <=> $x['cost']);
        $pick = array_slice($missed, 0, 4);
        $taken = array_filter($all, fn ($c) => $c['done']);
        if ($taken) {
            $pick[] = end($taken);
        }
        $games = [];
        foreach ($pick as $c) {
            $k = $c['game']['at'].$c['game']['r'];
            $games[$k] ??= $c['game'] + ['rows' => []];
            $games[$k]['rows'][] = array_diff_key($c, ['game' => true, 'day' => true]);
        }
        ksort($games);
        foreach ($games as &$g) {
            usort($g['rows'], fn ($x, $y) => $x['t'] <=> $y['t']);
        }

        return array_values($games);
    }

    /** A play counted by the minute: the last session's lowest games. */
    private function byRate(array $last): array
    {
        usort($last, fn ($x, $y) => $x['rate'] <=> $y['rate']);

        return array_map(fn ($c) => $c['game'] + ['rate' => $c['rate'], 'rows' => []], array_slice($last, 0, 3));
    }

    // ------------------------------------------------------------------ a game's card

    /**
     * The same plays in one game: every chance, for the card's Improve tab. Null for a spec with no plays yet.
     *
     * @param  array<int, array{0: ?string, 1: array}>  $rounds  [label or null, analysis]
     */
    public function forGame(array $rounds, ?string $bracket = null): ?array
    {
        $spec = null;
        $found = $lost = [];
        foreach ($rounds as $i => [$label, $a]) {
            $spec ??= collect($a['players'] ?? [])->firstWhere('logger', true)['spec'] ?? null;
            foreach ($this->forRound($a, $bracket) as $key => $f) {
                foreach ($f['chances'] ?? [] as $c) {
                    $found[$key]['rows'][] = $c + ['r' => $i, 'round' => $label];
                }
                if (isset($f['rate'])) {
                    $found[$key]['rates'][] = $f['rate'];
                }
            }
            $me = collect($a['players'] ?? [])->firstWhere('logger', true)['guid'] ?? null;
            foreach (self::LOST_PRESSES as $why => $say) {
                $lost[$say] = ($lost[$say] ?? 0) + (int) ($a['habits'][$me]['failed'][$why]['n'] ?? 0);
            }
        }
        $out = [];
        foreach ($spec ? (self::definition($spec)['plays'] ?? []) : [] as $def) {
            if ($f = $found[$def['key']] ?? null) {
                $rows = $f['rows'] ?? [];
                $out[] = $this->about($def) + ['rows' => $rows, 'n' => count($rows), 'done' => count(array_filter(array_column($rows, 'done'))),
                    'you' => isset($f['rates']) ? array_sum($f['rates']) / count($f['rates']) : null,
                    'missed' => self::MISSED[$def['measure']] ?? null,
                    // Presses that went nowhere, under a count of every cast on enemies: the part of a low count you can move for.
                    'lost' => ($def['at'] ?? null) === 'enemy' && ($def['spells'] ?? null) === null ? array_filter($lost, fn ($n) => $n >= 3) : []];
            }
        }

        // Plays about one cooldown share a table on the card: a row a press, a column a play.
        return $out ? $this->dress($out) : null;
    }

    /**
     * What the plays can't show in one game (2027-01-02, from Chriso's own notes on a 90-second loss where Improve had
     * only one line): your main cooldown never pressed, and what was ready when you died. Null when there is neither.
     *
     * `cooldowns`: the spell, how long you were alive, and how often you tried it while you couldn't act.
     * `deaths`: your defensives that could have helped (DefensiveFit), pressed in the last 12 seconds or ready, and
     * the seconds of the last ten you were crowd controlled. The Medallion counts only when you were.
     *
     * @param  array<int, array{0: ?string, 1: array}>  $rounds  [label or null, analysis]
     */
    public function missed(array $rounds, ?string $bracket = null): ?array
    {
        $cooldowns = $deaths = [];
        foreach ($rounds as $i => [$label, $a]) {
            $me = collect($a['players'] ?? [])->firstWhere('logger', true);
            if (! $me || ($a['version'] ?? 0) < 16 || empty($a['timeline']['casts'][$me['guid']]) || empty($me['kit']) || in_array($bracket, self::NOT_RATED, true)) {
                continue;
            }
            $r = $this->read($a, $me);
            $at = ['r' => $i, 'round' => $label];
            $alive = (float) ($a['breakdown'][$me['guid']]['alive'] ?? 0);

            $main = self::mains()[$me['spec']][0] ?? null;
            if ($main && $alive >= self::TIME_TO_PRESS && collect($me['kit'])->contains('name', $main) && ! $this->times($r['mine'], $main)) {
                $tried = collect($a['habits'][$me['guid']]['failed'] ?? [])->sum(fn ($f) => $f['spells'][$main] ?? 0);
                $cooldowns[] = $at + ['alive' => $alive, 'tried' => (int) $tried, 'you' => $this->spell($main, null, false)];
            }

            $d = collect($a['deaths'] ?? [])->firstWhere('who', $me['guid']);
            if ($d && ($row = $this->died($r, $me, $d))) {
                $deaths[] = $at + $row;
            }
        }

        return $cooldowns || $deaths ? $this->dress(['cooldowns' => $cooldowns, 'deaths' => $deaths]) : null;
    }

    /** @return ?array{t: float, locked: float, ready: array, pressed: array} */
    private function died(array $r, array $me, array $d): ?array
    {
        $t = (float) $d['t'];
        $locked = round($this->covered($r['locks'][$r['me']] ?? [], $t - 10, $t), 1);
        $ready = $pressed = [];
        foreach ($me['kit'] as $k) {
            if ($k['kind'] !== 'answers') {
                continue;
            }
            $medallion = $k['name'] === "Gladiator's Medallion";
            if ($medallion ? $locked < 3 : DefensiveFit::judge($k['name'], true, $d['schools'] ?? null)['fit'] !== 'fits') {
                continue;
            }
            $presses = array_filter($this->times($r['mine'], $k['name']), fn ($p) => $p <= $t);
            $last = $presses ? max($presses) : null;
            if ($last !== null && $t - $last <= self::ANSWERED) {
                $pressed[] = $this->spell($k['name'], $t - $last);
            } elseif (count(array_filter($presses, fn ($p) => $p > $t - $k['cd'])) < max(1, (int) ($k['charges'] ?? 1))) {
                $ready[] = $this->spell($k['name'], null, false);
            }
        }

        return $ready || $pressed ? ['t' => $t, 'locked' => $locked, 'ready' => $ready, 'pressed' => $pressed] : null;
    }

    // ------------------------------------------------------------------ how a number reads

    /** Every spell and spec in a page given its icon, and every player their colour, in two queries. */
    private function dress(array $page): array
    {
        $spells = $specs = [];
        array_walk_recursive($page, function ($v, $k) use (&$spells, &$specs) {
            if ($k === 'spell') {
                $spells[$v] = true;
            } elseif ($k === 'ext') {
                $specs[$v] = true;
            }
        });
        // "Garrote - Silence" is drawn as Garrote.
        $icons = $this->icons->for(array_values(array_unique(array_merge(array_keys($spells), array_map(fn ($s) => Str::before($s, ' - '), array_keys($spells))))));
        $specIcons = Specialization::query()->whereIn('external_spec_id', array_keys($specs))->pluck('icon_name', 'external_spec_id');
        $colors = config('wow_classes.colors');
        $walk = function (array $x) use (&$walk, $icons, $specIcons, $colors) {
            if (isset($x['spell']) && is_string($x['spell'])) {
                $name = ($icons[$x['spell']] ?? null)?->icon_name ?? ($icons[Str::before($x['spell'], ' - ')] ?? null)?->icon_name;
                $x['img'] = $name ? DesktopAsset::url('spell-icons/'.$name) : null;
            }
            if (isset($x['ext'])) {
                $x['img'] = ($specIcons[$x['ext']] ?? null) ? DesktopAsset::url('spec-icons/'.$specIcons[$x['ext']]) : null;
                $x['color'] = $colors[$x['class']] ?? '#B3B3B3';
            }

            return array_map(fn ($v) => is_array($v) ? $walk($v) : $v, $x);
        };

        return $walk($page);
    }

    public static function show(float $v, string $unit): string
    {
        return $unit === '%' ? round($v).'%' : number_format($v, 1);
    }
}
