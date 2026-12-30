<?php

namespace App\Http\Services;

use App\Models\Patch;
use App\Models\Spell;
use App\Support\SpellDataCache;

/**
 * The moments in a round: when somebody committed, and what happened because they did.
 *
 * THE MOMENTS ARE FOUND FROM THE COOLDOWNS, NOT FROM A CLOCK. An earlier pass looked for a health
 * collapse inside a fixed window, which needed a threshold nobody could defend — at 35% it fired
 * every twelve seconds on ordinary churn, and at 85% it was arbitrary in the other direction. A
 * round does not have evenly spaced interesting bits. It has the instants when somebody spent
 * something they cannot spend again for a minute, and everything worth saying is arranged around
 * those. So: cluster the significant casts, let the cluster define the window, and measure the
 * damage, control and health inside it.
 *
 * WHAT COUNTS AS SIGNIFICANT. A real cooldown, and only that — {@see MIN_COOLDOWN_SECONDS} against
 * `spells.cooldown_seconds`, which is complete and patch-current. The hand-reviewed classification
 * is a partial list of 304 ids and is used ONLY to label which way a cast points, never to decide
 * that a cast matters. Letting it decide put a Priest's Penance — a nine-second rotational spell
 * that happens to be listed — in as a commitment, and produced "moments" that were one player
 * casting Penance.
 *
 * MIXED IS NOT DEFENSIVE. `mixed-cooldowns.json` holds 25 spells that are both — Avatar,
 * Metamorphosis, Bestial Wrath, Ultimate Penitence. Reading "mixed" as "defensive" put Avatar in
 * the list of things a Warrior pressed to survive, which is close to the opposite of what it is.
 * It is carried as its own kind and counted as commitment.
 *
 * A MOMENT IS NOT ONE-SIDED. Both teams commit in the same window all the time — that is a trade,
 * and splitting it into two moments loses the fact that they happened together. `committed` is per
 * side, and `kind` says whether one side or both spent something.
 *
 * Read-only, and it takes plain log lines so it can be tested without an archive or a match.
 */
class ArenaMomentService
{
    /**
     * A cast has to be off the table for at least this long to be worth listing at all. Below it a
     * spell is rotational — a Priest's Penance is on 9 seconds and is not a decision.
     */
    public const MIN_COOLDOWN_SECONDS = 45;

    /** A short defensive (short-defensives.json) counts from this cooldown (see cooldowns()). */
    public const DEFENSIVE_FLOOR = 15;

    /**
     * ONLY A COOLDOWN THIS LONG ANCHORS A MOMENT.
     *
     * Everything above MIN is worth listing; only these decide where a moment begins and ends. The
     * distinction exists because without it a busy round is one moment: somebody presses something
     * on a 45-second cooldown every few seconds, the chain never breaks, and a real round came out
     * as a single 44-second window holding 38 commitments, which is a description of the round
     * rather than of anything in it. Avatar, Combustion, Recklessness and Avenging Wrath anchor;
     * Colossus Smash and a trinket ride along.
     */
    public const ANCHOR_COOLDOWN_SECONDS = 90;

    /**
     * A lull between ANCHORS longer than this ends the moment. Three globals of nobody spending
     * anything real is not one sequence — it is the gap between two of them.
     */
    public const MOMENT_GAP_SECONDS = 5.0;

    /**
     * How long after the last commitment a moment keeps listening. A go's damage lands after the
     * buttons are pressed, and the kill often arrives here rather than during.
     */
    public const MOMENT_TAIL_SECONDS = 6.0;

    /** Control that damage can end. A stun is not broken by a Shadow Word: Pain tick. */
    private const BREAKABLE = ['Incapacitate', 'Disorient'];

    private const DAMAGE_EVENTS = [
        'SPELL_DAMAGE', 'SPELL_PERIODIC_DAMAGE', 'RANGE_DAMAGE', 'SWING_DAMAGE', 'SWING_DAMAGE_LANDED',
    ];

