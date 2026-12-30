<?php

namespace App\Http\Services;

use App\Support\ActiveTime;
use App\Support\KickPriorities;

/**
 * One arena round, measured the way match-review-operations.md defines, for any player.
 *
 * Run at upload, while the raw log is still in hand: an uploaded round's text is discarded straight
 * after it is derived, so anything not measured HERE can never be recovered without the player
 * uploading the game again. What it returns is stored in `arena_rounds.payload['analysis']` and
 * combined across games by MatchAnalysisService.
 *
 * THIS IS THE PRODUCT DEFINITION of the measures `tools/match-review/killread.php` was built to
 * explore (2026-09-28): the same go, drain, kill read, peak burst, timing, overcommitment, overlap
 * and kick measures, with the definitions that research settled. The research script can keep
 * changing; this is what a player's page is built from, so a change here is a change to every
 * player's analysis and needs a test.
 *
 * "US" IS THE LOGGING PLAYER'S SIDE: `reaction` as the log's writer saw it, never an arena team id
 * (CLAUDE.md rule 12). So it works for whoever uploads, with no names anywhere in the code.
 */
class RoundAnalysisService
{
    /**
     * Bumped when a measure's definition or the stored shape changes, so stored analyses can be told
     * apart. 2 (2026-09-29): each go keeps its links, the defensives it forced and its burst as
     * structured rows (who, what, when, on whom), so a go can be drawn with icons like a guide.
     * 3 (2026-09-29): who applied each overlapping defensive, who spent each defensive outside the
     * enemy's goes, and whose CC was on their healer during each burst — so a loss's mistakes can
     * be owned by the player whose button it was ("Where the losses came from").
     * 4 (2026-09-30): the Garrote bleed is no longer read as a silence (see
     * ArenaMomentService::AURA_IS_NOT_THE_CONTROL). Every lockout figure in a game against a Rogue
     * who pressed Garrote was too high before this: an analysis stored at 3 or lower from such a
     * game overstates it and can call a healer locked out at a death when they were not.
     * 5 (2026-10-02): `breakdown` (each player's damage, healing and absorbs by ability, and time
     * not pressing anything) and `checks` (offensive cooldowns left ready, defensives put on an
     * immune teammate). Older analyses simply lack both; nothing else changed.
     * 6 (2026-10-03): `dispels` (every friendly dispel of a debuff: who took what off whom),
     * `debuffs` (each player's debuffs from the other side, merged per name, so the chance to
     * dispel can be measured against what any dispel was seen removing), and `cover` on every go
     * (the defending side's damage defensives back as it started, cooldowns resolved from each
     * player's own talents: CooldownLedgerService). Older analyses lack all three.
     * 7 (2026-10-03): each of our deaths carries `answers`, the answer sheet for the go that killed
     * (withAnswers()), and each defensive row `beforeLockout`.
     * 8 (2026-10-04): spells used both ways are classified per press (classifyContextual()), the
     * timeline takes defensive-tagged cooldowns down to 15s (ArenaMomentService), and the
     * classification gained Alter Time, Intervene and Leap of Faith as defensives and five main
     * offensive cooldowns, and lost eleven heals on a rotation. Every defensive count, overlap and
     * go can differ from version 7.
     * 9 (2026-10-04): each defensive row says whether it was needed (warrant()): whom it went on,
     * their health and time to live, warrant.php's reasons, and `needed`.
     * 10 (2026-10-06): `habits` per player (habits()): presses per ability, seconds free to act,
     * single-target control and kicks cast on someone other than the player's damage target (what a
     * focus or arena macro is for), how often a pet hits its owner's target, and for the logging
     * player alone (the only one whose failures WoW writes) every failed cast by Blizzard's reason:
     * out of range, not in line of sight, facing, cast while moving, trinket not ready... They feed
     * the per-game basics, the macro and positioning tips, and the norms every player is compared
     * with (wow:population).
     * 11 (2026-10-08): cooldowns cast under an id the spell data has no cooldown for now enter the
     * timeline (cast-aliases.json): Radiant Glory's Avenging Wrath from every Wake of Ashes (833 of
     * 897 Ret wings were missing from every go), Havoc's Metamorphosis, a talented Anti-Magic Shell,
     * Smoke Bomb, Ultimate Sacrifice, The Hunt's impact, Wailing Arrow, Doom Winds. And three spells
     * tagged from the audit: Aura Mastery (defensive), Breath of Eons and Predator's Wake
     * (offensive). Ret, Havoc, Death Knight and Rogue goes and defensive counts can all differ.
     * 12 (2026-10-10): the situation each go met, for judging a defensive choice against goes like
     * it (tools/match-review/decisions.php): `cover.answers` lists every answer of the defending
     * side by owner, cooldown, whether it was back and whether its owner was locked out as the go
     * started; `targetHp` is the go's target's health then; each player carries their median item
     * level and PvP talents from COMBATANT_INFO.
     * 13 (2026-10-11): each death's last ten seconds of damage by ability as well as by player
     * (`deaths[].abilities`), for the card's "How it ended".
     * 14 (2026-10-12): each death's health a second at a time through the go that killed
     * (`deaths[].hp`, at most HP_SPAN seconds) and their healer's lockout in it (`healerLocked`), and
     * the last ten seconds' damage split physical against magic (`schools`), for which defensives fit.
     * 15 (2026-10-16): each player's `habits.priority` (priorityKicks()): the other side's casts worth
     * an interrupt (data/kick-priorities, high and medium, only casts the archive has seen stopped)
     * begun while the player was alive, not locked out and had their kick ready, and what became of
     * each: they stopped it, a teammate did, it went through, or it was cancelled. A chance also
     * needs the cast begun within the kick's range (the spell data's, plus REACH_SLACK), judged from
     * both players' positions in the log (docs/combat-log-ingest.md); a cast beyond it is `far`, one
     * with either player unplaced is `unplaced`, and neither counts. Interrupts also keep the
     * stopped spell's id.
     * 16 (2026-10-17): `timeline`, the building blocks of moments (GameMomentsService) and of the
     * "why" on the Improve page, read when a page is drawn so either can change without measuring
     * again (timeline()): every player's casts (time, spell, the player it went on), each player's
     * health a second at a time from damage and heal events, every crowd control span, and every
     * defensive buff span on a player (tagged defensive and not also offensive, 2s or longer).
     * 17 (2026-10-28): the breakdown's damage is counted as WoW's meter counts it (breakdown()): the
     * part of each hit a shield took, hits a shield took whole, and damage onto the other team's
     * pets, totems and summons. Damage totals, by round and in the population norms, read higher
     * than version 16, most against a Disc Priest. Every other measure is unchanged.
     * 19 (2026-11-02): every hit on a dying player through the go that killed them (`deaths[].hits`,
     * hitsOn()): who, what, how much, what a shield took, crits, their health after it. Until now
     * the hits were added up and let go, so a card could not draw one. `timeline.control` says who
     * broke a crowd control and with what. And the health curve stops reading SWING_DAMAGE lines,
     * which carry the attacker's health, so falls and go health can differ from version 18.
     */
    public const VERSION = 19;

    /** A priority cast is taken as stopped or finished when that happens this long after it began. */
    private const CAST_WINDOW = 3.5;

    /**
     * Yards added to a kick's range when judging reach: two bodies and a sample's error. Psychic
     * Scream's 8-yard fear landed 90% within 8.6 yards of the priest (combat-log-ingest.md).
     */
    private const REACH_SLACK = 3.0;

    /** A position is used only if sampled this close in time to the moment it is asked about. */
    private const PLACE_AGE = 1.0;

    /** The longest stretch of a death's health line, in seconds. */
    private const HP_SPAN = 30.0;

    /** A defensive pressed this long or less before its owner was locked out went in before the chance was lost. */
    private const BEFORE_LOCKOUT = 4.0;

    /** Crowd control that takes a player out: a slow or root does not stop a healer healing. */
    public const LOCKOUT = ['Stun', 'Silence', 'Disorient', 'Incapacitate'];

    /** Shortest cooldown a talent joins a kit at. Under these it is rotation (Barbed Shot, Haunt), or a heal on one. */
    private const KIT_FLOOR = ['offensive' => 20, 'answers' => 30, 'control' => 15];

    private ?array $controlByName = null;

    private ?array $pressedBySpec = null;

    /** A link within this long of the chain's end makes a good go. */
    private const TIGHT_LINK = 5.0;

    /** A link this far still joins, but only through an offensive cooldown: a bad go. */
    private const LOOSE_LINK = 10.0;

    /** An offensive cast counts as "ending" this long after it is pressed, for linking. */
    private const OFFENSIVE_HOLD = 5.0;

    /** A go's window runs this long past its last offensive cooldown. */
    private const GO_TAIL = 15.0;

    /** A go "converts" if a kill lands in its window or this long after it. */
    private const KILL_LATER = 30.0;

    /** The burst window: the 6s of a go with the most damage from its DPS. */
    private const PEAK = 6.0;

    private const DAMAGE_EVENTS = ['SPELL_DAMAGE', 'SPELL_PERIODIC_DAMAGE', 'RANGE_DAMAGE', 'SWING_DAMAGE_LANDED'];

    /** A gap between two casts longer than this counts as not pressing anything (specread.php's GAP). */
    private const IDLE_GAP = 2.5;

    /**
     * Full immunities: a damage reduction or absorb put on top of one of these removes nothing.
     * Blessing of Protection (physical) and Cloak of Shadows (magic) are partial, so they are not here.
     */
    private const IMMUNITIES = ['Ice Block', 'Divine Shield', 'Aspect of the Turtle', 'Netherwalk'];

    public function __construct(private ArenaMomentService $moments, private ArenaLogService $arena, private CooldownLedgerService $ledger) {}

    /**
     * @param  array<int, string>  $lines  one round's raw log lines
     * @param  array  $metadata  that round's derived metadata
     */
    public function analyse(array $lines, array $metadata): ?array
    {
        $roster = $this->moments->roster($metadata);

        if (count($roster) < 2) {
            return null;
        }

        // The logging player: affiliation 1 in the metadata. Their `reaction` is our side.
        $logger = collect($metadata['units'] ?? [])->first(fn ($u) => (int) ($u['affiliation'] ?? 0) === 1 && isset($roster[$u['id']]));
        $us = $logger ? $roster[$logger['id']]['side'] : 1;
        $sideOf = fn (?string $guid) => $guid !== null && isset($roster[$guid]) ? ($roster[$guid]['side'] === $us ? 'us' : 'them') : null;

        $tl = $this->moments->readTimeline($lines, $roster);
        $ccMap = $this->moments->crowdControl();

        foreach ($tl['commitments'] as &$c) {
            $c['cat'] = in_array($c['kind'], ['offensive', 'mixed', 'defensive'], true) ? $c['kind']
                : (isset($ccMap[$c['spellId']]) ? 'control' : 'utility');
        }
        unset($c);

        [$dmg, $owner, $buffs, $interrupts, $end, $heals, $absorbs, $casts, $swingOnly, $dispelEvents, $debuffSpans, $named, $failed, $starts, $pos, $meter] = $this->secondPass($lines, $roster);
        $this->classifyContextual($tl, $dmg, $sideOf);
        $credit = function (string $src) use ($roster, $owner) {
            for ($i = 0; $i < 3 && ! isset($roster[$src]) && isset($owner[$src]); $i++) {
                $src = $owner[$src];
            }

            return $src;
        };

        $healers = [];
        foreach ($roster as $g => $r) {
            if ($r['healer']) {
                $healers[$sideOf($g)] = $g;
            }
        }

        // Lockout per player, merged so a stun under a silence counts once.
        $locked = [];
        foreach ($roster as $g => $r) {
            $locked[$g] = $this->union(array_map(fn ($c) => [$c['from'], $c['to']],
                array_filter($tl['control'], fn ($c) => $c['on'] === $g && in_array($c['dr'], self::LOCKOUT, true))));
        }

        $deaths = array_values(array_map(fn ($d) => $d + ['side' => $sideOf($d['who'])], $tl['deaths']));
        $firstDeath = $deaths[0]['t'] ?? INF;
        $goes = $this->goes($tl, $roster, $sideOf, $credit, $healers, $dmg);

        $goRows = [];
        foreach ($goes as $side => $list) {
            $other = $side === 'us' ? 'them' : 'us';
            foreach ($list as $go) {
                $goRows[] = $this->describeGo($go, $side, $other, $tl, $deaths, $locked, $healers, $roster, $sideOf, $credit, $dmg, $interrupts, $goes);
            }
        }

        // The defending side's damage defensives back as each go started (the cooldown ledger), and
        // each player's gear and PvP talents read on the way.
        $kit = [];
        $pressedBy = [];
        foreach ($named as $c) {
            $pressedBy[$c['src']][$c['spell']] = true;
        }
        $cover = $this->cover($lines, $metadata, $roster, $sideOf, $tl, $kit, $pressedBy);
        $health = [];
        foreach ($dmg as $x) {
            if ($x['hpAfter'] !== null) {
                $health[$x['dst']][] = [$x['t'], $x['hpAfter']];
            }
        }
        foreach ($goRows as &$row) {
            $from = (float) $row['from'];
            $row['cover'] = $cover ? $cover($row['side'] === 'us' ? 'them' : 'us', $from) : null;
            if ($row['cover']) {
                // An answer whose owner was locked out as the go started could not be pressed then.
                foreach ($row['cover']['answers'] as &$ans) {
                    $ans['locked'] = collect($locked[$ans['who']] ?? [])->contains(fn ($iv) => $from >= $iv[0] && $from <= $iv[1]);
                }
                unset($ans);
            }
            $hp = null;
            foreach ($health[$row['target'] ?? ''] ?? [] as $h) {
                if ($h[0] > $from) {
                    break;
                }
                $hp = $h[1];
            }
            // Null when the target had taken no damage yet: as good as full.
            $row['targetHp'] = $hp;
        }
        unset($row);

        // Busy and idle time, and a shuffle round's end at its first death, read the one way every
        // stored round is read (ActiveTime), so a new round and a corrected old one agree.
        return ActiveTime::correct([
            'version' => self::VERSION,
            'won' => (int) ($metadata['result'] ?? 0) === 3,
            'mmr' => $this->mmr($end, $metadata),
            'players' => $this->players($metadata, $roster, $sideOf, $logger['id'] ?? null, $kit),
            'goes' => $goRows,
            'deaths' => $this->withAnswers(
                array_map(fn ($d) => $this->killRead($d, $tl, $dmg, $locked, $healers, $roster, $sideOf, $credit, $goes, array_merge($swingOnly, $meter)), $deaths),
                $lines, $metadata, $sideOf, $credit, $named, $failed, $locked, $goes,
            ),
            'defensives' => $this->warrant($this->defensives($tl, $sideOf, $goes, $firstDeath, $roster, $locked),
                $named, $dmg, $locked, $healers, $tl, $sideOf, $credit),
            'overlaps' => $this->overlaps($tl, $buffs, $sideOf, $firstDeath),
            'kicks' => $this->kicks($interrupts, $sideOf, $credit, $healers, $goes),
            'lockout' => array_map(fn ($iv) => round($this->len($iv), 1), $locked),
            'breakdown' => $this->breakdown($roster, $sideOf, $credit, array_merge($dmg, $swingOnly), $meter, $heals, $absorbs, $casts, $locked, $deaths, $metadata),
            'taken' => $this->damageTaken(array_merge($dmg, $swingOnly, $meter), $sideOf, $credit),
            'checks' => $this->checks($tl, $roster, $sideOf, $deaths, $metadata, $this->overlaps($tl, $buffs, $sideOf, $firstDeath)),
            'dispels' => $this->dispels($dispelEvents, $sideOf, $credit),
            'debuffs' => $this->debuffs($debuffSpans, $sideOf, $credit),
            'timeline' => $this->timeline($named, $roster, $tl, $buffs, $heals, $credit, $interrupts, $ccMap),
            'habits' => $this->priorityKicks(
                $this->habits($roster, $sideOf, $credit, $named, $dmg, $interrupts, $failed, $locked, $deaths, $metadata, $ccMap),
                $metadata, $sideOf, $credit, $starts, $named, $interrupts, $locked, $deaths, $pos,
            ),
            'positions' => $this->positions($pos),
        ], $metadata['startInfo']['bracket'] ?? null);
    }

