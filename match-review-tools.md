# Match Review — The Tools, and What an AI Analysis Needs

Written 2026-10-01 from Chriso's notes on the AI match analysis. Two things: **a list of every tool
the analysis has had to build, what it is and why it was made**, so the next analysis starts from
them instead of rebuilding them; and **answers to what the analysis depends on**, from what
actually happened in the 26 Sep and 30 Sep reviews.

The method each tool implements is in `match-review-operations.md`; the findings are in
`match-review-analysis.md`. This file is the index between them.

---

## Why this list exists

Chriso's observation: a cheaper model (Haiku 4.5) asked a question the saved analysis cannot
answer spends about as many tokens as a stronger one, because it has to do the same work. A
stronger model (Opus) answers from what is saved, but also writes one-off scripts in its
scratchpad to get there. Those scripts are lost when the session ends.

**The expensive part of an answer is reading the log, not reasoning about it.** A 3v3 game is tens
of thousands of lines, and every new question means parsing them again. A saved tool turns that
into "run one command, read a table", which any model can do cheaply. So every question answered
by a one-off script should leave behind either a saved tool or a line here saying what the script
did, so the next one is written in minutes, not rediscovered.

---

## Saved tools (`tools/match-review/`)

Run from the repo root through PowerShell (`php -d memory_limit=1G tools/match-review/<tool>`).
Their JSON and text output is gitignored: it names other players.