    /**
     * SPELLS WHOSE PRESS IS CONTROL BUT WHOSE AURA IS NOT.
     *
     * Control is read here as an aura: it starts when the aura lands and ends when it comes off.
     * That is wrong for Garrote. 703 is curated as a 3-second Silence, which is right for a palette
     * or a CC chain (pressing it from stealth silences), but the 703 aura in a combat log is the
     * BLEED: across 541 auras in the archive its median length is 18.0s, and 91% run more than a
     * second past the curated 3.0 (measured 2026-09-30). The silence itself is its own aura, 1330
     * "Garrote - Silence", which sits at 3.0s and is read normally.
     *
     * Reading 703 as control put a healer "locked out" for the whole bleed: one 111-second game
     * showed 82 seconds of lockout on a Priest, and 34 with the bleed left out. No other lockout
     * spell's aura is a different effect from its control. The next furthest from their curated
     * lengths (Void Nova, the Rake stun) run a second or two over, which is a question about the
     * curated number, not about what the aura is. So this is a list of one, by measurement.
     *
     * The curated line is correct and stays (rule 6); only the aura reading skips it.
     */
    public const AURA_IS_NOT_THE_CONTROL = [703];

    /**
     * A cast of an aliased id (cast-aliases.json) this soon after the same player's commitment of
     * the same name is that press again: The Hunt's impact, Doom Winds' ticks.
     */
    public const ALIAS_REPEAT = 12.0;

    private ?array $cooldowns = null;

    /** @var array<int, int|null> an aliased cast id => the id whose tags it takes when it has none */
    private array $aliasAs = [];

    private ?array $crowdControl = null;

    private ?array $controlAuras = null;

    private const CONTROL_AURAS = 'data/arena-logs/spell-classification/control-auras.json';

    public function __construct(private ArenaLogService $arena) {}

    /**
     * @param  array<int, string>  $lines  one round's raw log lines
     * @param  array  $metadata  that round's derived metadata (for the roster and sides)
     * @return array<int, array<string, mixed>>
     */
    public function detect(array $lines, array $metadata): array
    {
        $roster = $this->roster($metadata);

        if ($roster === []) {
            return [];
        }

        $timeline = $this->readTimeline($lines, $roster);

        if ($timeline['commitments'] === []) {
            return [];
        }

        $anchors = array_values(array_filter(
            $timeline['commitments'],
            fn ($c) => $c['cooldown'] >= self::ANCHOR_COOLDOWN_SECONDS
        ));

        if ($anchors === []) {
            return [];
        }

        $moments = [];

        foreach ($this->cluster($anchors) as $cluster) {
            $moments[] = $this->describe($cluster, $timeline, $roster);
        }

        return $moments;
    }

    // ------------------------------------------------------------------ reading

    /** @return array<string, array{name: string, side: mixed, healer: bool, spec: string}> */
    /** Public for RoundAnalysisService, which reads the same timeline. */
    public function roster(array $metadata): array
    {
        $roster = [];

        foreach ($metadata['units'] ?? [] as $unit) {
            if (! str_starts_with($unit['id'] ?? '', 'Player-') || ($unit['spec'] ?? '0') === '0') {
                continue;
            }

            $spec = $this->arena->specForExternalId((string) $unit['spec']);

            $roster[$unit['id']] = [
                'name' => $unit['name'] ?? '?',
                // `reaction` is friendly-or-hostile as seen by the logging player. That is exactly
                // the two-sided split this needs, and explicitly NOT the arena team id.
                'side' => $unit['reaction'] ?? null,
                'spec' => $spec?->name ?? '?',
                'healer' => $spec !== null && $this->arena->isHealerSpec(
                    $spec->gameClass?->slug ?? '', $spec->slug ?? ''
                ),
            ];
        }

        return $roster;
    }