    /**
     * Where each player stood, a point a second (2026-12-16): the first placing in each second, to a
     * tenth of a yard. Drawn on the game card's Map tab over the arena's floor (data/arena-layouts).
     * About 15 KB a round; left out of the slim copy (RoundSlim), since only a game's own card reads it.
     * Added without a VERSION bump, so rounds measured before it have none.
     *
     * @return array<string, list<array{0: float, 1: float, 2: float}>>
     */
    private function positions(array $pos): array
    {
        $out = [];
        foreach ($pos as $guid => $list) {
            usort($list, fn ($a, $b) => $a[0] <=> $b[0]);
            $last = -1;
            foreach ($list as [$t, $x, $y]) {
                if ((int) floor($t) > $last && ($x != 0.0 || $y != 0.0)) {
                    $last = (int) floor($t);
                    $out[$guid][] = [round($t, 1), round($x, 1), round($y, 1)];
                }
            }
        }

        return $out;
    }

    // ------------------------------------------------------------------ spells used both ways

    /** @var array<string, true>|null names read per press, from contextual-cooldowns.json */
    private ?array $contextual = null;

    /**
     * Spells used both ways (Vanish, Mass Invisibility, Master's Call...) are classified per press,
     * not per spell (version 8). A single tag is wrong for half their presses: the tag audit
     * (tools/match-review/tagaudit.php, 2026-10-04) found each going out defensively in about half
     * and offensively in about a third.
     *
     * A press is DEFENSIVE when its presser was in danger (35% health or lower, or lost 25% in the
     * 3s before) or the other team was in a go (an offensive cooldown of theirs in the 10s before)
     * and their own was not (none of their team's within 5s). Otherwise it is UTILITY, and counts
     * as neither a defensive nor the start of a go. The list is data, not code:
     * data/arena-logs/spell-classification/contextual-cooldowns.json.
     */
    private function classifyContextual(array &$tl, array $dmg, callable $sideOf): void
    {
        $this->contextual ??= array_fill_keys(array_column(
            json_decode((string) @file_get_contents(base_path('data/arena-logs/spell-classification/contextual-cooldowns.json')), true) ?: [], 'name'), true);
        if (! $this->contextual) {
            return;
        }

        $hp = [];
        foreach ($dmg as $x) {
            if ($x['hpAfter'] !== null) {
                $hp[$x['dst']][] = [$x['t'], $x['hpAfter']];
            }
        }
        $hpAt = function (string $who, float $t) use ($hp) {
            $last = null;
            foreach ($hp[$who] ?? [] as [$x, $p]) {
                if ($x > $t) {
                    break;
                }
                $last = $p;
            }

            return $last;
        };
        $offensive = [];
        foreach ($tl['commitments'] as $c) {
            if (in_array($c['cat'], ['offensive', 'mixed'], true) && ! isset($this->contextual[$c['spell']])) {
                $offensive[$sideOf($c['who'])][] = (float) $c['t'];
            }
        }

        foreach ($tl['commitments'] as &$c) {
            if (! isset($this->contextual[$c['spell']])) {
                continue;
            }
            $t = (float) $c['t'];
            $side = $sideOf($c['who']);
            $now = $hpAt($c['who'], $t);
            $before = $hpAt($c['who'], $t - 3);
            $danger = $now !== null && ($now <= 35 || ($before !== null && $before - $now >= 25));
            $theirGo = collect($offensive[$side === 'us' ? 'them' : 'us'] ?? [])->contains(fn ($x) => $x <= $t && $x >= $t - 10);
            $ourGo = collect($offensive[$side] ?? [])->contains(fn ($x) => abs($x - $t) <= 5);
            $c['cat'] = $danger || ($theirGo && ! $ourGo) ? 'defensive' : 'utility';
            $c['contextual'] = true;
        }
        unset($c);
    }

    // ------------------------------------------------------------------ dispels and the ledger

    /**
     * Every dispel that took a debuff off a teammate (or yourself). Enemy-side dispels of buffs
     * (Mass Dispel, Purge) are a different job and are not kept.
     *
     * @return array<int, array{t: float, by: string, on: string, spell: string, removed: string}>
     */
    private function dispels(array $events, callable $sideOf, callable $credit): array
    {
        $out = [];
        foreach ($events as $e) {
            $by = $credit($e['src']);
            if ($e['type'] !== 'DEBUFF' || $sideOf($by) === null || $sideOf($by) !== $sideOf($e['dst'])) {
                continue;
            }
            $out[] = ['t' => $e['t'], 'by' => $by, 'on' => $e['dst'], 'spell' => $e['spell'], 'removed' => $e['removed']];
        }

        return $out;
    }

    /**
     * Each player's debuffs from the other side, merged per debuff name. What could have been
     * dispelled is decided later, against what any dispel was SEEN removing across stored games:
     * the spell data has no dispel type.
     *
     * @return array<string, array<int, array{0: string, 1: float, 2: float}>> guid => [name, from, to]
     */
    private function debuffs(array $spans, callable $sideOf, callable $credit): array
    {
        $byName = [];
        foreach ($spans as $s) {
            $src = $sideOf($credit($s['src']));
            if ($src === null || $src === $sideOf($s['dst'])) {
                continue;
            }
            $byName[$s['dst']][$s['name']][] = [$s['from'], $s['to']];
        }

        $out = [];
        foreach ($byName as $guid => $names) {
            foreach ($names as $name => $iv) {
                foreach ($this->union($iv) as [$from, $to]) {
                    $out[$guid][] = [$name, round($from, 1), round($to, 1)];
                }
            }
        }

        return $out;
    }

    /**
     * Version 16: what moments and the Improve page's "why" are read from when a page is drawn.
     *  - casts: guid => [[t, spell, the player it went on or null], ...], every successful cast;
     *    one press logged twice in the same tenth of a second (on self and on an ally) kept once.
     *  - hp: guid => [health % at second 0, 1, 2, ...], the last reading from a damage or heal event
     *    (full until the first), 0 from their death on.
     *  - control: [[on, by, spell, dr, from, to], ...], every crowd control span (ArenaMomentService),
     *    credited to the player behind a pet.
     *  - defUp: [[on, by, spell, from, to], ...], every buff on a player the classification calls only
     *    defensive and that lasted 2s or more (a proc or a one-tick shield is not a defensive window).
     */
    private function timeline(array $named, array $roster, array $tl, array $buffs, array $heals, callable $credit, array $interrupts = [], array $ccMap = []): array
    {
        $casts = [];
        $seen = [];
        foreach ($named as $c) {
            if (! isset($roster[$c['src']])) {
                continue;
            }
            $t = round($c['t'], 1);
            $key = $c['src'].'|'.$c['spell'].'|'.$t;
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $casts[$c['src']][] = [$t, $c['spell'], isset($roster[$c['dst']]) ? $c['dst'] : null];
        }

        // Health readings per player, from damage (readTimeline) and heals, in time order.
        $readings = [];
        foreach ($tl['health'] as $g => $pts) {
            foreach ($pts as $p) {
                $readings[$g][] = [$p['t'], $p['pct']];
            }
        }
        foreach ($heals as $h) {
            if (($h['hpAfter'] ?? null) !== null && isset($roster[$h['dst']])) {
                $readings[$h['dst']][] = [$h['t'], $h['hpAfter']];
            }
        }
        $died = [];
        foreach ($tl['deaths'] as $d) {
            $died[$d['who']] ??= $d['t'];
        }
        $end = 0.0;
        foreach ($readings as $pts) {
            foreach ($pts as $p) {
                $end = max($end, $p[0]);
            }
        }
        foreach ($casts as $list) {
            $end = max($end, (float) end($list)[0]);
        }
        $hp = [];
        foreach ($roster as $g => $_) {
            $pts = $readings[$g] ?? [];
            usort($pts, fn ($a, $b) => $a[0] <=> $b[0]);
            $series = [];
            $last = 100.0;
            $i = 0;
            for ($s = 0; $s <= (int) ceil($end); $s++) {
                while ($i < count($pts) && $pts[$i][0] <= $s) {
                    $last = $pts[$i][1];
                    $i++;
                }
                $series[] = isset($died[$g]) && $s >= $died[$g] ? 0 : (int) round($last);
            }
            $hp[$g] = $series;
        }

        $control = [];
        foreach ($tl['control'] as $c) {
            // The last field is who broke it and with what; null when it ran out or the log does not say.
            $broke = ($c['broke'] ?? null) && $c['broke']['src'] !== $c['on'] ? [$credit($c['broke']['src']), $c['broke']['spell']] : null;
            $control[] = [$c['on'], $credit($c['by']), $c['spell'], $c['dr'], round($c['from'], 1), round($c['to'], 1), $broke];
        }

        // Defensive only: a cooldown tagged both ways (Avatar) is a damage window, not cover.
        $classes = $this->arena->offensiveDefensiveClassification();
        $defensive = function (string $n) use ($classes): bool {
            $e = $classes['byName'][$n] ?? $classes['byName'][strtolower($n)] ?? [];

            return ($e['defensive'] ?? false) && ! ($e['offensive'] ?? false);
        };
        $defUp = [];
        foreach ($buffs as $b) {
            if ($b['to'] - $b['from'] >= 2.0 && $defensive($b['name'])) {
                $defUp[] = [$b['on'], $credit($b['by']), $b['name'], round($b['from'], 1), round($b['to'], 1)];
            }
        }

        // Offensive cooldowns as spans (2026-10-28): how long Avatar was really up, so a peel can say
        // how much of it crowd control took away. Mixed ones (Avatar) count: they are damage windows.
        $offUp = [];
        foreach ($buffs as $b) {
            $e = $classes['byName'][$b['name']] ?? $classes['byName'][strtolower($b['name'])] ?? [];
            if ($b['to'] - $b['from'] >= 2.0 && ($e['offensive'] ?? false)) {
                $offUp[] = [$b['on'], $b['name'], round($b['from'], 1), round($b['to'], 1)];
            }
        }

        // Every interrupt with what it stopped, and that spell's crowd control kind when it is one
        // (2026-10-28): "you kicked their Polymorph while your healer was in a stun".
        $kicks = [];
        foreach ($interrupts as $x) {
            $kicks[] = [round($x['t'], 1), $credit($x['src']), $x['dst'], $x['spell'], $x['stopped'], $ccMap[$x['stoppedId']] ?? null];
        }

        return ['casts' => $casts, 'hp' => $hp, 'control' => $control, 'defUp' => $defUp, 'offUp' => $offUp, 'kicks' => $kicks];
    }

