# StarCraft II on MindCollector: where its data comes from, and a first planner

Status: **research, 2026-10-17. Step 1's data is in (2026-10-18):** `data/sc2/techtree.json` is
sc2-techtree's extraction at 5.0.14, checked against all ten cost, supply and time changes in
Blizzard's 5.0.14 notes (all matched), and `data/sc2/roster.json` brings the fields the quizzes use
up to 5.0.17 from Blizzard's 5.0.15 to 5.0.17 notes (Spire, Viking, Ghost; 5.0.16 changed much
more and 5.0.17 put it back). `Sc2TechTree` reads both. The first thing built on it is the quizzes
(`/sc2/quiz`, `App\Quiz\Sc2`), then the unit pages below.

**Units and buildings page (2026-12-28):** `/sc2/units/{race}` (`Sc2UnitsController`, `Sc2TechTree::stepsTo`): cost,
time, supply, and the quickest way to each unit, building time only. Every later patch was read for it (5.0.15 to
5.0.17, Blizzard's notes). **Health, damage, range and speed are left off the page:** the notes put the Ghost at 125
health (our data says 100) and the Mothership at 2.25 speed (ours is 2.82), so the rest can't be trusted until a new
extraction from an installed game. Liquipedia refuses automated reads.

What the extraction gets wrong or leaves out, found while building the quizzes: costs are
cumulative (a Baneling's includes its Zergling, a Zerg building's its Drone; `Sc2TechTree` takes
them off); several units have no weapon in it (Battlecruiser, Void Ray, Sentry, Oracle, Carrier,
Baneling), so "what can it hit" is not asked of them; the Baneling's morph from a Zergling is
missing (added in `roster.json`); the Ravager's requirement reads as a Hatchery. High Templar and
Dark Templar build times are not asked until a new extraction settles them.

## Replay reviews (`/sc2/review`, 2026-12-30)

Chriso: "design this one, what you think players should see in order to improve". **Read, measured and kept in the player's
own browser** (`resources/js/sc2`): nothing is uploaded, the server only serves the page.

| File | What it does |
|---|---|
| `bz2.js`, `replay.js` | Open the archive and read `details` and `tracker.events`. Both name their own types, so no per-patch protocol table is needed (checked on 5.0.14 and 5.0.17). Clicks and camera do need one, and are not read. |
| `review.js` | The measures, the fights, the lead, when it was decided, build orders |
| `builds.js`, `builds.json` | The popular builds, which one a player is nearest to, where they left it, and what the other side did that needed an answer |
| `order.js`, `orders.json` | The full order of each popular build, reading a build a player writes or pastes, and holding one against a game step by step |
| `ui.js` | The page's look: our own drawn icons for units, buildings and upgrades (coloured by the job they do), race emblems, panels, pills, rings and folds |
| `shelf.js` | Keeps the last 60 replay files in IndexedDB; walks a connected folder (Chrome and Edge) |
| `host.js` | The desktop app's side of `/sc2/app` (docs/app-games.md) |
| `page.js` | Draws it. Every name and map goes through `esc()` |
| `units.json` | Costs, times and names: `node tools/sc2/replay-units.mjs` after the tech tree changes |

**What it shows and why.** One habit to practise, then the times in your own games. A habit is a share of *chances* (docs/plays.md), in the
order they feed each other: workers (Zerg: larvae), supply, money, fights taken while outnumbered. The first one under its goal, with
enough chances, is the one to practise. A game is one timeline: who was ahead, each fight, and each stall on the same clock.

**Before and after a fight.** Every army unit of the players who were in it (lost or killed something), a second before the first death and a second
after the last. The fights habit uses the same figures, so an ally who was elsewhere no longer counts. A replay doesn't say what stood close by, and the page says so.

**Popular builds** (25: 6 Terran, 9 Zerg, 10 Protoss). Every time is from a published guide (Spawning Tool, one from sc2buildorders.com), named and linked on the build's page. Names and descriptions are ours.
**A step with no published time has `null`, never a guess:** only whether it was built counts. Read them again after a balance patch.
Seven have no full guide (Mutalisks, Hydralisks, charging Zealots, Immortals and Colossi, four Gateways, cannon rush, one base Stargate): the page says so, and only the opening is timed, from a guide that opens
the same way (the cannon rush has no times). `by`, `not` and `order` limits are round numbers set by hand. Guides from 5.0.16 can't be used: games began with 8 workers.
**No vespene.gg data.** The first version used its usual times and orders. Its terms (section 5, in effect 2026-10-30) rule out bulk collecting and automated tools without written permission, so all of it was
taken out on 2026-12-31 before going live. Spawning Tool has no terms on reuse; it invites people to ask for its data. With permission from either, "usual in ranked games" could come back.
How the match works, all set by hand on 27 real games: compared at the player's own pace (up to 1.6 times slower), marks count three times, tech that isn't in the build and
the wrong order count against it. 75 and up is "following", 55 is "close", under that it's their own build. A build none of whose marks were built is never named.
Patch 5.0.16 started games with 8 workers: those replays are read, but not compared.

**The look** (2026-12-31, Chriso: "still looks like it hasn't been styled"). No native dropdowns: a handful of choices is a pill row, and a build is picked from a panel with icons, a search box and how
closely each one matches the game. Every icon is our own drawing, with no game art. Charts give their numbers under the pointer or finger.

**The full order, and your own builds** (2026-12-31, Chriso: "the actual builds are optimised at each step and timing"). `orders.json` has every step of each build as text
("19 1:28 Orbital Command"), and `order.js` reads it. Each is a written guide with its author and patch;
where a source stops, so does the order, and the page says so. A build a player types, pastes or saves from any player's opening is the same text and is compared the same way.
Those stay in the browser with the replays, and "Remove all my games" leaves them. Lines we can't read are shown, never dropped quietly. A player can pick what a game is compared with, or practise one build across all their games.
**Openings are judged to the second, up to 5:00 (`FLUID`); after that a step only counts for being built.** On time is within 6 seconds plus a tenth of the step's time, set by hand. The step pointed out is the first one well behind, because what follows is late because of it.
The guides are other people's: always credited and linked, and one comes off if its author asks.

**"When you should have changed"** needs damage: a threat (Dark Templar, cloaked Banshees, Lurkers, big air, an early attack) is only called late when it killed 300 or more before
the answer was ready, from what the replay says killed each unit. A second base 75 seconds after theirs is the one exception. Whether it was scouted isn't in a replay.

**Facts settled on 29 real replays:** `PlayerStats` is written every 160 loops, **7.14 seconds**, not ten; income is a minute's worth at Faster (added up over
a game it comes within a few percent of what was spent; less close against AI that gets extra). A trained unit names the building that made it, so an idle base is
exact to the second; a warped-in unit doesn't. Results are 1 win, 2 loss, 0 unknown.