    /**
     * Every commitment, CC aura, damage event, health reading and death in a round. Public so that
     * RoundAnalysisService measures from exactly the timeline the moments are found from.
     */
    public function readTimeline(array $lines, array $roster): array
    {
        $cooldowns = $this->cooldowns();
        $cc = $this->crowdControl();
        $classification = $this->arena->offensiveDefensiveClassification();

        $commitments = [];
        $lastByName = [];
        $damage = [];
        $health = [];
        $control = [];
        $deaths = [];
        $open = [];
        $closed = [];
        $t0 = null;

        foreach ($lines as $line) {
            $stamp = $this->seconds($line);

            if ($stamp === null) {
                continue;
            }

            $t0 ??= $stamp;
            $t = round($stamp - $t0, 2);
            $body = explode('  ', $line, 2)[1] ?? '';
            $event = strtok($body, ',');

            if ($event === false) {
                continue;
            }

            $isDamage = in_array($event, self::DAMAGE_EVENTS, true);

            if (! $isDamage && ! in_array($event, ['SPELL_CAST_SUCCESS', 'SPELL_AURA_APPLIED', 'SPELL_AURA_REMOVED', 'SPELL_AURA_BROKEN_SPELL', 'UNIT_DIED'], true)) {
                continue;
            }

            $f = str_getcsv($body, ',', '"', '\\');
            $src = $f[1] ?? '';
            $dst = $f[5] ?? '';
            $spellId = (int) ($f[9] ?? 0);
            $spellName = (string) ($f[10] ?? '');

            if ($event === 'UNIT_DIED') {
                // The trailing field is `unconsciousOnDeath`: 1 is a feign, 0 a real death.
                if (array_key_exists($dst, $roster) && (string) end($f) === '0') {
                    $deaths[] = ['t' => $t, 'who' => $dst];
                }

                continue;
            }

            if ($event === 'SPELL_CAST_SUCCESS') {
                if (! array_key_exists($src, $roster)) {
                    continue;
                }

                if (! isset($cooldowns[$spellId])) {
                    continue;
                }

                // One press can log twice (Power Infusion on self and on an ally is the common
                // case). Counting it twice inflates how much a side committed.
                $last = end($commitments);

                if ($last !== false && $last['who'] === $src && $last['spell'] === $spellName && $t - $last['t'] < 1.0) {
                    continue;
                }

                // An aliased cast soon after the same press: an impact or a tick, not a new press.
                $alias = array_key_exists($spellId, $this->aliasAs);
                if ($alias && $t - ($lastByName["{$src}|{$spellName}"] ?? -INF) < self::ALIAS_REPEAT) {
                    continue;
                }
                $lastByName["{$src}|{$spellName}"] = $t;

                $commitments[] = [
                    't' => $t, 'who' => $src, 'spell' => $spellName, 'spellId' => $spellId,
                    'cooldown' => (float) $cooldowns[$spellId],
                    'kind' => $this->kindOf($spellName, $spellId, $classification)
                        ?? ($alias && $this->aliasAs[$spellId] ? $this->kindOf($spellName, $this->aliasAs[$spellId], $classification) : null)
                        ?? 'cooldown',
                ];

                continue;
            }

            if ($event === 'SPELL_AURA_APPLIED') {
                if (array_key_exists($dst, $roster) && isset($cc[$spellId]) && ! in_array($spellId, self::AURA_IS_NOT_THE_CONTROL, true)) {
                    $open["{$dst}|{$spellId}"] = ['t' => $t, 'by' => $src, 'spell' => $spellName];
                }

                continue;
            }

            // Who ended it early, and with what (version 19). The log writes this for a spell or a tick
            // and for nothing else: a melee swing that breaks control leaves no line of its own, so
            // those stay unbroken here rather than guessed from a swing landing near the end. It can
            // come either side of the aura's removal, so it goes on the span open or just closed.
            if ($event === 'SPELL_AURA_BROKEN_SPELL') {
                $key = "{$dst}|{$spellId}";
                $broke = ['src' => $src, 'spell' => (string) ($f[13] ?? '')];

                if (isset($open[$key])) {
                    $open[$key]['broke'] = $broke;
                } elseif (isset($closed[$key]) && $t - $control[$closed[$key]]['to'] < 0.3) {
                    $control[$closed[$key]]['broke'] = $broke;
                }

                continue;
            }

            if ($event === 'SPELL_AURA_REMOVED') {
                $key = "{$dst}|{$spellId}";

                if (! isset($open[$key])) {
                    continue;
                }

                $control[] = [
                    'on' => $dst, 'by' => $open[$key]['by'], 'spell' => $this->controlAuras()[$spellId]['as'] ?? $spellName,
                    'dr' => $cc[$spellId], 'from' => $open[$key]['t'], 'to' => $t, 'broke' => $open[$key]['broke'] ?? null,
                ];
                $closed[$key] = array_key_last($control);
                unset($open[$key]);

                continue;
            }

            $isSwing = str_starts_with($event, 'SWING');
            $amount = $f[count($f) - ($isSwing ? 10 : 11)] ?? null;

            if (! is_numeric($amount) || ! array_key_exists($dst, $roster)) {
                continue;
            }

            // Self-damage is not output. A health-cost ability otherwise counts toward its own
            // team's damage and puts a peak on the wrong side of the scoreboard.
            if ($src !== $dst) {
                $damage[] = ['t' => $t, 'src' => $src, 'dst' => $dst, 'amount' => (int) $amount];
            }

            // The advanced-parameter block names its unit, and on these lines that is the event's
            // TARGET, so currentHP/maxHP there is the victim's: a health curve read straight off the
            // log. SWING_DAMAGE is the exception: all 10,670 lines of 60 logs carry the ATTACKER,
            // usually a pet at full health, which put false 100s in the curve until version 19.
            $base = $isSwing ? 9 : 12;
            $current = $f[$base + 2] ?? null;
            $max = $f[$base + 3] ?? null;

            if (($f[$base] ?? '') === $dst && is_numeric($current) && is_numeric($max) && $max > 0) {
                $health[$dst][] = ['t' => $t, 'pct' => round(100 * $current / $max, 1)];
            }
        }

        return compact('commitments', 'damage', 'health', 'control', 'deaths');
    }