    /**
     * The answer sheet for each of our deaths (version 7): every button our team had for the go that
     * killed, and what happened to it between the go starting and the death: pressed in the go,
     * ready and never pressed, or already on cooldown when it began. Plus each player's lockout in
     * that stretch, and the free moment before their longest lockout: the last chance to press
     * something before losing the chance (3 Oct, 11:50: the healer was free 14.1-15.8s, then locked
     * out nine seconds while the Druid died).
     *
     * It lists what was THERE; it does not say what would have won. Which answer fits which threat
     * is the player's read, and the card shows the threats beside it. A round is never left
     * unanalysed because of it.
     */
    private function withAnswers(array $deaths, array $lines, array $metadata, callable $sideOf, callable $credit,
        array $named, array $failed, array $locked, array $goes): array
    {
        if (! collect($deaths)->contains('side', 'us')) {
            return $deaths;
        }

        try {
            $pressed = [];
            foreach ($named as $c) {
                $who = $credit($c['src']);
                if ($sideOf($who) !== null) {
                    $pressed[$who][$c['spell']][] = (float) $c['t'];
                }
            }
            $kits = $this->kits($lines, $metadata, $sideOf, $pressed);
        } catch (\Throwable $e) {
            report($e);

            return $deaths;
        }

        // Our first death only: after it the round is usually decided, and a shuffle round ends there.
        $first = collect($deaths)->where('side', 'us')->sortBy('t')->keys()->first();
        foreach ($deaths as $i => &$d) {
            if ($i !== $first) {
                continue;
            }
            $to = (float) $d['t'];
            $from = $d['goStartedAgo'] !== null ? $to - $d['goStartedAgo'] : max(0.0, $to - 30);

            $rows = [];
            foreach ($kits as $who => $kit) {
                if ($sideOf($who) !== 'us') {
                    continue;
                }
                foreach ($kit as $k) {
                    $times = $pressed[$who][$k['spell']] ?? [];
                    $in = collect($times)->first(fn ($p) => $p >= $from - 0.5 && $p <= $to);
                    $earlier = array_filter($times, fn ($p) => $p < $from - 0.5 && $from < $p + $k['cd']);
                    $down = $in === null && count($earlier) >= $k['charges'];
                    $rows[] = [
                        'who' => $who, 'spell' => $k['spell'], 'kind' => $k['kind'], 'cd' => $k['cd'],
                        'state' => $in !== null ? 'pressed' : ($down ? 'down' : 'ready'),
                        'at' => $in !== null ? round($in, 1) : null,
                        'back' => $down ? round(min(array_map(fn ($p) => $p + $k['cd'], $earlier)), 1) : null,
                        // Tried and refused by crowd control, range or line of sight ("Can't do that
                        // while fleeing"): the press was meant. "Not yet recovered" is the global
                        // cooldown being pressed through, and says nothing.
                        'tried' => collect($failed)->filter(fn ($f) => $f['who'] === $who && $f['spell'] === $k['spell'] && $f['t'] >= $from && $f['t'] <= $to
                                && preg_match('/while|line of sight|range/i', $f['why']))
                            ->map(fn ($f) => ['t' => round($f['t'], 1), 'why' => $f['why']])->unique('why')->values()->all(),
                    ];
                }
            }

            $lockout = [];
            foreach ($kits as $who => $kit) {
                if ($sideOf($who) !== 'us') {
                    continue;
                }
                $iv = array_values(array_filter(array_map(fn ($x) => [max($x[0], $from), min($x[1], $to)], $locked[$who] ?? []), fn ($x) => $x[1] > $x[0]));
                if (! $iv) {
                    continue;
                }
                // Back-to-back lockouts (a fear into a stun) are one stretch to the player.
                $stretches = [];
                foreach ($iv as [$a, $b]) {
                    if ($stretches && $a - $stretches[count($stretches) - 1][1] <= 0.3) {
                        $stretches[count($stretches) - 1][1] = max($stretches[count($stretches) - 1][1], $b);
                    } else {
                        $stretches[] = [$a, $b];
                    }
                }
                usort($stretches, fn ($x, $y) => ($y[1] - $y[0]) <=> ($x[1] - $x[0]));
                [$la, $lb] = $stretches[0];
                $before = collect($stretches)->filter(fn ($s) => $s[1] <= $la)->max(fn ($s) => $s[1]) ?? $from;
                $lockout[$who] = [
                    'seconds' => round($this->len($iv), 1),
                    'longest' => [round($la, 1), round($lb, 1)],
                    'freeBefore' => $la - $before >= 0.5 ? [round($before, 1), round($la, 1)] : null,
                ];
            }

            $d['answers'] = ['from' => round($from, 1), 'rows' => $rows, 'lockout' => $lockout];
        }
        unset($d);

        return $deaths;
    }

    /**
     * Each player's buttons that can answer a go: defensives and the trinket, crowd control with a
     * cooldown that takes a player out (a peel), and interrupts. From their spec's matchup profile
     * (the default build), their own PvP talents, and anything else they pressed that the data calls
     * defensive or crowd control; a talent they did not take is dropped (CooldownLedgerService::takes).
     * Cooldowns are their own, talent-resolved.
     *
     * @return array<string, array<int, array{spell: string, kind: string, cd: float, charges: int}>>
     */
    private function kits(array $lines, array $metadata, callable $sideOf, array $pressed): array
    {
        $ccByName = $this->controlByName();
        $classes = $this->arena->offensiveDefensiveClassification();
        // byName is keyed by the name exactly as the classification file spells it.
        $defensive = fn (string $n) => (bool) (($classes['byName'][$n] ?? $classes['byName'][strtolower($n)] ?? [])['defensive'] ?? false);
        $peel = fn (?string $dr) => in_array($dr, self::LOCKOUT, true);

        $raw = implode("\n", $lines);
        $kits = [];
        foreach ($metadata['units'] ?? [] as $u) {
            $guid = $u['id'] ?? '';
            $spec = $sideOf($guid) ? $this->arena->specForExternalId((string) $u['spec']) : null;
            if (! $spec) {
                continue;
            }
            $build = $this->ledger->build($this->arena->extractCombatantInfoFromLog($raw, $guid) ?? [], $spec);
            $profile = $this->ledger->profile($spec->gameClass?->slug, $spec->slug);

            $want = [];
            foreach ($profile['answers'] ?? [] as $a) {
                $want[$a['name']] = ($a['kind'] ?? '') === 'trinket' ? 'trinket' : 'defensive';
            }
            foreach ($profile['control'] ?? [] as $c) {
                if ($peel($c['drCategory'] ?? null) && ($c['cooldown'] ?? 0) >= 15) {
                    $want[$c['name']] ??= 'control';
                }
            }
            foreach ($profile['interrupts'] ?? [] as $i) {
                $want[$i['name']] ??= 'interrupt';
            }
            // Their own talents and PvP talents: Roar of Sacrifice is a talent, not in the profile.
            foreach ($build['names'] as $name) {
                if ($defensive($name)) {
                    $want[$name] ??= 'defensive';
                } elseif ($peel($ccByName[$name] ?? null)) {
                    $want[$name] ??= 'control';
                }
            }
            foreach (array_keys($pressed[$guid] ?? []) as $name) {
                // A spell used both ways (Vanish) is one of their answers when they have it.
                if ($defensive($name) || isset($this->contextual[$name])) {
                    $want[$name] ??= 'defensive';
                } elseif ($peel($ccByName[$name] ?? null)) {
                    $want[$name] ??= 'control';
                }
            }

            foreach ($want as $name => $kind) {
                // Pressing it proves they have it; otherwise a talent they did not take is not theirs.
                if (! isset($pressed[$guid][$name]) && ! $this->ledger->takes($name, $spec, $build)) {
                    continue;
                }
                $cd = $this->ledger->cooldown($name, $spec, $build);
                // A short-cooldown "defensive" found by name is a heal on a rotation (Power Word:
                // Radiance, Healing Stream Totem, Wild Growth), not an answer held for a go. The
                // profile's own answers (Fade, 20s) are kept whatever their cooldown.
                $fromProfile = in_array($name, array_column($profile['answers'] ?? [], 'name'), true);
                if (! $cd || ($kind === 'control' && $cd['cd'] < 15) || ($kind === 'defensive' && ! $fromProfile && $cd['cd'] < 30)) {
                    continue;
                }
                $kits[$guid][] = ['spell' => $name, 'kind' => $kind, 'cd' => $cd['cd'], 'charges' => $cd['charges']];
            }
        }

        return $kits;
    }

    /**
     * A player's buttons from the talents a stored round kept (`combatants`), as a round measured now
     * would store them in `players[].kit`. For wow:refresh-kits after a change to how talents resolve.
     *
     * @param  array{talents?: array, pvpTalentIds?: array}  $combatant
     * @param  array<string, true>  $pressed  what the player pressed in the round, by name
     * @return array<int, array{name: string, kind: string, cd: float, charges: int}>
     */
    public function kitFor(array $combatant, \App\Models\Specialization $spec, array $pressed = []): array
    {
        return $this->abilities($spec, $this->ledger->build($combatant, $spec), $pressed);
    }

    /**
     * The buttons a player had, from THEIR talents (2026-10-26): every offensive cooldown, answer,
     * control and interrupt in their spec's profile that they took, with the cooldown and charges
     * their build gives it. The Watch page draws them as arena frames that follow the video
     * (WatchPageService::abilities()). Stored beside the measure without a version bump, so no app
     * has to send its games again: a round measured before it has no `kit`, and the page falls back
     * to the spec's usual build.
     *
     * A profile holds what the default build took, so what else this spec is seen pressing is added
     * here when the player has it (Incarnation, Scatter Shot, Shadow Dance: 106 buttons were pressed
     * and missing, 2026-11-01). Seen pressing, because a build alone also holds what a talent replaced
     * and passives (166 Ferals held Berserk and none pressed it), and Moments calls any button in a
     * kit ready. Pressing it in this round proves they have it: a build can miss a talent the player
     * has (92 of 93 Rets pressed a Divine Toll their build did not list; why is not yet known).
     *
     * @param  array<string, true>  $pressed  what this player pressed in the round, by name
     * @return array<int, array{name: string, kind: string, cd: float, charges: int}>
     */
    private function abilities(\App\Models\Specialization $spec, array $build, array $pressed = []): array
    {
        $profile = $this->ledger->profile($spec->gameClass?->slug, $spec->slug);
        $out = [];
        foreach (['offensive', 'answers', 'control', 'interrupts'] as $kind) {
            foreach ($profile[$kind] ?? [] as $a) {
                $name = $a['name'] ?? null;
                if (! $name || isset($out[$name]) || ! $this->ledger->takes($name, $spec, $build)) {
                    continue;
                }
                $cd = $this->ledger->cooldown($name, $spec, $build);
                $seconds = $cd['cd'] ?? (float) ($a['cooldown'] ?? 0);
                if ($seconds <= 0) {
                    continue;
                }
                $out[$name] = ['name' => $name, 'kind' => $kind, 'cd' => $seconds, 'charges' => (int) ($cd['charges'] ?? $a['charges'] ?? 1) ?: 1];
            }
        }

        foreach (array_keys($this->pressedBySpec()[(int) $spec->external_spec_id] ?? []) as $name) {
            $kind = $this->kitKind($name);
            if ($kind === null || isset($out[$name]) || (! isset($pressed[$name]) && ! $this->ledger->takes($name, $spec, $build))) {
                continue;
            }
            $cd = $this->ledger->cooldown($name, $spec, $build);
            if (($cd['cd'] ?? 0) >= self::KIT_FLOOR[$kind]) {
                $out[$name] = ['name' => $name, 'kind' => $kind, 'cd' => $cd['cd'], 'charges' => $cd['charges']];
            }
        }

        return array_values($out);
    }

    /** Which list of a kit a talent belongs in, or null when it is not a tracked button. */
    private function kitKind(string $name): ?string
    {
        $classes = $this->arena->offensiveDefensiveClassification()['byName'] ?? [];
        $tags = $classes[$name] ?? $classes[strtolower($name)] ?? [];

        return match (true) {
            (bool) ($tags['offensive'] ?? false) => 'offensive',
            (bool) ($tags['defensive'] ?? false) => 'answers',
            in_array($this->controlByName()[$name] ?? null, self::LOCKOUT, true) => 'control',
            default => null,
        };
    }

    /** @return array<string, string> crowd control name => its kind, from the spell data */
    private function controlByName(): array
    {
        if ($this->controlByName === null) {
            $byId = $this->moments->pressedControl();
            $this->controlByName = \App\Models\Spell::where('patch_id', \App\Models\Patch::where('is_current', true)->value('id'))
                ->whereIn('spell_id', array_keys($byId))->get(['spell_id', 'name'])
                ->mapWithKeys(fn ($s) => [$s->display_name => $byId[$s->spell_id]])->all();
        }

        return $this->controlByName;
    }

    /**
     * What the players of each spec are seen pressing, from the population norms: spec id => name =>
     * true. It comes from real games, so a talent changed by a patch sorts itself out at the next
     * wow:population with nothing to curate.
     *
     * @return array<int, array<string, true>>
     */
    private function pressedBySpec(): array
    {
        $path = \App\Console\Commands\BuildPopulation::normsPath();

        return $this->pressedBySpec ??= \App\Support\SpellDataCache::remember('kit-pressed', [$path], fn () => collect(json_decode((string) @file_get_contents($path), true)['specs'] ?? [])
            ->map(fn ($s) => array_fill_keys(array_keys($s['abilities'] ?? []), true))->all());
    }