| Tool | What it is | Why it was made |
|---|---|---|
| `rosters.py` | Every 3v3 game of the 26 Sep team: result, both MMRs, enemy specs → `games.json` | the review table needs one row per game before anything can be grouped |
| `experience.php [games file]` | Blizzard profile lookup for every player: highest 3v3, Gladiator/Legend seasons, best rank → `experience.json` (adds to it) | early-season MMR is deflated; experience says how strong an opponent really was |
| `killread.php` (`--me --mate --date`, `HH:MM` for detail) | The team read: goes as chains, drain, bait, utilities, healer sustain, CC timing, peak burst, the kill read, the review table | "why did we win or lose", in the go model |
| `goread.php "YYYY-MM-DD HH:MM" [from-to ...]` (`--user --hp=Name,Name`) | One stored round: each go's links at their round time, then for each stretch every lockout span, each player's health a second at a time, and every cast. Reads `arena_rounds` (version 16+), no raw log | checking the go model against the video (2026-10-26): a go that started 16s before its damage, one that ran 105s |
| `pressureread.php` (`--show="YYYY-MM-DD HH:MM" --drop --recover --lead`) | Goes found from pressure first: every fall of a player's health, with the other side's cooldowns and control attached, and the cooldowns that moved nobody. The prototype of `FallsService` | the go rule (2026-10-26): falls were the reading Chriso agreed on video |
| `gorule.php`, `gomodel.php` (`--anchor --gap --live`), `pressure.php` | Rules that cut goes by cooldown timing, against today's, over every round and by comp; commitment against pressure a few seconds at a time | kept as the record of what failed and why (`match-review-operations.md`, "What the tests showed") |
| `warrant.php` (`--mate=Name\|* --date=YYYY-MM-DD --only=HH:MM,…`) | Every defensive and Medallion: what it broke, health and time to live, a verdict. Defaults to the 26 Sep team (`--mate=Hozzaarr`); `--mate=*` reads every game of `ME` | "was the trinket warranted, was the second defensive needed" |
| `rotation.php NAME` (`--with --date`) | One player: talents from the log, casts a minute, damage by ability, the casts around each major cooldown, resource and buffs at each press | the source for a class guide, and "how does this player play" |
| `specread.php` (`--spec --col --with --deaths --bracket`; a column's sixth field `+Talent`/`-Talent` filters by build; `--bracket="Rated Solo Shuffle"` reads each round, with the result known for the logging player only) | One spec, several players side by side, per minute alive: output, presses, idle time, CC landed, cooldown use, defensives with health at press, uptimes; and one player's deaths | "how does my Feral differ from a higher-rated one" |
| `feralread.php` (`--col --with --windows`) | Feral only: combo points per finisher, free Bites, every proc's fate (spent on what, or expired), bleeds inside Tiger's Fury, presses after Tiger's Fury, Incarnation windows cast by cast, damage per press and per energy, damage mix inside goes | Chriso's questions about Rastic's Bite build, 2026-10-01 |
| `sessionread.php` (`--me --group=Label:date[:+Name\|-Name] --bracket --detail`) | One player's games split into groups by date and by whether a named partner was in them, read from the stored per-game analysis (no raw log): win rate, enemy Gladiator seasons, goes and kills both ways, and the player's own lockout, healer CC, Medallion and Pain Suppression at each first death | "I won with one partner and lost with everyone else: was it me?", 2026-10-01 |
| `patternread.php` (`--user`) | Every stored game of one user pooled by the character that logged it, per bracket: kill rate of our goes by condition (their healer locked at our peak, our healer locked at our cooldowns, drain, my CC on their healer), our healer at our first death, Medallion up at it, my lockout a minute in wins and losses, and each of my deaths with the defensives I pressed in the 30s before it | "which of one session's patterns hold over every game", 2026-10-02. Compare conditions across all goes: a kill in a lost game is close to impossible by definition |
| `cdledger.php` (`--user --bracket --cds --games`) | The cooldown ledger, over every stored game, with every cooldown resolved from the player's own logged talents: our big answers down at each of their goes and whether it killed (also inside bands of game time), our answers down when we went and whether their next go killed, and each defensive's trade against the offensives that drew it | "is drain the root, or is it cooldown timing?", 2026-10-02. The third of the three questions in `match-review-operations.md`, *Reading defensives* |
| `dispelread.php` (`--me --since`) | Every Disc Priest's dispels against the chance to dispel: seconds their team carried a debuff Purify has been seen removing in the archive, removals per minute of that, split by pressure (team damage taken, own lockout, own Psychic Screams), and teammates left in purifiable CC with the priest free | "do I dispel less because of the pressure?", 2026-10-02. The pattern for any rate claim: divide by the chance to do it before comparing players |
| `kickread.php` (`--class --me --since`) | Kicks against the chance to kick: enemy crowd control WITH A CAST TIME while each player of a class was alive, not locked out and had his interrupt ready; did he stop it, did a teammate, or did it land, and how long after the cast began his interrupt came | "he didn't have the reaction time to stop their CC", 2026-10-03. Instant stuns and fears are never chances |
| `ccvariants.py` | Auras that share a control's name but that the app does not count as control, with how often their target casts through them | Cosmetic Polymorphs and Hexes were not counted, 2026-12-28. Add what it finds to `control-auras.json` |
| `ccavoid.php` | Every way enemy crowd control failed to land, from the raw logs: misses by spell and reason (IMMUNE, ABSORB is only the damage), control that hit a pet or totem, control dispelled off a teammate and by what (Purify, Reverse Magic, Mass Dispel), cast-time control that started and never finished (not kicked) with what the other team pressed meanwhile, and Freezing Traps that caught nobody | "can we show the crowd control a team avoids?", 2026-11-06. 858 games: 9,888 control casts started, 616 never finished; 1,551 traps, 1,347 caught someone |
| `ccimmune.php` | Crowd control that missed a player as IMMUNE: diminishing returns (the third of a kind in 18s) or a buff up, and which buffs are up at a miss far more often than at a landing (what actually protects: Precognition, Nullifying Shroud, Anti-Magic Shell, Divine Shield, Phase Shift, Blessing of Spellwarding...), own or a teammate's | same day: 2,238 such misses, 453 diminishing returns. Grounding Totem is not here: a grounded spell is a miss on the totem itself |
| `kickpriority.php` (`--since --write`) | Each spec's published kick priorities (`data/kick-priorities/priorities.json`) against the archive: casts begun, finished and stopped for every listed cast, found by spell id (a Chinese client writes Polymorph as its own name), the casts it never sees stopped, and the casts stopped often that no list names. `--write` updates `evidence.json`, which the site and the measure read; counts only, no names, so it is committed | "can we integrate rank one guides into the app", 2026-10-16 |
| `dmgcheck.php {raw log}` | Our damage per player beside what an in-game meter adds: the part of hits a shield took, hits a shield took whole (`SPELL_MISSED ABSORB`), and damage onto the other team's pets and totems; healing, absorbs and overheal | "WoW's damage reads different from ours", 2026-10-28: the card matched the log spell by spell; the gap was shields (568k ours, 1.34M with shields, for one player into a Disc) and pets. Since version 17 the card counts all of it, so `meter?` plus `pets etc` is the card's figure for a player without a pet. A swing a shield took whole can be logged as a miss, a 0 hit, or both: the miss counts only alone (908 of 1,945 had the twin over 40 logs) |
| `empowered.php` (`scan`, `report`, `build`, `spike`) | Empowered casts for every spec (`docs/class-mechanics.md`): which buffs change a spec's main abilities, which press gives each, what stacking does. **Proposes only**: `data/empowered-casts/reviewed.json` decides what reaches PvP Guides. `spike` prints one game's casts of one ability hit by hit | "a process for class synergies when a patch lands", 2026-10-31 |
| `planread.php {guide} ["YYYY-MM-DD HH:MM"]` (`--plan --blueprint --as --gap --link --windows --from --join --min --lead --user`) | A plan from the site, or a rules file, held against stored rounds of its team: each attempt, each step's owner, and whether a missing step was on cooldown, locked out, dead or free; where the team's control landed; attempts anchored on their healer being locked; a blueprint read of the opener, cycle, big go and kill-target control. Reads `arena_rounds` (version 16+), no raw log. "no kit" is not proof of a talent not taken | "overlay a plan over a match", 2026-11-01; `docs/plan-overlay.md` |
| `cdaudit.php` (`--min --spec --user --n`) | Cooldowns against real presses, per build: pressed but missing from the stored kit; pressed sooner than the cooldown, as a fixed floor or spread; never as fast as the cooldown; control that never shows as control. **Proposes only** | The kit gap behind Incarnation and Scatter Shot, 2026-11-01; `docs/plan-overlay.md`, "Keeping cooldowns right" |
| `disc-penance.php`, `disc-radiance.php`, `disc-timers.php` | Disc's hand measures: every Penance by its buffs, bolts and gross healing; Evangelism to Radiance to Harsh Discipline; how long empowers are held and how often they run out | The Disc worked example in `docs/class-mechanics.md` |
| `tagaudit.php` (`--since --min`) | The tag audit: every spell pressed in the archive, set beside its tags. For each press it records whether the target was in danger, whether either team was in a go, whether the caster was locked out, and the caster's damage done and taken after against before. Proposals go to `storage/app/private/match-review/tag-proposals.json`: untagged spells that look defensive, offensive or both; tags the use contradicts; defensives under the timeline's 45s floor; spells with no cooldown in the data; untagged spells pressed before deaths. **Proposes only; never writes a classification file** | "the features miss what the tags miss", 2026-10-04: Vanish untagged, Feint tagged but under the floor |
| `php artisan wow:population` | Every archived game measured with RoundAnalysisService for **every player in it** (hashed, `storage/app/population/`), then per-spec norms this season, habit and go outcome tables, and the evidence table each Basics line quotes → `data/population/norms.json` | "learn from everyone in the game, not only the logger", 2026-10-06 (`docs/learning/population-findings-2026-10-06.md`) |
| `popgoes.py`, `popconfounds.py`, `pophabits.py` | Studies over the population files: go kill rates by condition; the same inside game-time and go-length bands (the confound check); habits, failed casts, off-target control and pets against winning | the 2026-10-06 study; rerun after `wow:population` to see whether a finding still holds |
| `poptrades.py`, `popstate.php` | Defensive trading over the population files (answers spent per go by rating, stacking), and the relative resource state: defensives and offensives down per team at fixed points, and free exchanges (C14) | 7 Oct, `docs/learning/population-findings-2026-10-07-trading.md` |
| `decisions.php` (`--bracket --spell --since`) | Situation, choice, outcome over the population files: each enemy go from the defending side, by big answers down at its start and the attackers' pressure; whether the first answer went out before danger, in it, or not at all, and how many; who died, what was down at the next go, the round | "better advice than comparison", 10 Oct (`docs/learning/population-findings-2026-10-10-decisions.md`). Needs `wow:population` from 10 Oct on |
| `partnerread.php` (`--partner=A,B --label=`) | One teammate set against the logger's other damage partners in the same 3v3/2v2 games: deaths with own defensives ready, locked or free, the healer at them, goes aimed at him answered, peel | Chriso's read of Rel, 7 Oct (`match-review-analysis.md`) |
| `mechanics.py` (`extract`, `answers --show=`, `stopped`, `timing --answer= --buff=`, `cooldowns --spell= --spec=`, `around "Spell" --spec= --target-spec= --pair=`, `dr`, `ccverify`; `--since --cutoff --bracket --kinds`) | Mechanics learned from every player in the raw logs, with no hand list of what answers what: which presses or buffs make targeted lockout control fail (against the same spell, DR level and target spec without them, before and after a date cutoff); which enemy presses stop control casts finishing; how long before control an answer works; observed cooldowns against the spell data; what a spec presses around a spell and what it puts on enemies; DR reset; `ccverify` checks each lockout kind in the spell data against play (a target that keeps casting is not locked out) and every command drops what fails. Python, reads `E:/MindCollector/arena-logs/raw` into a cache; writes `E:/MindCollector/research/mechanics/` (names no players) | The research split, step 1 (`E:/MindCollector/research/WORKSPLIT.md`), 25 Dec: Fade works through Phase Shift for ~1 s, Death showed nothing, DR resets ~20 s. 27 Dec: `ccverify` found Garrote's bleed counted as a Silence; the third control in a chain lands 6%, not 58% |
| `situations.py` (`export-log --since=`, `export-stored --file=`, `check FILE --at=`; in Python `read`, `State(rnd).at(t)`, `next_death`) | The shared situation format (`E:/MindCollector/research/situations/FORMAT.md`): every round as units and timed events with no names, from the raw logs (all event types) and the stored rounds (casts, control, cooldown buffs, kicks, deaths, health), plus MindCollector's goes as a separate annotation (`goes-stored.jsonl.gz`). Kits are checked against the logs' gaps between presses. The reader derives each unit's state at any moment: health, control, DR, buffs, casting, cooldown left per kit button. The sim writes the same format | The research split, 25 Dec: one format for logs and sim, so a pattern found in one can be checked in the other; agreed with chat B 27 Dec |
| `timing.py` (`scan --source=stored|log|sim --bracket= --cutoff= --min=`, `show "Spell A" ["Spell B"] --rel=`) | Timing between every pair of buttons with no list given: every 15 s+ press against every button pressed up to 10 s before it (self, teammate, enemy). What players press together more than chance, and which gaps change kill, death and won against what the moment promised (bracket, both teams' lowest health, who has more alive). Found in older games, kept if it holds in newer ones, then checked for the same players. Reads the situation files; writes `E:/MindCollector/research/timing/` (names no players) | 27 Dec, the user: timing and synergy across all spells, not Power Infusion alone. 200 held over 4,305 stored rounds, e.g. Retribution's Hammer of Justice just before Avenging Wrath |
| `mechanics-export.php [OUT]` | The game data `mechanics.py` reads: every current spell's control kind, cooldown and charges, and spec ids | same |
| `ccready.php` (`--since --bracket --answers=Fade,Shadow Word: Death --buff=Power Infusion --window=6 --user`) | Each lockout control that landed on the logger, with the last press of each answer and whether it was back by its kit cooldown (READY); each buff press, on whom, and that player's casts in the window after; deaths by name. A READY count is a question: which control each answer can stop is not in the data | 25 Dec: PI with the Evoker's Deep Breath, a Polymorph taken with Fade ready (`match-review-analysis.md`) |
| `popexperience.php`, `popfeatures.php`, `popelite.py` | Every archived player's arena history from Blizzard (best 3v3, Gladiator seasons; only new names are looked up); one row per round with names, resource state, goes and habits; then the reads by team MMR and by history: the top's style against the rest, winners against losers of the same round at the top and below, players by Gladiator seasons against their spec. Outputs name players: `storage/app/` only | "learn from the highest MMR and Gladiator games", 7 Oct (`docs/learning/population-findings-2026-10-07-top-tier.md`) |
| `hiddencds.php` (`--min --spec`) | Every tagged cooldown the timeline cannot see, spec by spec: each use sorted into seen, cast under an id with no cooldown in the data (with the ids), or aura only (a talent or proc applied it). Ticks within 10s are one press; short rotational spells are left out | "Avenging Wrath never shows in Ret goes", 2026-10-08: 833 of 897 Ret wings were Radiant Glory's 454351. Each line it finds goes in `cast-aliases.json` by hand (`match-review-operations.md`) |
| `basicsread.py MATCH [60] [ME]` | One game minute by minute from the raw log: damage each side put into each player, seconds of crowd control on each player and from what, healing by source (a self-healing target shows up), each healer's health and mana, the big cooldowns in order, kicks, everyone's lowest health a minute. Python, no PHP | "new players need the basics", 2026-10-05: did the cooldowns go together, where did the CC land, why did a 3v2 not end |
| `describe.php "Name" …` | What a spell or talent does, as the site resolves it | a "why" must come from the game's own text, not memory. Can pick the wrong copy: read it before citing it |
| `defreach.php` | Where each defensive landed across the archive (self, a teammate, either, the team) | drafted `defensive-fit.json`'s reach |
| `defensivefit.php` | Each defensive's school coverage from the spell data | drafted what `defensive-fit.json` says it covers |

## One-off scripts that were not kept, and what each did

Short enough to rewrite from the line below. Keep one if the same question comes back.

| Script (session) | What it did | Why | Keep? |
|---|---|---|---|
| survey / pool (30 Sep) | Every Feral and Hunter in the archive: games, MMR range, dates, comps, whose side | to find comparison players before comparing | **yes**: the first step of every comparison. Candidate for a `--list` mode in `specread.php` |
| who (30 Sep) | Which character logged each game (`affiliation: 1`) | found that Rastic's 46 games were Skylake's log | fold into the above |
| comma (30 Sep) | Count COMBATANT_INFO lines the talent regex failed on, by spec | Hunter talents came back empty; found `[,(` | no: fixed in `ArenaLogService` |
| ccmap + ccscan (30 Sep) | Every curated CC spell's aura length across the whole archive, against its curated duration | Garrote's 18-second "silence" | **yes**: an audit worth re-running after every curation change or patch |
| builds (30 Sep) | Talents, PvP talents, gear ilvl and stats per player of a spec, and a talent diff | "does he even have that talent" | partly in `rotation.php`; the diff part is worth keeping |
| gear (30 Sep) | Gear slot by slot, with enchant and gem ids | missing enchants, the ring enchant lead | fold into builds |
| items (30 Sep) | Item names and effects from Blizzard's item API | to name two trinket ids | small, keep with gear |
| pets (30 Sep) | Every pet cast per Hunter | showed Master's Call is pressed from the pet | no: `specread.php` now counts pet presses |
| verify (30 Sep) | Raw-line check of named abilities (Roar of Sacrifice, Tranquilizing Shot…) and which curses/poisons landed on us | before saying "never pressed" | a pattern, not a tool: **always check raw lines before a "never"** |
| hunt (30 Sep) | What other Hunters' Tranquilizing Shot removed, who their Roar went on | Tranquilizing Shot turned out not to be a lead | no |
| forms (30 Sep) | Classified every Cat Form press (broke a snare, after Cyclone, other), what Remove Corruption removed, what each Medallion broke | "is this a wasted global" | fold the Medallion part into `warrant.php` |
| wg (30 Sep) | Found Rastic's Wild Growth came every 120 seconds with no cast line | tied it to Heart of the Wild | no |
| Earlier (26–28 Sep, per the operations file) | mixed-cooldown study, CC-broken-by-own-team study, the answer pool, the big-hit finder | the first studies | lost; would need rebuilding |

---

## What the analysis depends on

### Could it be done without the spell table?

**The facts, mostly yes. The categories, no.** The combat log holds, by itself: every cast with
its resource and combo points, every aura by name and id, all damage and healing, deaths, the
talent node ids, gear ids, both MMRs, and positions on casts. What it does not say is **what
anything is**. Four things came from the spell table and the curated files on 30 Sep:

| From the data | Used for |
|---|---|
| `dr_category` (which aura is control, and which kind) | every lockout, every go's CC links, "healer locked out at the death" |
| `cooldown_seconds` | which presses are commitments at all, so which casts can start a go |
| the hand-reviewed offensive/defensive labels | goes need an offensive cooldown; defensives forced, overlaps, warrant |
| talent nodes and spell text | turning node ids into talent names, and every "why" (`describe.php`) |

Without them a model would have to supply those categories from memory. That fails in two ways
already seen: the game has moved past a model's training (this expansion's Heart of the Wild,
the "Rune of …" buffs and Sudden Ambush's current text were all new to it), and a memory cannot
be checked. **The table can also be wrong** (Garrote was read as an 18-second silence), and it was
the log that caught it. The table gives the words; the log checks them.

### Could it be done without the structure files?

**The spec comparison, yes; the "why did we lose", no.** `specread.php` and `feralread.php`
compare presses, procs, damage and deaths, and need no model of arena. But the team findings
(drain then kill, burst landing on their healer's CC, our healer locked as our cooldowns went,
defensives spent outside their go) are all questions the framework asks. Without it an analysis
produces a scoreboard: damage and healing totals, which say who pressed buttons, not why a game
ended. The model is what turns thousands of events into a handful of decisions.

### Using the combat log and the addon alone?

The arena addon only switches logging on and off, so this is the same as "the log alone". The
log alone gives every fact above but no categories. In practice that means a model can answer
"what did I press, how often, and when did I die", but not "was my go good" or "did I overlap
defensives", because both need something to say what counts as a go or a defensive.

### Does breaking a game into goes help?

**Yes, for why games were won or lost; no, for how a player plays their spec.** Whole-game
averages hid the answers both times: on 26 Sep our healer's lockout *volume* was the same in wins
and losses, and only its *timing inside goes* differed. On 30 Sep the three clearest team findings
are all go measures:

| Measured per go | Wins | Losses |
|---|---|---|
| Our goes followed by a kill | 52% | 0% |
| Our healer locked out as our cooldowns went off | 20% | 61% |
| Their healer locked out during our hardest 6 seconds | 60% | 28% |

The individual findings (deaths, presses a minute, procs, talent trade-offs) needed no goes at
all.

### Has it had to make tools?

Yes, for nearly every new question: fourteen one-off scripts on 30 Sep and 1 Oct alone, and two
new saved tools (`specread.php`, `feralread.php`). **Several found real bugs before they found an answer:** the Hunter talent regex,
the Garrote bleed, the Incarnation aura that shares its name with a Prowl flag, Master's Call
logged from the pet, and a "lockout ended" reading that took the earliest lockout instead of the
latest. That is the other reason to keep the tools: each fix is in the tool, not in a lost script.

---

## How to run the next analysis cheaply

1. **Start from the list above.** Most questions are a column choice in `specread.php` or a date
   in `killread.php`.
2. **Find the players first** (survey/pool): who is in the archive, at what MMR, on whose side.
3. **Run the saved tools, read the tables.** Write a new script only for a question no table
   answers, and add it to this file when done.
4. **Check before saying "never".** A raw-line check, a talent check, and a pet check.
   On 30 Sep one "never pressed" (Master's Call) was wrong, and one "wasted global" (Cat Form)
   was right only two times in three, until they were checked.
5. **Findings go in `match-review-analysis.md`, methods in `match-review-operations.md`**, and
   the tool here.

**Still worth building:** a `--list` mode that does the survey; the CC-duration audit as a saved
tool; and the operations file's own ask, turning `killread.php` into a command with JSON output,
so the page could read a review without a model at all.