    /** offensive / defensive / mixed, or null when the classification has never seen it. */
    private function kindOf(string $name, int $spellId, array $classification): ?string
    {
        $entry = $classification['bySpellId'][$spellId]
            ?? $classification['byName'][strtolower($name)]
            ?? null;

        if ($entry === null) {
            return null;
        }

        $offensive = (bool) ($entry['offensive'] ?? false);
        $defensive = (bool) ($entry['defensive'] ?? false);

        return match (true) {
            $offensive && $defensive => 'mixed',
            $offensive => 'offensive',
            $defensive => 'defensive',
            default => null,
        };
    }

    // ------------------------------------------------------------------ clustering

    /** @return array<int, array<int, array>> */
    private function cluster(array $commitments): array
    {
        usort($commitments, fn ($a, $b) => $a['t'] <=> $b['t']);

        $clusters = [];
        $current = [];

        foreach ($commitments as $c) {
            if ($current !== [] && $c['t'] - end($current)['t'] > self::MOMENT_GAP_SECONDS) {
                $clusters[] = $current;
                $current = [];
            }

            $current[] = $c;
        }

        if ($current !== []) {
            $clusters[] = $current;
        }

        return $clusters;
    }

    // ------------------------------------------------------------------ describing

    private function describe(array $cluster, array $timeline, array $roster): array
    {
        $from = $cluster[0]['t'];
        $to = end($cluster)['t'] + self::MOMENT_TAIL_SECONDS;

        // Who spent what, per side — every commitment inside the window, not just the anchors
        // that defined it, because the supporting presses are what make the shape readable.
        $committed = [];

        $inside = array_values(array_filter(
            $timeline['commitments'],
            fn ($c) => $c['t'] >= $from && $c['t'] <= $to
        ));

        foreach ($inside as $c) {
            $side = $roster[$c['who']]['side'];
            $committed[$side][] = [
                'at' => round($c['t'] - $from, 1),
                'who' => $roster[$c['who']]['name'],
                'spell' => $c['spell'],
                'kind' => $c['kind'],
            ];
        }

        // Damage inside the window, by attacker side and by victim.
        $dealt = [];
        $taken = [];

        foreach ($timeline['damage'] as $d) {
            if ($d['t'] < $from || $d['t'] > $to) {
                continue;
            }

            $dealt[$roster[$d['src']]['side'] ?? 'other'] = ($dealt[$roster[$d['src']]['side'] ?? 'other'] ?? 0) + $d['amount'];
            $taken[$d['dst']] = ($taken[$d['dst']] ?? 0) + $d['amount'];
        }

        arsort($taken);
        $primary = array_key_first($taken);

        // The pressured player's health across the window.
        $pressure = null;

        if ($primary !== null) {
            $points = array_values(array_filter(
                $timeline['health'][$primary] ?? [],
                fn ($p) => $p['t'] >= $from && $p['t'] <= $to
            ));

            if ($points !== []) {
                $pressure = [
                    'who' => $roster[$primary]['name'],
                    'spec' => $roster[$primary]['spec'],
                    'side' => $roster[$primary]['side'],
                    'from' => $points[0]['pct'],
                    'low' => min(array_column($points, 'pct')),
                    'damageTaken' => $taken[$primary],
                ];
            }
        }

        // Control on a healer, and whether the caster's own team removed it.
        $onHealer = [];

        foreach ($timeline['control'] as $c) {
            if ($c['from'] > $to || $c['to'] < $from || ! ($roster[$c['on']]['healer'] ?? false)) {
                continue;
            }

            // A totem or a pet can apply control — Capacitor Totem is the common one — and it is
            // not in the roster, so there is no side to attribute it to. Without a side there is
            // no such thing as "the caster's own damage", so the break attribution is skipped
            // rather than guessed. Before this guard, an unknown caster matched every other
            // unknown damage source and the name lookup threw.
            $casterSide = $roster[$c['by']]['side'] ?? null;
            $brokenBy = [];

            if ($casterSide !== null && in_array($c['dr'], self::BREAKABLE, true)) {
                foreach ($timeline['damage'] as $d) {
                    if ($d['dst'] !== $c['on'] || $d['t'] <= $c['from'] + 0.05 || $d['t'] >= $c['to']) {
                        continue;
                    }
                    if (! isset($roster[$d['src']]) || $roster[$d['src']]['side'] !== $casterSide) {
                        continue;
                    }
                    $brokenBy[$roster[$d['src']]['name']] = true;
                }
            }

            $onHealer[] = [
                'on' => $roster[$c['on']]['name'],
                'by' => $roster[$c['by']]['name'] ?? 'a pet or totem',
                'bySide' => $casterSide,
                'spell' => $c['spell'],
                'dr' => $c['dr'],
                'held' => round($c['to'] - $c['from'], 1),
                // Named rather than a boolean: "your own Shadow Word: Pain" is the actionable part.
                'brokenBy' => array_keys($brokenBy),
            ];
        }

        $deaths = [];

        foreach ($timeline['deaths'] as $d) {
            if ($d['t'] >= $from && $d['t'] <= $to) {
                $deaths[] = $roster[$d['who']]['name'];
            }
        }

        $sidesCommitting = array_keys($committed);

        return [
            'from' => round($from, 1),
            'to' => round($to, 1),
            'seconds' => round($to - $from, 1),
            'kind' => count($sidesCommitting) > 1 ? 'trade' : 'one-sided',
            'committed' => $committed,
            'damageBySide' => $dealt,
            'pressure' => $pressure,
            'controlOnHealer' => $onHealer,
            'deaths' => $deaths,
        ];
    }