    /**
     * A function from (side, moment) to that side's damage defensives back at that moment. Null when
     * the cooldowns cannot be resolved; a round is never left unanalysed because of the ledger.
     */
    private function cover(array $lines, array $metadata, array $roster, callable $sideOf, array $tl, array &$kit = [], array $pressedBy = []): ?\Closure
    {
        try {
            $presses = [];
            foreach ($tl['commitments'] as $c) {
                if ($c['cat'] === 'defensive') {
                    $presses[$c['who']][$c['spell']][] = (float) $c['t'];
                }
            }

            $raw = implode("\n", $lines);
            $answers = ['us' => [], 'them' => []];
            foreach ($metadata['units'] ?? [] as $u) {
                $guid = $u['id'] ?? '';
                $side = $sideOf($guid);
                $spec = $side ? $this->arena->specForExternalId((string) $u['spec']) : null;
                if (! $spec) {
                    continue;
                }
                $combatant = $this->arena->extractCombatantInfoFromLog($raw, $guid) ?? [];
                $build = $this->ledger->build($combatant, $spec);
                $kit[$guid] = ['ilvl' => $combatant['gear']['median'] ?? null, 'pvpTalents' => array_column($build['pvp'] ?? [], 'name'),
                    'abilities' => $this->abilities($spec, $build, $pressedBy[$guid] ?? [])];
                $names = array_unique(array_merge($this->ledger->profileAnswers($spec->gameClass?->slug, $spec->slug), array_keys($presses[$guid] ?? [])));
                foreach ($names as $name) {
                    if ($cd = $this->ledger->cooldown($name, $spec, $build)) {
                        $answers[$side][] = ['who' => $guid, 'spell' => $name, 'cd' => $cd['cd'], 'charges' => $cd['charges']];
                    }
                }
            }
        } catch (\Throwable $e) {
            report($e);

            return null;
        }

        return fn (string $side, float $t) => CooldownLedgerService::coverage($answers[$side], $presses, $t);
    }

    // ------------------------------------------------------------------ reading

    /**
     * Damage with spell names, pet owners, buff auras, interrupts, heals, absorbs and casts, on
     * readTimeline's clock. Heal and absorb offsets are CombatantThroughputService's measured ones
     * (amount -5 and overhealing -3 on a heal; shield caster -10, shield name -5 and absorbed -3 on
     * SPELL_ABSORBED, checked on a 2 Oct line), read from the end of the line.
     */
    private function secondPass(array $lines, array $roster): array
    {
        $t0 = null;
        $dmg = [];
        $owner = [];
        $buffs = [];
        $open = [];
        $interrupts = [];
        $end = null;
        $heals = [];
        $absorbs = [];
        $casts = [];
        // Melee seen as SWING_DAMAGE only. $dmg reads SWING_DAMAGE_LANDED alone, which every measure
        // above was checked against, so the extra hits go to the breakdown only. One hit is often
        // logged as both events: collapsed on timestamp, source, target and amount, the way
        // CombatantThroughputService does.
        $landed = [];
        $swingOnly = [];
        // What only the breakdown counts, as a damage meter does (version 17): hits a shield took
        // whole, and damage onto the other team's pets, totems and summons. Kept apart from $dmg,
        // which every other measure reads as damage that reached a player's health.
        $meter = [];
        $swingOther = [];
        // A swing a shield took whole is logged as SWING_MISSED ABSORB, as a swing damage line of 0
        // with the absorbed amount, or as both (908 of 1,945 misses had the twin, over 40 logs; pets'
        // swings only ever the miss). The damage line counts; a miss counts only without one.
        $swingMissed = [];
        $swingSeen = [];
        // A unit that is not a player is on a side by its reaction to the logging player: hostile
        // (0x40) is the other team, friendly (0x10) ours, the same 'us' and 'them' as $sideOf.
        $sideByFlags = function (string $flags): ?string {
            $f = hexdec($flags);

            return ($f & 0x40) ? 'them' : (($f & 0x10) ? 'us' : null);
        };
        $dispels = [];
        $debuffs = [];
        $openDebuffs = [];
        $named = [];
        $failed = [];
        $starts = [];
        // Where each player stood, from every line with an advanced block: its first field names the
        // unit it places, x and y 14 and 15 fields on (docs/combat-log-ingest.md). A regular closure:
        // $t moves on every line, and an arrow function would freeze it.
        $pos = [];
        $t = 0.0;
        $place = function (array $f, int $start) use (&$pos, &$t, $roster): void {
            $u = $f[$start] ?? '';
            if (isset($roster[$u], $f[$start + 15]) && is_numeric($f[$start + 14]) && is_numeric($f[$start + 15])) {
                $pos[$u][] = [$t, (float) $f[$start + 14], (float) $f[$start + 15]];
            }
        };
        // What a damage line says beyond its amount. `crit` holds up against the hits themselves: over
        // 85,819 hits in 60 logs the flagged 12% dealt a median 1.55x the same player's same spell.
        // `over` is overkill, -1 when there was none.
        $hitHealth = function (array $f, int $base, string $crit, int $over): array {
            // SWING_DAMAGE's advanced block describes the attacker, so its health says nothing here.
            $own = ($f[$base] ?? '') === $f[5];
            $cur = $own ? ($f[$base + 2] ?? null) : null;
            $max = $own ? ($f[$base + 3] ?? null) : null;

            return [
                'hpAfter' => is_numeric($cur) && is_numeric($max) && $max > 0 ? round(100 * $cur / $max, 1) : null,
                // Absolute health, for time to live (warrant()).
                'hpNow' => is_numeric($cur) ? (int) $cur : null,
                'hpMax' => is_numeric($max) ? (int) $max : null,
                'crit' => $crit === '1',
                'over' => max(0, $over),
            ];
        };

        foreach ($lines as $line) {
            $s = $this->seconds($line);
            if ($s === null) {
                continue;
            }
            $t0 ??= $s;
            $t = round($s - $t0, 2);
            $body = explode('  ', $line, 2)[1] ?? '';
            $event = strtok($body, ',');

            if ($event === 'ARENA_MATCH_END') {
                $end = explode(',', $body);

                continue;
            }
            if ($event === 'SPELL_SUMMON') {
                $f = str_getcsv($body, ',', '"', '\\');
                $owner[$f[5]] = $f[1];

                continue;
            }
            if ($event === 'SPELL_CAST_SUCCESS') {
                $f = str_getcsv($body, ',', '"', '\\');
                if (! str_starts_with($f[1], 'Player-') && str_starts_with($f[13] ?? '', 'Player-')) {
                    $owner[$f[1]] ??= $f[13];
                }
                if (isset($roster[$f[1]])) {
                    $casts[$f[1]][] = $t;
                }
                $place($f, 12);
                // Every press by name, pets included (credited later), for the answer sheet.
                $named[] = ['src' => $f[1], 'spell' => $f[10], 't' => $t, 'dst' => $f[5], 'id' => (int) $f[9]];

                continue;
            }
            if ($event === 'SPELL_CAST_START') {
                $f = str_getcsv($body, ',', '"', '\\');
                if (isset($roster[$f[1]])) {
                    $starts[] = ['src' => $f[1], 'id' => (int) $f[9], 'spell' => $f[10], 't' => $t];
                }

                continue;
            }
            if ($event === 'SPELL_CAST_FAILED') {
                $f = str_getcsv($body, ',', '"', '\\');
                if (isset($roster[$f[1]])) {
                    $failed[] = ['who' => $f[1], 'spell' => $f[10], 't' => $t, 'why' => $f[count($f) - 1]];
                }

                continue;
            }
            if ($event === 'SPELL_HEAL' || $event === 'SPELL_PERIODIC_HEAL') {
                $f = str_getcsv($body, ',', '"', '\\');
                $place($f, 12);
                $amount = $f[count($f) - 5] ?? null;
                $over = $f[count($f) - 3] ?? null;
                if (isset($roster[$f[5]]) && is_numeric($amount) && is_numeric($over)) {
                    // The advanced block's first field names the unit it describes; when that is the
                    // target, its health after the heal (timeline()).
                    $mine = ($f[12] ?? '') === $f[5];
                    $cur = $mine ? ($f[14] ?? null) : null;
                    $max = $mine ? ($f[15] ?? null) : null;
                    $heals[] = ['src' => $f[1], 'dst' => $f[5], 'spell' => $f[10], 'eff' => (int) $amount - (int) $over, 'over' => (int) $over, 't' => $t,
                        'hpAfter' => is_numeric($cur) && is_numeric($max) && $max > 0 ? round(100 * $cur / $max, 1) : null];
                }

                continue;
            }
            if ($event === 'SPELL_ABSORBED') {
                $f = str_getcsv($body, ',', '"', '\\');
                $amount = $f[count($f) - 3] ?? null;
                if (isset($roster[$f[5]]) && is_numeric($amount)) {
                    $absorbs[] = ['src' => $f[count($f) - 10] ?? '', 'dst' => $f[5], 'spell' => $f[count($f) - 5] ?? '?', 'amount' => (int) $amount];
                }

                continue;
            }
            if ($event === 'SPELL_INTERRUPT') {
                $f = str_getcsv($body, ',', '"', '\\');
                if (isset($roster[$f[5]])) {
                    // ...,kick id,kick name,school,stopped id,stopped name,school
                    $interrupts[] = ['t' => $t, 'src' => $f[1], 'dst' => $f[5], 'spell' => $f[10], 'stopped' => $f[13] ?? '?', 'stoppedId' => (int) ($f[12] ?? 0)];
                }

                continue;
            }
            if ($event === 'SPELL_DISPEL') {
                // ...,dispel spell id,name,school,removed id,removed name,school,BUFF|DEBUFF
                $f = str_getcsv($body, ',', '"', '\\');
                if (isset($roster[$f[5]])) {
                    $dispels[] = ['t' => $t, 'src' => $f[1], 'dst' => $f[5], 'spell' => $f[10], 'removed' => $f[13] ?? '?', 'type' => $f[15] ?? ''];
                }

                continue;
            }
            if (($event === 'SPELL_AURA_APPLIED' || $event === 'SPELL_AURA_REMOVED') && str_contains($body, ',DEBUFF')) {
                $f = str_getcsv($body, ',', '"', '\\');
                if (isset($roster[$f[5]])) {
                    $k = $f[5].'|'.$f[10].'|'.$f[1];
                    if ($event === 'SPELL_AURA_APPLIED') {
                        $openDebuffs[$k] ??= ['dst' => $f[5], 'src' => $f[1], 'name' => $f[10], 'from' => $t];
                    } elseif (isset($openDebuffs[$k])) {
                        $debuffs[] = $openDebuffs[$k] + ['to' => $t];
                        unset($openDebuffs[$k]);
                    }
                }

                continue;
            }
            if (($event === 'SPELL_AURA_APPLIED' || $event === 'SPELL_AURA_REMOVED') && str_contains($body, ',BUFF')) {
                $f = str_getcsv($body, ',', '"', '\\');
                if (isset($roster[$f[5]])) {
                    $k = $f[5].'|'.$f[10];
                    if ($event === 'SPELL_AURA_APPLIED') {
                        $open[$k] = [$t, $f[1]];
                    } elseif (isset($open[$k])) {
                        $buffs[] = ['name' => $f[10], 'on' => $f[5], 'from' => $open[$k][0], 'to' => $t, 'by' => $open[$k][1]];
                        unset($open[$k]);
                    }
                }

                continue;
            }
            if ($event === 'SWING_DAMAGE') {
                $f = str_getcsv($body, ',', '"', '\\');
                $place($f, 9);
                $amount = $f[count($f) - 10] ?? null;
                $absorbed = (int) ($f[count($f) - 4] ?? 0);
                $key = strtok($line, ' ').'|'.$s.'|'.$f[1].'|'.$f[5].'|'.$amount;
                $swingSeen[strtok($line, ' ').'|'.$s.'|'.$f[1].'|'.$f[5]] = true;
                if (is_numeric($amount) && isset($roster[$f[5]]) && $f[1] !== $f[5]) {
                    $swingOnly[$key] = ['t' => $t, 'src' => $f[1], 'dst' => $f[5], 'amount' => (int) $amount, 'absorbed' => $absorbed, 'spell' => 'Melee']
                        + $hitHealth($f, 9, (string) ($f[count($f) - 3] ?? ''), (int) ($f[count($f) - 8] ?? -1));
                } elseif (is_numeric($amount) && ! isset($roster[$f[5]]) && ($side = $sideByFlags($f[7] ?? '0')) !== null) {
                    $swingOther[$key] = ['src' => $f[1], 'dst' => $f[5], 'dstSide' => $side, 'amount' => (int) $amount + $absorbed, 'spell' => 'Melee'];
                }

                continue;
            }
            if (in_array($event, ['SPELL_MISSED', 'SPELL_PERIODIC_MISSED', 'RANGE_MISSED', 'SWING_MISSED'], true) && str_contains($body, ',ABSORB,')) {
                // ...,ABSORB,isOffHand,amount absorbed,... (the miss type is field 9 on a swing, 12 on a spell)
                $f = str_getcsv($body, ',', '"', '\\');
                $swing = $event === 'SWING_MISSED';
                $at = $swing ? 9 : 12;
                $amount = $f[$at + 2] ?? null;
                if (($f[$at] ?? '') === 'ABSORB' && is_numeric($amount) && $f[1] !== $f[5]) {
                    $side = isset($roster[$f[5]]) ? null : $sideByFlags($f[7] ?? '0');
                    // Taken whole by a shield, so no health on the line. Its amount is the shield's.
                    $hit = ['t' => $t, 'src' => $f[1], 'dst' => $f[5], 'dstSide' => $side, 'amount' => (int) $amount, 'spell' => $swing ? 'Melee' : $f[10],
                        'crit' => ($f[$at + 4] ?? '') === '1'];
                    if ($swing && (isset($roster[$f[5]]) || $side !== null)) {
                        $swingMissed[strtok($line, ' ').'|'.$s.'|'.$f[1].'|'.$f[5]] = $hit;
                    } elseif (isset($roster[$f[5]]) || $side !== null) {
                        $meter[] = $hit;
                    }
                }

                continue;
            }
            if (! in_array($event, self::DAMAGE_EVENTS, true)) {
                continue;
            }
            $f = str_getcsv($body, ',', '"', '\\');
            $swing = str_starts_with($event, 'SWING');
            $place($f, $swing ? 9 : 12);
            $amount = $f[count($f) - ($swing ? 10 : 11)] ?? null;
            // The part of the hit a shield took (a meter counts it; health did not lose it).
            $absorbed = (int) ($f[count($f) - ($swing ? 4 : 5)] ?? 0);
            if ($swing && is_numeric($amount)) {
                $landed[strtok($line, ' ').'|'.$s.'|'.$f[1].'|'.$f[5].'|'.$amount] = true;
                $swingSeen[strtok($line, ' ').'|'.$s.'|'.$f[1].'|'.$f[5]] = true;
            }
            if (is_numeric($amount) && ! isset($roster[$f[5]]) && $f[1] !== $f[5] && ($side = $sideByFlags($f[7] ?? '0')) !== null) {
                $meter[] = ['src' => $f[1], 'dst' => $f[5], 'dstSide' => $side, 'amount' => (int) $amount + $absorbed, 'spell' => $swing ? 'Melee' : $f[10]];

                continue;
            }
            if (! is_numeric($amount) || ! isset($roster[$f[5]]) || $f[1] === $f[5]) {
                continue;
            }
            $dmg[] = [
                't' => $t, 'src' => $f[1], 'dst' => $f[5], 'amount' => (int) $amount, 'absorbed' => $absorbed,
                'spell' => $swing ? 'Melee' : $f[10],
                // The spell's school mask (1 physical; any other bit magic). A melee swing is physical.
                'school' => $swing ? 1 : (int) hexdec((string) ($f[11] ?? '0x1')),
            ] + $hitHealth($f, $swing ? 9 : 12, (string) ($f[count($f) - ($swing ? 3 : 4)] ?? ''), (int) ($f[count($f) - ($swing ? 8 : 9)] ?? -1));
        }

        $swingOnly = array_values(array_diff_key($swingOnly, $landed));
        $meter = array_merge($meter, array_values(array_diff_key($swingOther, $landed)), array_values(array_diff_key($swingMissed, $swingSeen)));
        // A debuff still up when the log stops ran to the end of the round.
        foreach ($openDebuffs as $o) {
            $debuffs[] = $o + ['to' => $t];
        }

        return [$dmg, $owner, $buffs, $interrupts, $end, $heals, $absorbs, $casts, $swingOnly, $dispels, $debuffs, $named, $failed, $starts, $pos, $meter];
    }