**Not measured, so not claimed:** the goals (`GOALS`) are set by hand; "others in your games" is measured, but those people are matched to you.
Scouting, control groups and camera need the clicks. Idle warpgates can't be seen. Army is everything the players in a fight owned, not what reached it.

**Next:** real goals by race and league, which needs replays from stronger players (or players agreeing to send their numbers).
The folder a player connects is the same one the desktop app would watch.

## Release plan (2026-12-29, Chriso)

**The website first; the desktop app from 0.9.0 (Chriso, 2026-12-31).** `/sc2` is a part of MindCollector
beside WoW, with its own tab, pages and menu.

| Stage | Where | Needs |
|---|---|---|
| Units and buildings, quizzes, how do you play | Website, live | Nothing |
| Health, damage, range and speed on the unit page | Website | A new extraction from an installed game |
| Replay reviews, your games together | Website, live 2026-12-31 | Nothing |
| Against stronger players | Website | Replays from players a league or two up |
| Replays picked up when a game ends | Desktop app 0.9.0 (docs/app-games.md) | Built 2026-12-31, not released |

## The card's picture (2026-12-29)

`public/images/sc2/card.webp` is a screenshot from Blizzard's own press centre (blizzard.gamespress.com,
StarCraft II BlizzCon press kits, `STC_BlizzCon_MengskCoop_GameplayWithTroops_TF_000v2`), resized from
2560x1600 to 1200x750 and nothing else: no crop, no fade over it (`cover_whole` in `config/platform.php`).

Blizzard's Legal FAQ allows its screenshots on a fan page within limits: non-commercial, unaltered, with its
copyright and trademark notice, and it can take the permission back. Its general website terms are stricter,
so this is not fully clear-cut. **If the site ever charges money, look at this again first.** No logos: no
policy allowing them was found.

## Is there a planner like WoW's?