    // ------------------------------------------------------------------ support

    private function cooldowns(): array
    {
        if ($this->cooldowns !== null) {
            return $this->cooldowns;
        }

        // Across requests too: each uploaded round is measured in a request of its own (SpellDataCache).
        $dir = base_path('data/arena-logs/spell-classification');
        $both = SpellDataCache::remember('moment-cooldowns', [__FILE__, "{$dir}/short-defensives.json", "{$dir}/cast-aliases.json"],
            fn () => $this->loadCooldowns());
        $this->aliasAs = $both['aliasAs'];

        return $this->cooldowns = $both['map'];
    }

    /** @return array{map: array<int, float>, aliasAs: array<int, ?int>} */
    private function loadCooldowns(): array
    {
        $aliasAs = [];
        $patch = Patch::where('is_current', true)->value('id');
        $map = Spell::query()
            ->where('patch_id', $patch)
            ->where('cooldown_seconds', '>=', self::MIN_COOLDOWN_SECONDS)
            ->pluck('cooldown_seconds', 'spell_id')
            ->all();

        // A few SHORT DEFENSIVES matter too. Feint (15s) and Crimson Vial (30s) are answers a player
        // holds for a go, and under the 45s floor they were missing from every death read, overlap
        // and defensive count (the tag audit, 2026-10-04: Feint at 49 deaths). They come in by name
        // from a curated list, NOT by a lower floor for every defensive: that was tried the same
        // day and brought in Blink and the Mage barriers, pressed every time they are back, which
        // took one game's defensive count from 11 to 48.
        $names = array_column(json_decode((string) @file_get_contents(base_path('data/arena-logs/spell-classification/short-defensives.json')), true) ?: [], 'name');
        if ($names) {
            Spell::query()
                ->where('patch_id', $patch)
                ->where('cooldown_seconds', '>=', self::DEFENSIVE_FLOOR)
                ->where('cooldown_seconds', '<', self::MIN_COOLDOWN_SECONDS)
                ->get(['spell_id', 'name', 'cooldown_seconds'])
                ->each(function ($s) use (&$map, $names) {
                    if (in_array($s->display_name, $names, true)) {
                        $map[$s->spell_id] = $s->cooldown_seconds;
                    }
                });
        }

        // CAST IDS THE SPELL DATA HAS NO COOLDOWN FOR. A classified cooldown is sometimes cast under
        // a copy of the spell with no cooldown in the data, or one the data lacks: Radiant Glory's
        // Avenging Wrath (cast by every Wake of Ashes, 833 of 897 Ret wings on 2026-10-08), Havoc's
        // Metamorphosis, a talented Anti-Magic Shell, Smoke Bomb. They come in by a curated list
        // (cast-aliases.json, found with tools/match-review/hiddencds.php) with the cooldown of the
        // copy that has one, never by matching names: a name's copies include channel ticks and
        // landings (Divine Hymn, Heroic Leap) that are not presses.
        $aliases = json_decode((string) @file_get_contents(base_path('data/arena-logs/spell-classification/cast-aliases.json')), true)['aliases'] ?? [];
        if ($aliases) {
            $cds = Spell::query()->where('patch_id', $patch)
                ->whereIn('spell_id', array_map(fn ($a) => $a['cooldownOf'] ?? $a['as'], $aliases))
                ->pluck('cooldown_seconds', 'spell_id');
            foreach ($aliases as $a) {
                $cd = $cds[$a['cooldownOf'] ?? $a['as']] ?? null;
                if ($cd > 0) {
                    $map[$a['castId']] = $cd;
                    $aliasAs[$a['castId']] = $a['as'] ?? null;
                }
            }
        }

        return ['map' => $map, 'aliasAs' => $aliasAs];
    }