    // ------------------------------------------------------------------ breakdown and checks

    /**
     * What each player took from the other team, shields included, as `breakdown` counts damage done
     * (version 18). Who took the most is the kill target the log can see (docs/plan-overlay.md).
     *
     * @return array<string, int> guid => damage
     */
    private function damageTaken(array $hits, callable $sideOf, callable $credit): array
    {
        $taken = [];
        foreach ($hits as $x) {
            $on = $sideOf($x['dst']);
            $from = $sideOf($credit($x['src']));
            if ($on !== null && $from !== null && $on !== $from) {
                $taken[$x['dst']] = ($taken[$x['dst']] ?? 0) + $x['amount'] + ($x['absorbed'] ?? 0);
            }
        }
        arsort($taken);

        return $taken;
    }

    /**
     * Each player's output by ability: damage onto the other team, healing (effective and overheal)
     * and absorbs onto their own team, and time spent not pressing anything. A pet's ability is
     * credited to its owner as "pet: Name". The top abilities are kept and the rest summed, so a
     * stored round stays small.
     *
     * Damage is counted as an in-game meter counts it (version 17): the part of each hit a shield
     * took, hits a shield took whole, and damage onto the other team's pets, totems and summons
     * ($meter). Until version 16 it was only what reached a player's health, which read far under
     * the meter against a Disc Priest.
     */
    private function breakdown(array $roster, callable $sideOf, callable $credit, array $dmg, array $meter, array $heals, array $absorbs,
        array $casts, array $locked, array $deaths, array $metadata): array
    {
        $out = [];
        $label = fn (string $src, string $spell) => isset($roster[$src]) ? $spell : 'pet: '.$spell;
        $add = function (string $who, string $kind, string $spell, int $amount, int $over = 0) use (&$out) {
            $out[$who][$kind][$spell] ??= ['amount' => 0, 'hits' => 0, 'over' => 0];
            $out[$who][$kind][$spell]['amount'] += $amount;
            $out[$who][$kind][$spell]['hits']++;
            $out[$who][$kind][$spell]['over'] += $over;
        };

        foreach ($dmg as $x) {
            $who = $credit($x['src']);
            if (isset($roster[$who]) && $sideOf($x['dst']) !== null && $sideOf($x['dst']) !== $sideOf($who)) {
                $add($who, 'damage', $label($x['src'], $x['spell']), $x['amount'] + ($x['absorbed'] ?? 0));
            }
        }
        foreach ($meter as $x) {
            $who = $credit($x['src']);
            $side = $x['dstSide'] ?? $sideOf($x['dst']);
            if (isset($roster[$who]) && $side !== null && $side !== $sideOf($who)) {
                $add($who, 'damage', $label($x['src'], $x['spell']), $x['amount']);
            }
        }
        foreach ($heals as $x) {
            $who = $credit($x['src']);
            if (isset($roster[$who]) && $sideOf($x['dst']) === $sideOf($who)) {
                $add($who, 'healing', $label($x['src'], $x['spell']), $x['eff'], $x['over']);
            }
        }
        foreach ($absorbs as $x) {
            $who = $credit($x['src']);
            if (isset($roster[$who]) && $sideOf($x['dst']) === $sideOf($who)) {
                $add($who, 'absorbs', $x['spell'], $x['amount']);
            }
        }

        $duration = (float) ($metadata['durationInSeconds'] ?? 0);
        $diedAt = array_column($deaths, 't', 'who');
        $rows = [];
        foreach ($roster as $g => $r) {
            $alive = max(1.0, min($diedAt[$g] ?? $duration, $duration ?: ($diedAt[$g] ?? 1.0)));
            $rows[$g] = [
                'alive' => round($alive, 1),
                'idle' => round($this->idle($casts[$g] ?? [], $locked[$g] ?? [], $alive), 1),
                'casts' => count(array_filter($casts[$g] ?? [], fn ($t) => $t <= $alive)),
            ];
            foreach (['damage', 'healing', 'absorbs'] as $kind) {
                $rows[$g][$kind] = $this->topAbilities($out[$g][$kind] ?? []);
            }
        }

        return $rows;
    }

    // ------------------------------------------------------------------ habits (version 10)

    /** How far back a player's last damage counts as "who they are hitting". */
    private const TARGET_MEMORY = 4.0;

    /** Spam, not a decision: a key pressed while the spell or the global cooldown is not back. */
    private const FAIL_NOISE = ['Not yet recovered', "You can't do that yet", '尚未恢复'];

    /**
     * What a player's hands did, for every player (version 10, 2026-10-06):
     *
     *  - `casts`: presses per ability (a pet's as "pet: Name"), the raw material of a rotation read:
     *    set against the median player of the spec (wow:population), "Kill Command 8 a minute, most
     *    Beast Mastery Hunters 12" is a basic a new player can act on.
     *  - `free`: seconds alive and not locked out. Output per FREE minute is the fair comparison:
     *    damage falls when you are stunned, kicked or dead, and that is not a rotation fault.
     *  - `control` / `offTarget`: single-target crowd control and kicks that landed on an enemy, and
     *    how many of them went on someone other than the player's damage target (their last damage
     *    within TARGET_MEMORY). Each of those is two target swaps unless the player uses a focus or
     *    [@arena] macro, which is what those macros are for. The log cannot show which they did; it
     *    shows how often the situation comes up.
     *  - `kicks`: the player's own interrupts that stopped a cast; `kicked`: the player's own casts
     *    that were interrupted, by spell (Polymorph cast into a ready kick is a basic).
     *  - `petHits` / `petOnTarget`: a pet's hits on the enemy while its owner was hitting someone,
     *    and how many landed on the owner's target. A pet left on another target is damage outside
     *    the go.
     *  - `failed` (the logging player only; WoW writes no one else's): each failed cast by Blizzard's
     *    reason, with the spells it happened to. Out of range, line of sight, facing and casting while
     *    moving are positioning; "Item is not ready yet" on the Medallion is a trinket pressed while it
     *    was down. Spam (pressing before a spell is back) is left out.
     */
    private function habits(array $roster, callable $sideOf, callable $credit, array $named, array $dmg, array $interrupts,
        array $failed, array $locked, array $deaths, array $metadata, array $ccMap): array
    {
        $duration = (float) ($metadata['durationInSeconds'] ?? 0);
        $diedAt = array_column($deaths, 't', 'who');
        $out = [];

        // Who each player was hitting, from their own damage (a pet chooses its own target).
        $hits = [];
        foreach ($dmg as $x) {
            if (isset($roster[$x['src']]) && $sideOf($x['dst']) !== null && $sideOf($x['dst']) !== $sideOf($x['src'])) {
                $hits[$x['src']][] = [$x['t'], $x['dst']];
            }
        }
        $targetAt = function (string $who, float $t) use ($hits): ?string {
            $found = null;
            foreach ($hits[$who] ?? [] as [$ht, $dst]) {
                if ($ht >= $t) {
                    break;
                }
                if ($ht >= $t - self::TARGET_MEMORY) {
                    $found = $dst;
                }
            }

            return $found;
        };

        foreach ($roster as $g => $r) {
            $alive = max(1.0, min($diedAt[$g] ?? $duration, $duration ?: ($diedAt[$g] ?? 1.0)));
            $out[$g] = [
                'casts' => [],
                'free' => round(max(0.0, $alive - $this->cross($locked[$g] ?? [], [[0.0, $alive]])), 1),
                'control' => 0,
                'offTarget' => 0,
                'petHits' => 0,
                'petOnTarget' => 0,
                'kicks' => 0,
                'kicked' => [],
            ];
        }

        foreach ($named as $n) {
            $who = $credit($n['src']);
            if (! isset($out[$who])) {
                continue;
            }
            $pet = ! isset($roster[$n['src']]);
            $name = ($pet ? 'pet: ' : '').$n['spell'];
            $out[$who]['casts'][$name] = ($out[$who]['casts'][$name] ?? 0) + 1;

            // Single-target control on an enemy, cast by the player themself.
            $dr = $ccMap[$n['id'] ?? 0] ?? null;
            if (! $pet && in_array($dr, self::LOCKOUT, true) && $sideOf($n['dst']) !== null && $sideOf($n['dst']) !== $sideOf($who)) {
                $this->countOffTarget($out[$who], $targetAt($who, $n['t']), $n['dst']);
            }
        }

        foreach ($interrupts as $k) {
            if (isset($out[$k['dst']])) {
                $out[$k['dst']]['kicked'][$k['stopped']] = ($out[$k['dst']]['kicked'][$k['stopped']] ?? 0) + 1;
            }
            $who = $credit($k['src']);
            if (isset($out[$who]) && isset($roster[$k['src']])) {
                $out[$who]['kicks']++;
                $this->countOffTarget($out[$who], $targetAt($who, $k['t']), $k['dst']);
            }
        }

        foreach ($dmg as $x) {
            $who = $credit($x['src']);
            if (isset($roster[$x['src']]) || ! isset($out[$who]) || $sideOf($x['dst']) === null || $sideOf($x['dst']) === $sideOf($who)) {
                continue;
            }
            $ownerTarget = $targetAt($who, $x['t']);
            if ($ownerTarget !== null) {
                $out[$who]['petHits']++;
                $out[$who]['petOnTarget'] += $ownerTarget === $x['dst'] ? 1 : 0;
            }
        }

        foreach ($failed as $f) {
            if (! isset($out[$f['who']]) || in_array($f['why'], self::FAIL_NOISE, true)) {
                continue;
            }
            $row = &$out[$f['who']]['failed'][$f['why']];
            $row['n'] = ($row['n'] ?? 0) + 1;
            $row['spells'][$f['spell']] = ($row['spells'][$f['spell']] ?? 0) + 1;
            unset($row);
        }

        foreach ($out as &$row) {
            arsort($row['casts']);
            foreach ($row['failed'] ?? [] as &$reason) {
                arsort($reason['spells']);
                $reason['spells'] = array_slice($reason['spells'], 0, 4, true);
            }
            unset($reason);
        }
        unset($row);

        return $out;
    }