No. Nothing SC2 exists yet. Everything WoW has stands on the spell data: the spec kits, the comp
builder, the Matchup Lab, the guides and the coach all read a button through it. SC2 needs the same
foundation first: every unit, building, ability and upgrade, with its cost, build time, supply and
requirements, from the game itself.

## Where SC2's game knowledge comes from

| Source | What it has | Use |
|---|---|---|
| Blizzard's SC2 API | Ladders, leagues, seasons, player profiles. **No unit or ability data.** | Ratings and league later, the way WoW reads arena history from Battle.net. Old community reports say some ladder endpoints served stale data; check before relying on it. |
| The game's own data files | Units, abilities, upgrades, costs, build times, requirements, weapons, in the game's XML (the Liberty, Swarm and Void mods merged in load order) | **The foundation.** `sc2-techtree` (MIT) extracts it from an installed game into JSON, the way WoW's data comes from SimulationCraft's dumps of the client. Re-extract after each balance patch, and read which game version a file came from before importing it (the lesson of rule 6a). |
| Liquipedia | Human-written unit pages and build orders | A hint to check against, never the authority (like `dr-categories-reference.md` for WoW). CC-BY-SA. |
| Replays (`.SC2Replay`) | The whole game, both players: every unit started, finished and killed, upgrades, positions of units in combat, and each player's stats at intervals (supply used and made among them) | **The match data**, the SC2 version of the combat log. Blizzard's `s2protocol` (MIT) decodes them; `s2protocol-rs` is a Rust port. The game saves every ladder replay to the player's Documents folder by itself, so the desktop app can watch that folder the way it watches WoW's Logs. |

Two facts to verify on a real replay before any measure rests on them: which fields `PlayerStats`
carries (resources collected, workers, army value) and how often it is written.

## WoW to SC2, piece by piece

| WoW | SC2 |
|---|---|
| Spell data (`import:spelldata`) | The tech tree: units, abilities, upgrades, costs, times, requirements |
| A spec's kit | A race's roster and tech |
| Combat log, arena rounds | Replays, one game each |
| `RoundAnalysisService` measures | Workers at set times, supply-blocked seconds, idle production, unspent money, army value at timings, scouting, losses traded |
| Population norms by spec | The same by race, matchup and league |
| Comp builder, Matchup Lab | Build planner, army comparison |
| Improve, game cards | The same, from replays |

## The first planner: a build planner

Pick a race and matchup and write a build ("14 pool, 16 hatch, 18 gas..."). The planner runs it
against the clock: income from workers, supply, build times and requirements from the tech tree. It
shows when each thing finishes, every supply block, and money left unspent. Then it compares: the
plan against the player's own replays (where they fell behind it, and by how much), and against
the same build from strong players' replays.

The honest limit: mining income in the planner is a model. Calibrate it against the resources
replays record, and say on the page that it is an approximation, the way the Matchup Lab says every
cadence is an upper bound (rule 34).

## Steps

1. **The tech tree into the database** under a `sc2` game row (the schema already isolates reference
   data by game), at a pinned game version. A unit and build reference on the site is the first
   thing a player can use, and it is quick.
2. **The replay reader.** Where it runs is the main decision:
   - on the server, as a job: `s2protocol` needs Python, a second runtime to keep working;
     `s2protocol-rs` builds to one binary PHP can call, with no runtime. Replays are small (tens to
     hundreds of KB), so the app can upload the files whole, as it uploads WoW rounds.
   - in the desktop app: no maintained .NET decoder was found, so it would mean porting one.
   The server, with the Rust binary, keeps the app thin and the decoder updatable per patch.
3. **Measures, cards and Improve** for SC2, from the replays.
4. **The build planner**, on the tech tree and calibrated against replays.

## Open questions

- Which game version the current `sc2-techtree` extraction matches, against today's ladder patch.
- `PlayerStats`'s fields and interval, from a real replay.
- Whether the ladder API serves current data in every region.

Sources: [Blizzard/s2protocol](https://github.com/Blizzard/s2protocol),
[BurnySc2/sc2-techtree](https://github.com/BurnySc2/sc2-techtree),
[sebosp/s2protocol-rs](https://github.com/sebosp/s2protocol-rs),
[StarCraft II Community API update (Blizzard forums)](https://us.forums.blizzard.com/en/sc2/t/starcraft-ii-community-api-update/6803).