    /** spell_id => dr_category for the current patch. Public for RoundAnalysisService. */
    public function crowdControl(): array
    {
        return $this->crowdControl ??= SpellDataCache::remember('moment-cc', [__FILE__, base_path(self::CONTROL_AURAS)], fn () => Spell::query()
            ->where('patch_id', Patch::where('is_current', true)->value('id'))
            ->whereNotNull('dr_category')
            ->pluck('dr_category', 'spell_id')
            ->all() + array_map(fn ($a) => $a['dr'], $this->controlAuras()));
    }

    /**
     * Crowd control the log writes under an aura of its own, by aura id: Chimaeral Sting's silence
     * is Spider Venom (control-auras.json, whose header says why it is not a spell row).
     *
     * @return array<int, array{dr: string, as: string}>
     */
    private function controlAuras(): array
    {
        return $this->controlAuras ??= collect(json_decode((string) @file_get_contents(base_path(self::CONTROL_AURAS)), true)['auras'] ?? [])
            ->keyBy('auraId')->all();
    }

    /**
     * Crowd control by the button's own spell id, for anything matching control to a spell by NAME.
     * Without control-auras.json: Unstable Affliction's silence on a dispeller has the name of the
     * Warlock's main damage button, which is not control.
     *
     * @return array<int, string>
     */
    public function pressedControl(): array
    {
        return array_diff_key($this->crowdControl(), $this->controlAuras());
    }

    /**
     * Control that shares diminishing returns with nothing, by the name the timeline gives it.
     *
     * @return array<string, true>
     */
    public function undiminished(): array
    {
        return collect($this->controlAuras())->filter(fn ($a) => ($a['diminishes'] ?? true) === false)
            ->mapWithKeys(fn ($a) => [$a['as'] => true])->all();
    }

    /** WoW stamps `M/D/YYYY HH:MM:SS.ssss` with no zone; only the difference matters here. */
    private function seconds(string $line): ?float
    {
        if (! preg_match('#^(\d+)/(\d+)/(\d+) (\d+):(\d+):(\d+)\.(\d+)#', $line, $m)) {
            return null;
        }

        return mktime((int) $m[4], (int) $m[5], (int) $m[6], (int) $m[1], (int) $m[2], (int) $m[3])
            + (float) ('0.'.$m[7]);
    }
}