    /**
     * Kicks against the casts worth kicking (version 15, 2026-10-16). The chance is kickread.php's:
     * a cast the other side began while the player was alive, not locked out, and with their
     * interrupt off its base cooldown. Only the casts KickPriorities counts are asked about: high and
     * medium in data/kick-priorities, and seen stopped in the archive at least once. Range and line
     * of sight are not in the log, so a chance may have been out of reach; that is said wherever the
     * number is shown.
     *
     * A chance also needs the cast begun within reach of a ready kick: the kick's range in the spell
     * data plus REACH_SLACK, from the kicker's and the caster's positions within PLACE_AGE of the
     * cast's start. A cast begun beyond reach is counted as `far`, one with either player unplaced
     * as `unplaced`; neither is a chance. A kick with no range in the data (a warlock pet's) is not
     * judged for reach. Like the base cooldowns, every rule here can only count fewer chances.
     *
     * Adds `priority` to each player's habits, or null when they have no interrupt (a Discipline
     * Priest) or the log cannot tell whether they took one and they never pressed it:
     * {chances, mine, mate, landed, faked, far, unplaced, high: {chances, mine, landed}, through: {spell: n}}.
     * `through` names the casts that went through, high and medium, for the card.
     */
    private function priorityKicks(array $habits, array $metadata, callable $sideOf, callable $credit, array $starts,
        array $named, array $interrupts, array $locked, array $deaths, array $pos = []): array
    {
        $specKey = [];
        foreach ($metadata['units'] ?? [] as $u) {
            $spec = isset($habits[$u['id'] ?? '']) ? $this->arena->specForExternalId((string) ($u['spec'] ?? '')) : null;
            if ($spec) {
                $specKey[$u['id']] = $spec->gameClass?->slug.'/'.$spec->slug;
            }
        }

        // The casts worth kicking that each player began: a cast at its start, a channel at its
        // SPELL_CAST_SUCCESS (it writes no start).
        $chancesFrom = [];
        foreach ($starts as $c) {
            $p = KickPriorities::countable($specKey[$c['src']] ?? '')[$c['id']] ?? null;
            if ($p && ! $p['channel']) {
                $chancesFrom[] = $c + $p;
            }
        }
        $finished = [];
        foreach ($named as $n) {
            if (! isset($specKey[$n['src']])) {
                continue;
            }
            $finished[$n['src'].'|'.$n['id']][] = $n['t'];
            $p = KickPriorities::countable($specKey[$n['src']])[$n['id']] ?? null;
            if ($p && $p['channel']) {
                $chancesFrom[] = ['src' => $n['src'], 'id' => $n['id'], 't' => $n['t']] + $p;
            }
        }

        $diedAt = array_column($deaths, 't', 'who');
        foreach ($habits as $g => &$row) {
            $row['priority'] = null;
            [$class] = explode('/', $specKey[$g] ?? '');
            // The player's kicks: the ones they pressed this round, or the class's first when they
            // pressed none (a spec that always has it), each with its range and cooldown.
            $all = KickPriorities::interrupts($class);
            $presses = [];
            foreach ($named as $n) {
                if ($credit($n['src']) === $g && in_array($n['spell'], array_column($all, 'name'), true)) {
                    $presses[$n['spell']][] = $n['t'];
                }
            }
            if (! $all || (! $presses && ! KickPriorities::alwaysHasKick($specKey[$g] ?? ''))) {
                continue;
            }
            $kicks = $presses ? array_values(array_filter($all, fn ($k) => isset($presses[$k['name']]))) : [$all[0]];

            $p = ['chances' => 0, 'mine' => 0, 'mate' => 0, 'landed' => 0, 'faked' => 0, 'far' => 0, 'unplaced' => 0,
                'high' => ['chances' => 0, 'mine' => 0, 'landed' => 0], 'through' => []];
            foreach ($chancesFrom as $c) {
                $t = $c['t'];
                if ($sideOf($c['src']) === $sideOf($g)
                    || (isset($diedAt[$g]) && $diedAt[$g] <= $t)
                    || collect($locked[$g] ?? [])->contains(fn ($iv) => $t >= $iv[0] && $t < $iv[1])) {
                    continue;
                }
                $ready = array_values(array_filter($kicks, fn ($k) => ! collect($presses[$k['name']] ?? [])->contains(fn ($at) => $at < $t && $t < $at + $k['cd'])));
                if (! $ready) {
                    continue;
                }
                // Within reach of a ready kick, from where both stood as the cast began.
                $range = in_array(null, array_column($ready, 'range'), true) ? null : max(array_column($ready, 'range'));
                if ($range !== null) {
                    $a = $this->placeAt($pos[$g] ?? [], $t);
                    $b = $this->placeAt($pos[$c['src']] ?? [], $t);
                    if (! $a || ! $b) {
                        $p['unplaced']++;

                        continue;
                    }
                    if (hypot($a[0] - $b[0], $a[1] - $b[1]) > $range + self::REACH_SLACK) {
                        $p['far']++;

                        continue;
                    }
                }
                $done = collect($finished[$c['src'].'|'.$c['id']] ?? [])->first(fn ($ft) => $ft > $t && $ft <= $t + self::CAST_WINDOW);
                $stop = collect($interrupts)->first(fn ($i) => $i['dst'] === $c['src'] && $i['stoppedId'] === $c['id'] && $i['t'] >= $t && $i['t'] <= $t + self::CAST_WINDOW)
                    // A kick the log writes as crowd control (Silence) stops the cast it lands in.
                    ?? collect($named)->first(fn ($n) => in_array($n['spell'], KickPriorities::LOGGED_AS_CONTROL, true) && $n['dst'] === $c['src']
                        && $n['t'] >= $t && $n['t'] <= ($c['channel'] ? $t + self::CAST_WINDOW : ($done ?? $t + self::CAST_WINDOW)));
                $outcome = match (true) {
                    $stop !== null && $credit($stop['src']) === $g => 'mine',
                    $stop !== null && $sideOf($credit($stop['src'])) === $sideOf($g) => 'mate',
                    $stop !== null => 'faked',
                    $c['channel'] => 'landed',
                    $done !== null => 'landed',
                    default => 'faked',   // cancelled, moved out of, or a fake cast: no one had to stop it
                };
                $p['chances']++;
                $p[$outcome]++;
                if ($c['tier'] === 'high') {
                    $p['high']['chances']++;
                    $p['high']['mine'] += $outcome === 'mine' ? 1 : 0;
                    $p['high']['landed'] += $outcome === 'landed' ? 1 : 0;
                }
                if ($outcome === 'landed') {
                    $p['through'][$c['name']] = ($p['through'][$c['name']] ?? 0) + 1;
                }
            }
            arsort($p['through']);
            $row['priority'] = $p;
        }
        unset($row);

        return $habits;
    }

    /** The [x, y] sampled nearest $t, if within PLACE_AGE of it: never interpolated across a gap. */
    private function placeAt(array $samples, float $t): ?array
    {
        $lo = 0;
        $hi = count($samples) - 1;
        if ($hi < 0) {
            return null;
        }
        while ($lo < $hi) {
            $mid = intdiv($lo + $hi, 2);
            if ($samples[$mid][0] < $t) {
                $lo = $mid + 1;
            } else {
                $hi = $mid;
            }
        }
        $best = null;
        foreach ([$lo - 1, $lo] as $i) {
            if (isset($samples[$i]) && abs($samples[$i][0] - $t) <= self::PLACE_AGE && ($best === null || abs($samples[$i][0] - $t) < abs($best[0] - $t))) {
                $best = $samples[$i];
            }
        }

        return $best ? [$best[1], $best[2]] : null;
    }

    /** One control or kick that landed: off target when the player was hitting someone else. */
    private function countOffTarget(array &$row, ?string $target, string $dst): void
    {
        if ($target === null) {
            return;
        }
        $row['control']++;
        $row['offTarget'] += $target !== $dst ? 1 : 0;
    }

    /** The top abilities by amount, with everything else summed into one "Other" row. */
    private function topAbilities(array $byAbility, int $keep = 10): array
    {
        uasort($byAbility, fn ($a, $b) => $b['amount'] <=> $a['amount']);
        $rows = [];
        $other = ['amount' => 0, 'hits' => 0, 'over' => 0];
        $i = 0;
        foreach ($byAbility as $spell => $v) {
            if ($v['amount'] <= 0 && $v['over'] <= 0) {
                continue;
            }
            if ($i++ < $keep) {
                $rows[] = ['spell' => $spell] + $v;
            } else {
                $other['amount'] += $v['amount'];
                $other['hits'] += $v['hits'];
                $other['over'] += $v['over'];
            }
        }
        if ($other['hits'] > 0) {
            $rows[] = ['spell' => 'Other'] + $other;
        }

        return $rows;
    }

    /**
     * Seconds with nothing pressed, exactly as specread.php counts it: between the first and the last
     * cast, a gap over IDLE_GAP counts its length beyond one global (1.5s), less any time spent
     * locked out in it.
     */
    private function idle(array $castTimes, array $lockedIv, float $alive): float
    {
        sort($castTimes);
        $idle = 0.0;
        $prev = null;
        foreach ($castTimes as $t) {
            if ($t > $alive) {
                break;
            }
            if ($prev !== null && $t - $prev > self::IDLE_GAP) {
                $idle += max(0, ($t - $prev - 1.5) - $this->cross($lockedIv, [[$prev + 1.5, $t]]));
            }
            $prev = $t;
        }

        return $idle;
    }

    /**
     * Losses the log and the spell data can show by themselves, for your side only.
     *
     * - An OFFENSIVE cooldown left sitting ready for at least one whole cooldown, counted from the
     *   gates to the first press, between presses, and from the last press to your death or the end.
     *   Cooldowns are the data's base values (rule 34): a talent that shortens one makes the real
     *   ready time longer, so this is a lower bound. Defensives are left out on purpose: a defensive
     *   held because nothing threatened you is not a loss.
     * - A defensive put on a teammate who was already immune (IMMUNITIES), taken from the overlap
     *   rows: the second one did nothing.
     */
    private function checks(array $tl, array $roster, callable $sideOf, array $deaths, array $metadata, array $overlaps): array
    {
        $duration = (float) ($metadata['durationInSeconds'] ?? 0);
        $diedAt = array_column($deaths, 't', 'who');
        $out = [];

        $presses = [];
        foreach ($tl['commitments'] as $c) {
            if (in_array($c['cat'], ['offensive', 'mixed'], true) && $sideOf($c['who']) === 'us' && ($c['cooldown'] ?? 0) >= 30) {
                $presses[$c['who'].'|'.$c['spell']][] = $c;
            }
        }
        foreach ($presses as $list) {
            usort($list, fn ($a, $b) => $a['t'] <=> $b['t']);
            $cd = (float) $list[0]['cooldown'];
            $end = min($diedAt[$list[0]['who']] ?? $duration, $duration);
            $ready = $list[0]['t'];
            for ($i = 1; $i < count($list); $i++) {
                $ready += max(0, $list[$i]['t'] - $list[$i - 1]['t'] - $cd);
            }
            $ready += max(0, $end - end($list)['t'] - $cd);
            $lost = (int) floor($ready / $cd);
            if ($lost >= 1) {
                $out[] = ['kind' => 'cooldown-ready', 'who' => $list[0]['who'], 'spell' => $list[0]['spell'],
                    'ready' => round($ready), 'cooldown' => (int) $cd, 'presses' => count($list), 'lost' => $lost];
            }
        }

        foreach ($overlaps['rows'] as $o) {
            if ($o['side'] === 'us' && in_array($o['first']['spell'], self::IMMUNITIES, true) && $o['second']['by'] !== null && $o['second']['by'] !== $o['on']) {
                $out[] = ['kind' => 'on-immune', 'who' => $o['second']['by'], 'spell' => $o['second']['spell'], 'on' => $o['on'],
                    'immunity' => $o['first']['spell'], 't' => round($o['t'], 1)];
            }
        }

        return $out;
    }

    // ------------------------------------------------------------------ goes

    /**
     * Goes as chains (match-review-operations.md, "What a go is"): offensive casts and CC that
     * landed on the enemy, linked from the chain's END; 5s links make a good go, links up to 10s
     * join only through an offensive cooldown and make a bad go; no offensive cooldown, no go.
     */
    private function goes(array $tl, array $roster, callable $sideOf, callable $credit, array $healers, array $dmg): array
    {
        $goes = ['us' => [], 'them' => []];

        foreach (['us', 'them'] as $side) {
            $other = $side === 'us' ? 'them' : 'us';
            $events = [];
            foreach ($tl['commitments'] as $c) {
                if ($sideOf($c['who']) === $side && in_array($c['cat'], ['offensive', 'mixed'], true)) {
                    $events[] = ['t' => $c['t'], 'end' => $c['t'] + self::OFFENSIVE_HOLD, 'spell' => $c['spell'], 'cat' => 'offensive', 'on' => null, 'by' => $c['who']];
                }
            }
            foreach ($tl['control'] as $c) {
                if (in_array($c['dr'], self::LOCKOUT, true) && $sideOf($c['on']) === $other && $sideOf($credit($c['by'])) === $side) {
                    $events[] = ['t' => $c['from'], 'end' => $c['to'], 'spell' => $c['spell'], 'cat' => 'control', 'on' => $c['on'], 'by' => $credit($c['by'])];
                }
            }
            usort($events, fn ($a, $b) => $a['t'] <=> $b['t']);

            $chains = [];
            $cur = [];
            $end = -INF;
            $endByOffensive = false;
            foreach ($events as $e) {
                $gap = $e['t'] - $end;
                $loose = $e['cat'] === 'offensive' || $endByOffensive;
                if ($cur && ($gap > self::LOOSE_LINK || ($gap > self::TIGHT_LINK && ! $loose))) {
                    $chains[] = $cur;
                    $cur = [];
                    $end = -INF;
                    $endByOffensive = false;
                }
                $e['gap'] = $cur ? round(max(0, $e['t'] - $end), 1) : 0.0;
                $cur[] = $e;
                if ($e['end'] >= $end) {
                    $end = $e['end'];
                    $endByOffensive = $e['cat'] === 'offensive';
                }
            }
            if ($cur) {
                $chains[] = $cur;
            }

            foreach ($chains as $ch) {
                $offs = array_values(array_filter($ch, fn ($e) => $e['cat'] === 'offensive'));
                if (! $offs) {
                    continue;
                }
                $from = $ch[0]['t'];
                $to = max(end($offs)['t'] + self::GO_TAIL, max(array_column($ch, 'end')));
                $hit = [];
                foreach ($dmg as $x) {
                    if ($x['t'] >= $from && $x['t'] <= $to && $sideOf($x['dst']) === $other && $sideOf($credit($x['src'])) === $side) {
                        $hit[$x['dst']] = ($hit[$x['dst']] ?? 0) + $x['amount'];
                    }
                }
                arsort($hit);
                $target = array_key_first($hit);
                foreach ($ch as &$e) {
                    if ($e['cat'] === 'control') {
                        $e['role'] = ($healers[$other] ?? null) === $e['on'] ? 'healer' : ($e['on'] === $target ? 'target' : 'cross');
                    }
                }
                unset($e);
                $goes[$side][] = ['from' => $from, 'to' => $to, 'casts' => $ch, 'target' => $target,
                    'firstOffensive' => $offs[0]['t'], 'maxGap' => max(array_column($ch, 'gap'))];
            }
        }

        return $goes;
    }

    private function describeGo(array $go, string $side, string $other, array $tl, array $deaths, array $locked, array $healers,
        array $roster, callable $sideOf, callable $credit, array $dmg, array $interrupts, array $goes): array
    {
        [$from, $to] = [$go['from'], $go['to']];
        $defs = array_values(array_filter($tl['commitments'], fn ($c) => $sideOf($c['who']) === $other && $c['cat'] === 'defensive' && $c['t'] >= $from && $c['t'] <= $to));
        $drained = count(array_filter($tl['commitments'], fn ($c) => $sideOf($c['who']) === $other && $c['cat'] === 'defensive' && $c['t'] < $from && $from < $c['t'] + $c['cooldown']));
        $kill = collect($deaths)->first(fn ($d) => $d['side'] === $other && $d['t'] >= $from && $d['t'] <= $to);
        $killLater = collect($deaths)->contains(fn ($d) => $d['side'] === $other && $d['t'] >= $from && $d['t'] <= $to + self::KILL_LATER);

        // Peak burst: the 6s of this go with the most damage from the attacking DPS.
        $hits = array_values(array_filter($dmg, function ($x) use ($credit, $sideOf, $roster, $side, $other, $from, $to) {
            $who = $credit($x['src']);

            return $x['t'] >= $from && $x['t'] <= $to && $sideOf($x['dst']) === $other && $sideOf($who) === $side && isset($roster[$who]) && ! $roster[$who]['healer'];
        }));
        $peak = ['sum' => 0, 'from' => $from];
        for ($i = 0, $j = 0, $run = 0; $i < count($hits); $i++) {
            $run += $hits[$i]['amount'];
            while ($hits[$i]['t'] - $hits[$j]['t'] > self::PEAK) {
                $run -= $hits[$j]['amount'];
                $j++;
            }
            if ($run > $peak['sum']) {
                $peak = ['sum' => $run, 'from' => $hits[$j]['t']];
            }
        }
        $byAbility = [];
        $byPlayer = [];
        $burstRows = [];
        foreach ($hits as $x) {
            if ($x['t'] >= $peak['from'] && $x['t'] <= $peak['from'] + self::PEAK) {
                $who = $credit($x['src']);
                $byAbility[$roster[$who]['name'].': '.$x['spell']] = ($byAbility[$roster[$who]['name'].': '.$x['spell']] ?? 0) + $x['amount'];
                $byPlayer[$who] = ($byPlayer[$who] ?? 0) + $x['amount'];
                $k = $who.'|'.$x['spell'];
                $burstRows[$k] ??= ['who' => $who, 'spell' => $x['spell'], 'amount' => 0];
                $burstRows[$k]['amount'] += $x['amount'];
            }
        }
        arsort($byAbility);
        usort($burstRows, fn ($a, $b) => $b['amount'] <=> $a['amount']);
        $defHealer = $healers[$other] ?? null;
        $atkHealer = $healers[$side] ?? null;
        $peakWin = [[$peak['from'], $peak['from'] + self::PEAK]];
        $peakKicks = array_filter($interrupts, fn ($x) => $x['t'] >= $peak['from'] && $x['t'] <= $peak['from'] + self::PEAK && $sideOf($credit($x['src'])) === $side && $x['dst'] === $defHealer);
        $peakCcBy = array_values(array_unique(array_map(fn ($c) => $credit($c['by']), array_filter($tl['control'], fn ($c) => $c['on'] === $defHealer
            && in_array($c['dr'], self::LOCKOUT, true) && $c['from'] < $peak['from'] + self::PEAK && $c['to'] > $peak['from']))));
        $goCcOnHealerBy = array_values(array_unique(array_map(fn ($c) => $credit($c['by']), array_filter($tl['control'], fn ($c) => $c['on'] === $defHealer
            && in_array($c['dr'], self::LOCKOUT, true) && $c['from'] >= $from && $c['from'] <= $to))));
        $burst = [[$go['firstOffensive'] - 1, $go['firstOffensive'] + 4]];

        return [
            'side' => $side,
            'from' => $from,
            'to' => round($to, 2),
            'good' => $go['maxGap'] <= self::TIGHT_LINK,
            'chain' => implode(', ', array_map(fn ($e) => $e['spell'].(isset($e['role']) ? ' > '.$e['role'] : ''), $go['casts'])),
            // The go as rows, for drawing it like a guide sequence: each link in order, who pressed
            // or applied it, on whom, seconds from the go's start, and the gap that joined it.
            'links' => array_map(fn ($e) => [
                't' => round($e['t'] - $from, 1), 'spell' => $e['spell'], 'cat' => $e['cat'],
                'role' => $e['role'] ?? null, 'by' => $e['by'] ?? null, 'on' => $e['on'], 'gap' => $e['gap'],
            ], $go['casts']),
            'forced' => array_map(fn ($c) => ['t' => round($c['t'] - $from, 1), 'spell' => $c['spell'], 'who' => $c['who']], $defs),
            'burst' => array_slice($burstRows, 0, 6),
            'target' => $go['target'],
            'healerCc' => count(array_filter($go['casts'], fn ($e) => ($e['role'] ?? null) === 'healer')),
            'defs' => count($defs),
            'defNames' => array_column($defs, 'spell'),
            'drained' => $drained,
            'kill' => $kill ? $kill['who'] : null,
            'killLater' => $killLater,
            'peak' => [
                'damage' => $peak['sum'],
                'joint' => count($byPlayer) >= 2 && min($byPlayer) / max(1, array_sum($byPlayer)) >= 0.25,
                'healerLocked' => $defHealer ? round($this->cross($locked[$defHealer], $peakWin), 1) : 0.0,
                'healerKicked' => count($peakKicks) > 0,
                'healerCcBy' => $peakCcBy,
                'abilities' => array_slice($byAbility, 0, 5, true),
            ],
            'ownHealerLockedAtCds' => $atkHealer ? $this->cross($locked[$atkHealer], $burst) > 0 : false,
            'healerCcBy' => $goCcOnHealerBy,
        ];
    }

    // ------------------------------------------------------------------ deaths

    private function killRead(array $d, array $tl, array $dmg, array $locked, array $healers, array $roster, callable $sideOf, callable $credit, array $goes, array $extraHits = []): array
    {
        $killer = $d['side'] === 'us' ? 'them' : 'us';
        $win = array_values(array_filter($dmg, fn ($x) => $x['dst'] === $d['who'] && $x['t'] <= $d['t'] + 0.05 && $x['t'] >= $d['t'] - 10));
        $shares = [];
        $abilities = [];
        $schools = [];
        foreach ($win as $x) {
            $who = $credit($x['src']);
            $key = isset($roster[$who]) ? $roster[$who]['name'] : 'pets/other';
            $shares[$key] = ($shares[$key] ?? 0) + $x['amount'];
            // The same ten seconds by ability (version 13): what killed them, not only who.
            $abilities[$key.'|'.$x['spell']] = ($abilities[$key.'|'.$x['spell']] ?? 0) + $x['amount'];
            // Physical or magic (version 14): a school mask with any bit past physical is magic
            // (Chaos and Shadowstrike included), which is what a magic-only defensive meets.
            $kind = (($x['school'] ?? 1) & ~1) ? 'magic' : 'physical';
            $schools[$kind] = ($schools[$kind] ?? 0) + $x['amount'];
        }
        arsort($shares);
        arsort($abilities);
        $total = max(1, array_sum($shares));
        $kb = end($win) ?: null;
        $before = null;
        foreach ($win as $x) {
            if ($x === $kb) {
                break;
            }
            $before = $x['hpAfter'] ?? $before;
        }

        $healer = $healers[$d['side']] ?? null;
        $state = 'none';
        $endedAgo = null;
        if ($healer === $d['who']) {
            $state = 'was the kill';
        } elseif ($healer) {
            foreach ($locked[$healer] as [$a, $b]) {
                if ($a <= $d['t'] && $b >= $d['t'] - 0.1) {
                    $state = 'locked';
                } elseif ($b < $d['t'] && $b >= $d['t'] - 10 && $state === 'none') {
                    $state = 'ended';
                    $endedAgo = round($d['t'] - $b, 1);
                }
            }
        }

        $go = collect($goes[$killer])->first(fn ($g) => $g['from'] <= $d['t'] && $g['to'] >= $d['t'] - 0.1);

        // Their health through the go (version 14): one reading a second from the go's start (at most
        // HP_SPAN before the death, HP_SPAN/2 when no go was running) to the death. Damage lines carry
        // the target's health after the hit (checked 2026-10-12: 3,976 of 3,976 lines), so a heal shows
        // at the next hit. Before any hit: full. The healer's lockout in the same stretch beside it.
        $span = $go ? min(self::HP_SPAN, max(3.0, $d['t'] - $go['from'])) : self::HP_SPAN / 2;
        $start = max(0.0, $d['t'] - $span);
        $readings = array_values(array_filter($dmg, fn ($x) => $x['dst'] === $d['who'] && $x['hpAfter'] !== null && $x['t'] <= $d['t'] + 0.05));
        $hp = [];
        $j = 0;
        $last = 100.0;
        for ($s = (int) ceil($d['t'] - $start); $s >= 1; $s--) {
            while ($j < count($readings) && $readings[$j]['t'] <= $d['t'] - $s) {
                $last = $readings[$j++]['hpAfter'];
            }
            // A max-health change mid-fight can put a reading past 100% (2 of 681 deaths, 12 Oct).
            $hp[] = (int) max(0, min(100, round($last)));
        }
        $hp[] = 0;
        $healerLocked = $healer && $healer !== $d['who']
            ? array_values(array_filter(array_map(fn ($iv) => [round(min(count($hp) - 1, $d['t'] - $iv[0]), 1), round(max(0, $d['t'] - $iv[1]), 1)],
                $locked[$healer] ?? []), fn ($iv) => $iv[0] > $iv[1]))
            : [];

        $defs = array_values(array_filter($tl['commitments'], fn ($c) => $sideOf($c['who']) === $d['side'] && $c['cat'] === 'defensive' && $c['t'] >= $d['t'] - 30 && $c['t'] <= $d['t']));
        $medallion = $healer ? array_values(array_map(fn ($c) => $c['t'], array_filter($tl['commitments'], fn ($c) => $c['who'] === $healer && $c['spell'] === "Gladiator's Medallion" && $c['t'] <= $d['t']))) : [];

        return [
            't' => $d['t'],
            'who' => $d['who'],
            'side' => $d['side'],
            'killingBlow' => $kb ? ['spell' => $kb['spell'], 'amount' => $kb['amount'], 'hpBefore' => $before] : null,
            'shares' => array_map(fn ($v) => round(100 * $v / $total), array_slice($shares, 0, 4, true)),
            'abilities' => array_map(function ($k, $v) use ($total) {
                [$name, $spell] = explode('|', $k, 2);

                return ['name' => $name, 'spell' => $spell, 'amount' => $v, 'pct' => round(100 * $v / $total)];
            }, array_keys(array_slice($abilities, 0, 6, true)), array_slice($abilities, 0, 6, true)),
            'healer' => ['state' => $state, 'endedAgo' => $endedAgo, 'medallionUsedAt' => $medallion],
            'goStartedAgo' => $go ? round($d['t'] - $go['from'], 1) : null,
            // Seconds before the death run from count(hp)-1 down to 0; healerLocked spans in the same terms.
            'schools' => ['physical' => (int) round(100 * ($schools['physical'] ?? 0) / $total), 'magic' => (int) round(100 * ($schools['magic'] ?? 0) / $total)],
            'hp' => $hp,
            'hits' => $this->hitsOn($d, count($hp) - 1, array_merge($dmg, $extraHits), $roster, $credit),
            'healerLocked' => $healerLocked,
            'defensives30s' => array_map(fn ($c) => ['spell' => $c['spell'], 'who' => $roster[$c['who']]['name'] ?? '?', 'ago' => round($d['t'] - $c['t'])], $defs),
        ];
    }

    /**
     * Every hit on the dying player over the seconds `hp` covers, oldest first (version 19), so the
     * card can draw each one rather than a total. `amount` reached their health, `shield` is what a
     * shield took (a hit it took whole has amount 0 and hp null), `drop` and `cover` are those two in
     * points of their maximum health, overkill left out, and `hp` their health after it.
     */
    private function hitsOn(array $d, int $span, array $all, array $roster, callable $credit): array
    {
        $on = array_filter($all, fn ($x) => $x['dst'] === $d['who'] && $x['t'] <= $d['t'] + 0.05 && $x['t'] >= $d['t'] - $span - 1);
        usort($on, fn ($a, $b) => $a['t'] <=> $b['t']);

        $max = null;
        $hits = [];
        foreach ($on as $x) {
            // A hit a shield took whole carries no health, so it borrows the last maximum seen.
            $max = ($x['hpMax'] ?? 0) > 0 ? $x['hpMax'] : $max;
            if ($x['t'] < $d['t'] - $span) {
                continue;
            }
            $who = $credit($x['src']);
            $whole = ! array_key_exists('hpAfter', $x);
            $amount = $whole ? 0 : $x['amount'];
            $shield = $whole ? $x['amount'] : ($x['absorbed'] ?? 0);
            $hits[] = [
                'ago' => round(max(0, $d['t'] - $x['t']), 2),
                'by' => isset($roster[$who]) ? $roster[$who]['name'] : 'pets/other',
                'spell' => $x['spell'],
                'amount' => $amount,
                'shield' => $shield,
                'crit' => $x['crit'] ?? false,
                'hp' => $x['hpAfter'] ?? null,
                'drop' => $max ? round(100 * max(0, $amount - ($x['over'] ?? 0)) / $max, 1) : 0,
                'cover' => $max ? round(100 * $shield / $max, 1) : 0,
            ];
        }

        return $hits;
    }

    // ------------------------------------------------------------------ the rest

    /**
     * Defensives each side spent before the first death, and how many outside the other side's goes.
     * `beforeLockout` (version 7): the presser was locked out within BEFORE_LOCKOUT seconds after.
     * A defensive has to go out before its owner loses the chance to press it, so one pressed then
     * is not "outside their go" in any sense that matters (the 3 Oct game this came from: Pain
     * Suppression held at 14s, the healer locked out 15.8-24.7s, the Druid dead at 22.8s).
     */
    private function defensives(array $tl, callable $sideOf, array $goes, float $firstDeath, array $roster, array $locked): array
    {
        $out = [];
        foreach (['us' => 'them', 'them' => 'us'] as $side => $opp) {
            $spent = array_values(array_filter($tl['commitments'], fn ($c) => $sideOf($c['who']) === $side && $c['cat'] === 'defensive' && $c['t'] <= $firstDeath));
            $isOutside = fn ($c) => ! collect($goes[$opp])->contains(fn ($g) => $c['t'] >= $g['from'] && $c['t'] <= $g['to']);
            $before = fn ($c) => collect($locked[$c['who']] ?? [])->contains(fn ($iv) => $iv[0] > $c['t'] && $iv[0] <= $c['t'] + self::BEFORE_LOCKOUT);
            $out[$side] = [
                'spent' => count($spent),
                'outsideTheirGoes' => count(array_filter($spent, $isOutside)),
                'rows' => array_map(fn ($c) => ['t' => $c['t'], 'spell' => $c['spell'], 'who' => $c['who'], 'outside' => $isOutside($c), 'beforeLockout' => $before($c)], $spent),
            ];
        }

        return $out;
    }

    /**
     * Was each defensive needed? (version 9). The second of the three questions for reading a
     * defensive (match-review-operations.md), stored so pages that read only stored data can ask
     * it. Until now only tools/match-review/warrant.php could, from the raw log. Each row gains:
     *
     * - `on`: whom it went on: the cast's own target when that was a teammate (Pain Suppression),
     *   otherwise its presser;
     * - `hp` and `ttl`: that player's health, and their time to live at the damage rate of the 3s
     *   before (health / incoming per second; absorbs are not counted, so it reads long);
     * - `reasons`, warrant.php's: `danger` (5s or less to live, or 35% health or lower), `cc` (a
     *   lockout came off the target as it was pressed), `focus` (an enemy offensive cooldown pressed
     *   in the 12s before), `alone` (a damage dealer pressed it while their healer was locked out);
     * - `needed`: danger or cc. A needed press is never a mistake to fix.
     *
     * warrant.php's replay (taking each defensive's reduction off the hits it covered) stays a
     * research step; it needs per-spell reduction values this does not carry.
     */
    private function warrant(array $defensives, array $named, array $dmg, array $locked, array $healers, array $tl, callable $sideOf, callable $credit): array
    {
        $hits = [];
        $health = [];
        foreach ($dmg as $x) {
            $hits[$x['dst']][] = [$x['t'], $x['amount']];
            if ($x['hpAfter'] !== null) {
                $health[$x['dst']][] = [$x['t'], $x['hpAfter'], $x['hpNow']];
            }
        }
        $offensive = [];
        foreach ($tl['commitments'] as $c) {
            if (in_array($c['cat'], ['offensive', 'mixed'], true)) {
                $offensive[$sideOf($c['who'])][] = (float) $c['t'];
            }
        }

        foreach ($defensives as $side => &$block) {
            foreach ($block['rows'] as &$row) {
                $t = (float) $row['t'];
                $cast = collect($named)->first(fn ($n) => $credit($n['src']) === $row['who'] && $n['spell'] === $row['spell'] && abs($n['t'] - $t) <= 0.1);
                $on = $cast && $sideOf($cast['dst']) === $side ? $cast['dst'] : $row['who'];

                $last = null;
                foreach ($health[$on] ?? [] as $h) {
                    if ($h[0] > $t + 0.05) {
                        break;
                    }
                    $last = $h;
                }
                $incoming = array_sum(array_map(fn ($h) => $h[1], array_filter($hits[$on] ?? [], fn ($h) => $h[0] >= $t - 3 && $h[0] <= $t + 0.05))) / 3;
                $ttl = $last && $last[2] !== null && $incoming > 0 ? round($last[2] / $incoming, 1) : null;
                $hp = $last ? $last[1] : null;

                $reasons = [];
                if (($ttl !== null && $ttl <= 5) || ($hp !== null && $hp <= 35)) {
                    $reasons[] = 'danger';
                }
                if (collect($locked[$on] ?? [])->contains(fn ($iv) => $iv[1] >= $t - 0.1 && $iv[1] <= $t + 0.5 && $iv[0] < $t)) {
                    $reasons[] = 'cc';
                }
                $enemy = $side === 'us' ? 'them' : 'us';
                if (collect($offensive[$enemy] ?? [])->contains(fn ($x) => $x <= $t && $x >= $t - 12)) {
                    $reasons[] = 'focus';
                }
                $healer = $healers[$side] ?? null;
                if ($healer && $row['who'] !== $healer && collect($locked[$healer] ?? [])->contains(fn ($iv) => $t >= $iv[0] && $t <= $iv[1])) {
                    $reasons[] = 'alone';
                }

                $row += ['on' => $on, 'hp' => $hp, 'ttl' => $ttl, 'reasons' => $reasons,
                    'needed' => in_array('danger', $reasons, true) || in_array('cc', $reasons, true)];
            }
            unset($row);
        }
        unset($block);

        return $defensives;
    }

    /** Two different defensives on one player at once for a second or more, before the first death. */
    private function overlaps(array $tl, array $buffs, callable $sideOf, float $firstDeath): array
    {
        $names = array_unique(array_column(array_filter($tl['commitments'], fn ($c) => $c['cat'] === 'defensive'), 'spell'));
        $db = array_values(array_filter($buffs, fn ($b) => in_array($b['name'], $names, true)));
        $out = ['us' => 0, 'them' => 0, 'rows' => []];
        for ($i = 0; $i < count($db); $i++) {
            for ($j = $i + 1; $j < count($db); $j++) {
                $both = min($db[$i]['to'], $db[$j]['to']) - max($db[$i]['from'], $db[$j]['from']);
                if ($db[$i]['on'] === $db[$j]['on'] && $db[$i]['name'] !== $db[$j]['name'] && $db[$i]['from'] <= $firstDeath && $both >= 1.0) {
                    $out[$sideOf($db[$i]['on'])]++;
                    // The one applied SECOND is the overlap: it went on while the first was up.
                    [$first, $second] = $db[$i]['from'] <= $db[$j]['from'] ? [$db[$i], $db[$j]] : [$db[$j], $db[$i]];
                    $out['rows'][] = [
                        'side' => $sideOf($db[$i]['on']), 'on' => $first['on'], 't' => $second['from'], 'seconds' => round($both, 1),
                        'first' => ['spell' => $first['name'], 'by' => $first['by'] ?? null],
                        'second' => ['spell' => $second['name'], 'by' => $second['by'] ?? null],
                    ];
                }
            }
        }

        return $out;
    }

    private function kicks(array $interrupts, callable $sideOf, callable $credit, array $healers, array $goes): array
    {
        $out = [];
        foreach ($interrupts as $x) {
            $side = $sideOf($credit($x['src']));
            if ($side === null) {
                continue;
            }
            $out[] = [
                'side' => $side,
                'onHealer' => ($healers[$sideOf($x['dst'])] ?? null) === $x['dst'],
                'inOwnGo' => collect($goes[$side])->contains(fn ($g) => $x['t'] >= $g['from'] && $x['t'] <= $g['to']),
            ];
        }

        return $out;
    }

    /** Both teams' MMR from ARENA_MATCH_END (fields 3 and 4); ours is the one the metadata recorded. */
    private function mmr(?array $end, array $metadata): array
    {
        $ours = $metadata['playerTeamRating'] ?? null;
        if ($end === null || $ours === null || ! isset($end[3], $end[4])) {
            return ['us' => $ours, 'them' => null];
        }

        return ['us' => (int) $ours, 'them' => (int) $end[3] === (int) $ours ? (int) $end[4] : (int) $end[3]];
    }

    private function players(array $metadata, array $roster, callable $sideOf, ?string $logger, array $kit = []): array
    {
        $out = [];
        foreach ($metadata['units'] ?? [] as $u) {
            if (! isset($roster[$u['id']])) {
                continue;
            }
            $spec = $this->arena->specForExternalId((string) $u['spec']);
            $out[] = [
                'guid' => $u['id'],
                'name' => $u['name'],
                'spec' => trim(($spec?->name ?? '?').' '.($spec?->gameClass?->name ?? '')),
                'specExternalId' => (int) $u['spec'],
                'classSlug' => $spec?->gameClass?->slug,
                'side' => $sideOf($u['id']),
                'healer' => $roster[$u['id']]['healer'],
                'logger' => $u['id'] === $logger,
                'ilvl' => $kit[$u['id']]['ilvl'] ?? null,
                'pvpTalents' => $kit[$u['id']]['pvpTalents'] ?? [],
                'kit' => $kit[$u['id']]['abilities'] ?? null,
            ];
        }

        return $out;
    }

    // ------------------------------------------------------------------ intervals

    private function union(array $iv): array
    {
        usort($iv, fn ($a, $b) => $a[0] <=> $b[0]);
        $out = [];
        foreach ($iv as [$a, $b]) {
            if ($out && $a <= $out[count($out) - 1][1]) {
                $out[count($out) - 1][1] = max($out[count($out) - 1][1], $b);
            } else {
                $out[] = [$a, $b];
            }
        }

        return $out;
    }

    private function len(array $iv): float
    {
        return array_sum(array_map(fn ($x) => $x[1] - $x[0], $iv));
    }

    private function cross(array $a, array $b): float
    {
        $s = 0;
        foreach ($a as $x) {
            foreach ($b as $y) {
                $s += max(0, min($x[1], $y[1]) - max($x[0], $y[0]));
            }
        }

        return $s;
    }

    /** Same clock as ArenaMomentService::seconds(): only differences matter. */
    private function seconds(string $line): ?float
    {
        if (! preg_match('#^(\d+)/(\d+)/(\d+) (\d+):(\d+):(\d+)\.(\d+)#', $line, $m)) {
            return null;
        }

        return mktime((int) $m[4], (int) $m[5], (int) $m[6], (int) $m[1], (int) $m[2], (int) $m[3]) + (float) ('0.'.$m[7]);
    }
}
