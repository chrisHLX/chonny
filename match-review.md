# Match review and the desktop app

The current work. MindCollector reads each player's own arena games and shows what happened in them,
measured against the players they actually meet (the direction set on 2026-10-02: `VISION.md`, stage
5). It is a platform for understanding your games first; coaching is a prospect on top (Chriso,
2026-10-18), so copy does not promise a coach. This page is the map of that area: what runs where, what is
stored, what to re-run after a change, and which docs hold the detail.

| Doc | Holds |
|---|---|
| this file | the map |
| `match-review-operations.md` | **the method**: how every measure is taken, the combat log's field offsets, the three questions for defensives, the tag audit |
| `match-review-analysis.md` | **the findings**, dated, with the numbers each rests on |
| `match-review-tools.md` | **the research tools** in `tools/match-review/`, and what each was built to answer |
| `tools/desktop-app/README.md` | the downloadable app, what runs on Chriso's PC since 2026-10-25 (`tools/log-manager/README.md` is the retired PowerShell app) |
| `guides-from-play.md` | how played games become guides, and the level-of-play rule |
| `docs/learning/` | what the whole archive shows (population findings): read before writing advice or a tip |
| `docs/class-mechanics.md` | how a spec's buffs and talents combine on one press (empowered casts) |
| `docs/reviews/`, `docs/ai/` | one-off session reviews; the "Ask about this game" design (not built) |
| `.claude/skills/review-games/SKILL.md` | the workflow for "look at my games" requests: find and sync the games, use the tools, read them honestly, write the findings down |

---

## The pipeline

```
WoW, with the MindCollectorArenaLog addon (turns combat logging on in arena, Advanced logging on)
  │  WoWCombatLog-*.txt
  ▼
Desktop app watches the Logs folder; when an arena ends (since 2026-10-25 the downloadable app,
tools/desktop-app, runs the first two steps in its developer mode; the site builds the pages from
the rounds it sends. tools/log-manager/MindCollectorLogs.ps1, which ran all three, is retired from
Chriso's PC; see tools/desktop-app/README.md, "Developer mode"):
  ├─ php artisan wow:ingest-combatlog  → CombatLogIngestService → the ARCHIVE
  │     D:/MindCollector/arena-logs/raw/{match}.log.gz + metadata/{match}.json  (gitignored)
  ├─ php artisan wow:sync --skip-ingest  → SyncArena
  │     ├─ LobbyReviewService (arena_reviews, /wow/game-review)
  │     └─ for each round: LobbyReviewService::deriveRound → RoundAnalysisService::analyse
  │           → arena_rounds.payload {metadata, throughput, combatants, moments, analysis}
  │           (MySQL; this is the ONLY step that reads a raw log)
  └─ php artisan wow:game-cards --dir=%APPDATA%\MindCollector\cards  → BuildGameCards
        ├─ GameCardService      → {lobby}.html        one card per game (Matches page)
        ├─ ImprovementService   → improve-{hash}.html one per character (Improve page)
        ├─ CompLibraryService   → comp-{hash}.html    one per enemy comp (Comps page)
        ├─ ClassLibraryService  → player-{hash}.html  the strongest player of each spec met (Classes page)
        ├─ TeammatesService     → teammates.html, mate-{hash}.html  who you queue with, your comps (Teammates page)
        └─ index.json            what the app lists; each set redrawn only when its signature changes
  ▼
The app shows those pages in WebView2, so grid and flex are fine (2026-10-29). Only the retired
PowerShell app was IE11.
```

The website reads the same `arena_rounds` payloads: `/wow/match-analysis` ("Your analysis",
`MatchAnalysisService`) for any signed-in player, who can also upload games in the browser
(`ArenaReviewIngestService`; the raw log is discarded once derived).

**The same pages on the website: `/wow/coach` ("Your games", from 5 Oct 2026).** One copy of every
page, drawn for two readers:
- **Upload:** with a key from `/wow/coach`, the app runs `wow:push-rounds` after each sync. Each
  round's archived slice goes to `/api/coach/round` (`Api\CoachUploadController`), in 768 KB pieces
  when larger, since nginx takes 1 MB a request. It goes through the same `ingestRound()` as
  `wow:sync`, so the server measures it exactly as the PC does. The server never takes a measurement
  from a player's app. **One exception, an admin's own PC (2026-11-04):** `wow:push-rounds
  --measured` sends the stored row (26 KB gzipped, median) to `/api/coach/measured`, a database write
  in place of about 4s of the server's core a round. It runs only when this PC measures with what the
  server would: an admin key, the same `VERSION`, HEAD on the deployed commit, nothing changed under
  `app/`, `config/` or `data/`, and the same spell build. The server checks the version, commit and
  build again and answers 409 on any difference. A round not at `VERSION` here goes as a raw log.
- **Build:** `/api/coach/done` queues `BuildCoachPages`, which runs `wow:game-cards --web` into
  `storage/app/coach/{user}`. It never runs inside a page view. It must finish inside the queue's 90s
  `retry_after`, so it runs with `--budget=50` (2026-10-28): out of time, it saves what it drew (newest
  games first) and queues the next part, up to 12. Before, a 700-round account timed out on every build
  after a card-code change and kept nothing. Every builder reads rounds 50 at a time
  (`ArenaRound::readSlim()`): 400 MB at the highest stage for 700 rounds, from 1.3 GB. Since
  2026-12-16 they read each round's slim copy (`RoundSlim`, `docs/automation.md`), not its payload.
- **Serve:** the page lists the games, characters and comps from that folder's `index.json`, and
  shows each page in a frame, read only from the viewer's own folder.
- **What a change needs:** a page or service change reaches the app at the next card build and the
  site at the next deploy. A measure change (`VERSION` up) makes the app send every round again,
  because the server keeps no raw log.
- **Limits:** a large round can need 170 MB to measure, so both upload endpoints raise the request's
  128 MB limit (`CoachUploadController::roomToMeasure()`). Images go through `App\Support\DesktopAsset`:
  `file:///` for the app, `/storage/...` for the site.

**Nothing is calculated when a page opens.** A change to a measure needs a re-measure; a change to
how a page looks needs only `wow:game-cards`.

| You changed | Run |
|---|---|
| `RoundAnalysisService`, `ArenaMomentService`, `CooldownLedgerService`, a classification file | `php -d memory_limit=2G artisan wow:sync --skip-ingest --fresh` (about 8 minutes for 260 rounds), then `wow:game-cards`. Once deployed, `wow:push-rounds --user=2 --measured --newest` sends the website your games measured here |
| A classification file (it also feeds the site) | first bump the spell cache version, then `wow:precompute-spell-kits`, then `wow:build-matchup-profiles` (rules 17, 19, 31), then re-measure |
| A desktop view, `GameCardService`, `ImprovementService`, `CompLibraryService`, `ClassLibraryService` | `wow:game-cards` (it notices the code change); `--fresh` redraws everything |
| How talents resolve (`ArenaLogService::resolveCombatantTalents()`), or a spec's profile | `php -d memory_limit=2G artisan wow:refresh-kits` (the stored rounds' buttons from their stored talents; no re-measure, no re-send), then redraw the pages |
| `MindCollectorLogs.ps1` | restart the app: tray icon, **Exit**, reopen |
| Anything the website's `/wow/coach` shows | deploy (`./deploy.sh`); the next upload redraws a player's pages |
| A re-measure, a measure change, or a big batch of new games | `php -d memory_limit=3G artisan wow:population` (every archived game, both sides; `--fresh` after a VERSION change, about 8 minutes), then commit `data/population/norms.json`: the Basics tab's norms and the evidence every tip quotes (`docs/learning/population-findings-2026-10-06.md`) |
| The same | `php -d memory_limit=2G artisan wow:go-cooldowns`, then commit `data/comp-playbook/go-cooldowns.json`: the site's comp page ("How to play it") reads from it which buttons each spec presses in its goes, each spec's usual control combo on the healer, and where each stun lands |

---

## What is measured, and where

`RoundAnalysisService` defines every stored measure for one round. `"us"` is always the logging
player's side. Its `VERSION` says what a stored round holds:

| Version | Added |
|---|---|
| 5 | `breakdown` (damage, healing, absorbs by ability; time not pressing) and `checks` |
| 6 | `dispels`, each player's `debuffs` from the other side, `cover` on every go (the cooldown ledger) |
| 7 | `answers` on our first death (the answer sheet), `beforeLockout` on defensive rows |
| 8 | spells used both ways read per press; short defensives (Feint) in the timeline; the 2026-10-04 tag promotions |
| 9 | each defensive row says whether it was needed: whom it went on, health, time to live, warrant.php's reasons, `needed` (danger or breaking crowd control) |
| 10 | `habits` per player: presses per ability, seconds free to act, control and kicks off the damage target (the macro signal), kicks given and casts kicked by spell, a pet's hits on its owner's target; for the logger only, failed casts by Blizzard's reason (range, line of sight, facing, moving, Medallion not ready). Feeds each game's **Basics** tab, Improve's kicked and line-of-sight habits, and `wow:population` |
| 11 | cooldowns cast under an id with no cooldown in the data enter the timeline by `cast-aliases.json`: Radiant Glory's Avenging Wrath (833 of 897 Ret wings were missing from every go), Havoc's Metamorphosis, a talented Anti-Magic Shell, Smoke Bomb, Ultimate Sacrifice, The Hunt, Wailing Arrow, Doom Winds; Aura Mastery, Breath of Eons and Predator's Wake tagged (2026-10-08) |
| 12 | the situation each go met (2026-10-10): `cover.answers` lists every defending answer by owner, cooldown, back or not, and its owner locked out or not at the go's start; `targetHp` at the start; each player's median item level and PvP talents. Read by `tools/match-review/decisions.php` (situation, choice, outcome) through `wow:population` |
| 13 | each death's last ten seconds of damage by ability as well as by player (`deaths[].abilities`), shown under "How it ended" on the card (2026-10-11) |
| 14 | each death's health a second at a time through the go that killed (`deaths[].hp`, at most 30s) and their healer's lockout in it (`healerLocked`), drawn as a line on the card; the last ten seconds' damage split physical against magic (`deaths[].schools`), which `defensive-fit.json` is judged against (2026-10-12) |
| 15 | each player's `habits.priority`: the other side's casts worth a kick (`data/kick-priorities`, high and medium, only casts the archive has seen stopped) begun while the player was alive, free, had their kick ready (the spell data's cooldown) and stood within its range (the spell data's, plus 3 yards, from both players' positions under a second old; `far` and `unplaced` are kept but never chances), and whether they stopped it (a Shadow Priest's Silence by its press on the caster mid-cast, since the log writes no interrupt for it; a healer's kick is measured only in rounds they used it), a teammate did, it went through or it was cancelled; interrupts keep the stopped spell's id (2026-10-16). Feeds the Basics line "Casts worth a kick while yours was ready", Improve's "High-priority casts you kicked", the Comps page's "What to kick on them", the norms' `priorityKickShare` and the site's spec guides |
| 16 | `timeline` (2026-10-17): every player's casts (time, spell, the player it went on), each player's health a second at a time (damage and heal events), every crowd control span, and every defensive-only buff span of 2s or more. Nothing is judged at measure time: **moments** (`GameMomentsService`, each card's Moments tab) and Improve's **"why yours is lower"** and **rotation** read it when a page is drawn, so either can change with only `wow:game-cards` |
| 17 | the breakdown's damage counted as WoW's meter counts it (2026-10-28): the part of each hit a shield took, hits a shield took whole (a swing logged both as a miss and as a 0 hit counts once), and damage onto the other team's pets, totems and summons. Totals read higher than 16, most against a Disc Priest (one Feral 3.76M to 4.39M). Every other measure still reads damage that reached health. Cards measured before it say so under the table |
| 18 | control written under an aura of its own (`control-auras.json`, 2026-11-01): Chimaeral Sting's silence is Spider Venom, a median 3.2s after the press, and none of its presses showed as control. In `timeline.control` under the button's name, so lockout, goes and falls count it. Beside it, with no version of its own: `players[].kit` takes what the spec is seen pressing (`norms.json`) when the player has it, by talents or a press in the round, so Incarnation, Scatter Shot and Shadow Dance reach the frames and Moments, and Berserk does not. `taken`: what each player took from the other team, shields included, read by the Kill targets box |
| 19 | every hit on a dying player through the go that killed them (`deaths[].hits`, 2026-11-02): who, what, the amount, what a shield took (a hit it took whole has amount 0 and no health), the crit flag, their health after it. The crit flag is checked against the hits: over 85,819 hits in 60 logs the flagged 12% dealt a median 1.55x the same player's same spell. `timeline.control` gains a seventh field, who broke it and with what, from `SPELL_AURA_BROKEN_SPELL`. **A fix too:** `SWING_DAMAGE` lines carry the attacker's health (10,670 of 10,670; `SWING_DAMAGE_LANDED` the target's), and `readTimeline()` read them as the target's, so `timeline.hp`, falls and go health held false readings, usually a pet at 100%. Those can differ from version 18 |

**Read without a version (2026-12-16), so no app re-sends anything:**
- **Busy and idle time** (`App\Support\ActiveTime`): a cast's cast time and a channel's length are
  busy (`data/cast-times.json`, measured from the archive by `wow:cast-times`), time locked out is not
  idle, and idle is every stretch of nothing over 1s from the first press. A **Solo Shuffle round ends
  at its first death**: the log ran ~35s past it, and `breakdown.alive` with it, which diluted every
  shuffle share (idle, damage a second, free). `breakdown.alive`, `breakdown.idle` and `habits.free`
  are rewritten this way (the logged `alive` kept as `aliveLogged`, the analysis marked `activeTime`);
  new rounds through `analyse()`, stored ones by `wow:correct-active-time`. Checked on a Disc Priest's
  0-6 shuffle: 26.4% idle before, 14.4% after, 14.3% from the raw log by hand; the other healer 14.9%
  against 14.7%. Spec norms moved most for casters and channelers (Disc 17.6% to 11.9% typical idle).
  Improve's idle split by go reads the same gaps.
- **`positions`**: where each player stood, a point a second, for the card's **Map** tab over the
  arena's floor (`data/arena-layouts`, `wow:arena-layouts`; docs/combat-log-ingest.md). Only rounds
  measured from 16 Dec 2026 have it; a player's own older games get it from `wow:sync --skip-ingest
  --fresh` on the PC that holds their logs. Left out of the slim copy.

| Piece | File | What it decides |
|---|---|---|
| The timeline | `ArenaMomentService::readTimeline()` | which casts are *commitments*: a base cooldown of 45s or more, plus `short-defensives.json` from 15s |
| Goes, kill read, defensives, kicks | `RoundAnalysisService` | a go is chained offensive cooldowns; the definitions are in the operations file |
| The cooldown ledger | `CooldownLedgerService` | each player's cooldowns resolved from their OWN talents (`COMBATANT_INFO`); which answers were back at a moment |
| The answer sheet | `RoundAnalysisService::withAnswers()`, `kits()` | every button the team had for the go that killed: ready, pressed, or on cooldown |
| Per-press classification | `RoundAnalysisService::classifyContextual()` | Vanish and the like count as defensive only when pressed in danger or under their go |
| The loss rules | `MatchAnalysisService::lossItems()`, `FAULT_WEIGHTS` | "worth a look" items. The overlap rule was removed on 2026-10-03 |
| Difficulty | `GameCardService::difficultyOf()` | harder: their MMR 50+ above yours, or 3+ more Gladiator seasons |
| Experience | `PlayerExperienceService` | Blizzard profile lookups, cached 7 days; the index keeps older ones |
| Moments | `GameMomentsService` (version 16) | situations a player would recognise, to repeat or a chance that was there (reworked 28 Oct): your best go, a window to kill, crowd control that worked (peels, interrupted and avoided crowd control), Cyclone or Mind Control through a big defensive, control on a teammate in their go that the player's spec dispels, and a healer's first casts in each of their goes. The rules: "Where the rules for the cards and the timeline live" below. On each card's Moments tab |
| Fall breakdown | `FallBreakdownService` (read when a page is drawn) | each fall on the Watch page, opened from its row (2026-10-26): what the attacking side did in order, timed from the fall; each control's diminishing returns on that player (full, half, immune, reset after 20s: the rule `CcChainBuilder` and the Basics check state); a control that is a cast worth a kick for its caster's spec (`data/kick-priorities`, counted and not a channel) with each player of the falling side free with their interrupt ready a second before it landed; the falling side as it started (free or locked, defensives, interrupts and control ready, from the arena frames); what was spent and answered. Range and sight are not in the stored round, so a kick chance is never called a miss |
| Arena frames | `RoundAnalysisService::abilities()` (`players[].kit`), `WatchPageService::abilities()` | every player's buttons at each moment of the Watch page's video (2026-10-26): offensive cooldowns, answers, control and interrupts from their spec's profile that they took, with the cooldown and charges THEIR talents give (the cooldown ledger). Stored beside the measure without a version bump, so rounds measured before it fall back to the spec's usual build and the page says so. Presses come from `timeline.casts` (two within 1.5s are one); a button pressed before it could be back in over a quarter of its presses is not a cooldown for that player and is left out (Pyroblast's "30s"); under 15s is left out. Known gap: Alter Time's return is logged as a second press, so it drops out. Under each frame, a casts line: every successful cast of the last 12s placed by time from `timeline.casts`, tracked cooldowns outlined, icons by name (`SpellIconIndex`), and each crowd control (a lockout) and death shaded under the casts with its icon, so a gap in presses reads as control as it slides back (2026-11-04). **Trinkets, racials and item effects** are not in the spell data: `wow:shared-spells --write` lists those pressed by 3+ classes into `data/arena-logs/shared-spells.json` with ids from the raw logs and icons from Blizzard (`SharedSpells`, which `SpellIconIndex` falls back to). Racials have icons; Gladiator's Badge, Emblem and the item effects have none at their logged id, so they still show two letters. One becomes a frame button (kind `trinket`) only once its `cooldown` is hand-filled by the domain expert; the shortest gap between presses is no cooldown (Spatial Rift 2s, the Badge 31s). Moments put each spell's icon in front of its name |
| Falls | `FallsService` (version 16, read when a page is drawn) | goes found from pressure first (2026-10-26): every drop of 20+ points on a player until back within 10 (or dead), with what the other side committed from 10s before it, as cooldown-led, control-led (no offensive cooldown: a Kidney Shot synced with control on the healer) or damage; its intensity; `sync`, the closest control on that player and on their healer; their defensives. And `unmoved`, offensive cooldowns inside no fall, `alone` when none of their side's control landed within 5s. Read, not measured, so no app re-sends its games and the thresholds can be tuned per comp. Checked on video by Chriso (25 Oct 19:11); the old `goes` stay until each page moves over |
| Kill targets | `KillTargetService` (version 18, read when a page is drawn) | the Summary's box, on each game and each shuffle round, with a Your team / Enemy team toggle (2026-11-01): the other side's players by the damage they took, the most as Primary, with who died; then the worst 6 falls with something committed to them: the control on the fallen player's healer with its length, the health drop, and the offensive cooldowns. The log holds no call, so the most damage stands for the target (`docs/plan-overlay.md`). The place the plan feeds into later |
| Crowd Control Broken | `GameCardService::ccBreaksModel()` (version 19, read when a page is drawn) | the Summary's box under Checks, on each game and shuffle round, with a Your team / Enemy team toggle (2026-11-02): each lockout of a kind that broke at least once, a dot a landing, and what broke each with how long it had held. It makes no call on whether a break was a mistake. Only what the log names: a melee swing writes no break, so one ended by a swing reads as held (in 80 logs, 479 of 1,782 endings of breakable control were named breaks and 30 more fell on a swing, some of those by chance), and a break by the controlled player themself is left out |
| The death chart | `GameCardService::deathChart()`, `hitRows()`, `kitStrip()`, `partials/death` (read when a page is drawn) | each death on one clock (2026-11-02): lanes of the attackers' cooldowns, lockouts on each player and defensives, their health moving a hit at a time, then the hits in a lane of their own scaled to the biggest, since most are about 1% of a health bar. Crits starred, a shield's part faint, the biggest hits wearing their icon, Last 10s zooming every lane together. Under it each ability's damage as a bar, gold for the part from crits, with the cooldowns up for most of its hits (named, with no multiplier: the log says what was up, not what it added), and folded, each player's kit as lit, ringed and grey icons. A round measured before 19 keeps the health a second at a time and the totals by ability |
| Why, and the rotation | `ImprovementService::why()`, `rotation()` | under a measure that is behind: damage and healing by ability (pressed less, or less per press), the damage there was to heal, lockout while something was dispellable and what was cast instead, where idle time fell, lockout as the team's goes started; and presses per ability per free minute against the players met and the spec's norms, with a healer's opening casts in their goes |

## Where the rules for the cards and the timeline live

Every rule a game card or the Watch page (the timeline) applies, by where it is decided. Measured
rules run once per round when it arrives and need a re-measure (or `wow:refresh-kits` for the
buttons) to change a stored game; read rules run when a page is drawn and change at the next build.

**Measured (when a round arrives)**
- `RoundAnalysisService`: goes, deaths and how they ended, the answer sheet, defensives and
  whether each was needed, kicks, dispels, the Basics habits, and the `timeline` the read rules use
  (casts, health a second, crowd control spans, defensive spans; from 28 Oct also offensive
  cooldown spans `offUp` and every interrupt with what it stopped, `kicks`, stored without a
  `VERSION` bump, so older games simply lack them).
- `ArenaMomentService::readTimeline()`: which casts are commitments (45s+, plus `short-defensives.json`).
- `ArenaLogService::resolveCombatantTalents()` and `CooldownLedgerService`: each player's talents,
  and the cooldowns and charges they give, which become `players[].kit` (the frames' buttons).
- The data files below decide what any of it can see.

**Read (when a page is drawn)**
- The card (`resources/views/desktop/game-card.blade.php`, `GameCardService`): the summary,
  difficulty (`difficultyOf()`), the roster and experience, deaths (`partials/death`, with
  `DefensiveFit` sorting the ready defensives), the breakdown and checks. Since 2026-10-29 the card
  opens on the teams (who was in it, their titles: what players come for), with Moments the next tab
  (testers: Moments change the next game, the rest reads as a wall of text), and each death is a chart (see "The death chart" above) with the answer sheet folded under it as rows of icons. A shuffle round's buttons and checks fold too.
- Basics tab: `GameBasicsService` against `data/population/norms.json`.
- Moments tab: `GameMomentsService` (rules in its header; kinds below), drawn by `partials/moments`.
- "Worth a look" items: `MatchAnalysisService::lossItems()`, `FAULT_WEIGHTS`.
- Improve and the comp pages: `ImprovementService`, `CompLibraryService`.
- The Watch page (`resources/views/desktop/watch.blade.php`, `WatchPageService`): the falls
  (`FallsService`: a drop of 20 points until back within 10), each fall's breakdown
  (`FallBreakdownService`: order, diminishing returns, kick chances, what was ready), the arena
  frames (`WatchPageService::abilities()`: buttons from the kit, presses from the casts, a button
  pressed early in over a quarter of its presses dropped, under 15s left out; health bar and crowd
  control beside each name), the casts line, and the old goes.

**The Moments, 28 Oct 2026** (Chriso's review of the cards): a moment is something to repeat or a
chance that was there.
- *Your best go*: the biggest fall your team caused (a kill first, then the deepest): the cooldowns
  in it, the longest crowd control chain on their healer in it, what they answered with, and what
  your side had ready and did not press.
- *A window to kill*: an enemy with every big defensive (45s+) that could save them on cooldown,
  theirs and their team's by `DefensiveFit` reach, for 6s or more; their trinkets; what your team
  pressed or had ready. "Back" is the latest it can be, so a window can be shorter than shown.
- *Crowd control that worked*: a peel (lockout on an enemy while their damage cooldown ran, the
  seconds of it taken; the cooldown's real span from `offUp`, or the spell data's duration as "up
  to" for older games), an interrupt that stopped their crowd control (new games only), and their
  crowd control that never landed with Fade, Shadow Word: Death, a redirect or an immunity pressed
  just before (not when diminishing returns made the target immune).
- *Cyclone or Mind Control through a big defensive*, and nothing else: no heal reaches the target,
  so the defensive runs out while they stay low. A stun through a defensive is not the play, because
  their healer heals through it. The 17 Oct rule (any lockout through any big defensive) was wrong.
- Kept: crowd control on a teammate in their go that you could dispel, and a healer's opening casts.

## The data files that decide what is seen

Every feature sees a button only through these. A spell missing from them is invisible to the
goes, the deaths, the answer sheets and the comp library.

| File | Decides |
|---|---|
| `data/arena-logs/spell-classification/{offensive-spells,offensive-buffs,defensive-cooldowns,mixed-cooldowns}.json` | offensive, defensive or mixed. Hand-promoted (rule 11); the site's WoW Comps tabs read them too |
| `data/arena-logs/spell-classification/contextual-cooldowns.json` | spells read per press (Vanish, Mass Invisibility, Master's Call...) |
| `data/arena-logs/spell-classification/short-defensives.json` | defensives under the 45s floor that still count (Feint, Crimson Vial, Fade...) |
| `data/arena-logs/spell-classification/defensive-fit.json` (`App\Support\DefensiveFit`) | whom each defensive on an answer sheet can reach (self, a teammate, either, the team) and what it covers (all damage, physical, magic, a heal, breaking CC, hiding). Sorts a death card's ready defensives into could have saved them, other answers, and could not help (with why), and feeds Improve's "In N of your last 15". Read when a card is drawn: a tag change redraws every card and Improve page at the next `wow:game-cards`, with no re-measure. Drafted by `tools/match-review/defreach.php` (where each landed across the archive) and `defensivefit.php` (the spell data's schools), reviewed by the player on 2026-10-13 |
| `data/arena-logs/spell-classification/cast-aliases.json` | cooldowns cast under an id with no cooldown in the data, and the copy whose cooldown and tags they take (Radiant Glory's Avenging Wrath, Havoc's Metamorphosis, Smoke Bomb...). Found with `hiddencds.php` |
| `spells.dr_category` (curated, `cc-synergies-overrides.txt`) | what counts as crowd control, and which kind |
| `data/arena-logs/spell-classification/control-auras.json` | crowd control the log writes under an aura of its own, and the button it is credited to (Spider Venom, for Chimaeral Sting). A list and not a spell row, which would be a second, pressable spell in kits. Found with `cdaudit.php`, list 4. `"diminishes": false` marks control that shares diminishing returns with nothing (Unstable Affliction's silence, Sin and Punishment, Infernal Awakening): it counts as a lockout, and the two places that count diminishing returns skip it |
| `data/matchup-profiles/{class}/{spec}.json` | each spec's answers, control and interrupts (default build); the answer sheet starts here |
| `data/population/norms.json` (`wow:population`) | every spec's norms this season (output per free minute, presses per ability, time controlled, kicks), the habit and go outcome tables across every player in the archive, and the `evidence` table each Basics line quotes; a line with under 20 rounds on either side states no number |
| `data/kick-priorities/priorities.json` + `evidence.json` (`App\Support\KickPriorities`) | which casts of each spec are worth a kick, by tier, from Skill Capped's lists for 12.1 (names and tiers only), and each set against the archive by `tools/match-review/kickpriority.php --write`. A cast counts as a chance only when it is high or medium and the archive has seen it stopped; one never cast is not shown. Read by measure 15, the Basics, Improve and Comps pages and `/wow/pvp/{class}/{spec}`. Re-run the tool after a big batch of games or a new list; it never edits the priorities |
| `data/comp-playbook/go-cooldowns.json` (`wow:go-cooldowns`) | what each spec presses in its goes, counted from every measured round; the comp page's burst reads it. Under 20 goes or 5 players, a spec is "not enough measured" |

**Improve them from play with `tools/match-review/tagaudit.php`** (spells untagged or tagged wrong)
**and `hiddencds.php`** (tagged cooldowns the timeline cannot see, spec by spec). The tag audit sets
every spell's tags beside how it is pressed, and writes proposals. Neither applies anything. The loop and the 2026-10-04
decisions: `match-review-operations.md`, "Making the tags better from play".

---

## Reading games: the rules this work has learned

Each one is here because breaking it produced a wrong answer at least once.
1. **A count is a question, never a fault.** Read defensives in order: what was pressed, was it
   needed (`warrant.php`), and what it left for the next go (`cdledger.php`). Holding Pain
   Suppression because "overlaps are bad" lost a game on 3 Oct.
2. **Divide by the chance before comparing players.** Dispels per minute of something to dispel;
   kicks per kickable cast with the kick ready.
3. **A pattern must hold across sessions, and against the pooled games, before it is advice.**
   "Burst on their healer's crowd control" held in two sessions and failed over 325 goes.
4. **Judge a decision by its situation**: the enemy go live, their crowd control ready for you.
   Neither the outcome nor the target's health alone decides it.
5. **Every comparison carries its context**: difficulty, your teammates, your sample. Under 10
   games it is a lead (`MatchAnalysisService::LEAD_BELOW`).
6. **Describe; do not assign blame.** Ask what the player could control next time.
7. **Test a player's own explanation before accepting it, and say when it fails.** Lower dispels
   were not caused by pressure; Doubletapz's kicks were not slow.
8. **A log shows what happened, not what should have been done.** What the player should have
   pressed instead is an interpretation: it depends on the state they were trying to create and on
   what the log cannot see (positioning, comms). Say so when a review recommends anything
   (`arena-structure.md` Part 20.5). An unpressed button is not a fault either: holding can be the
   right trade, and spending can be (Part 20.3).

## The website's pool

Every round players upload feeds the shared norms by default (Chriso, 2026-10-10), and **the
website rebuilds them itself** (2026-10-11): no PC, no commit, no deploy.

```
upload batch -> /api/coach/done -> RefreshPopulationNorms (queued, 2 min later, one per burst)
             -> wow:population-refresh: wow:pool-export (every stored round, hashed, no names)
                + the archive bundle (storage/app/population, uploaded once)
                -> wow:population --aggregate --live -> storage/app/population-live/norms.json
pages read BuildPopulation::normsPath(): the newer, by builtAt, of that and data/population/norms.json
```

About 8 seconds and 150 MB. Every deploy runs the refresh too, so the live copy is always measured
by the deployed code. A match in both the archive and the uploads is counted once.
`App\Support\PopulationGame` writes both sources' games; `App\Support\DefensiveDecisions` is the
classifier the build and the Basics tab share.

**After a `RoundAnalysisService::VERSION` change**, the archive bundle on the server is the old
version and drops out of the build until replaced (uploads re-measure on their own, as each app
sends its rounds again). Until it is replaced, the deploy's rebuild holds only the few rounds
uploaded since; pages keep reading the committed copy while the live one rests on less than half
its games (`App\Support\LiveOrCommitted`, added after the 17 Oct bump left 30 spec guides at 404
for ten minutes). So commit the re-measured norms with the change, deploy, then load the bundle at
once. The bundle's files belong to the queue's user (`christian`), so run the load as that user. On
the PC:

```
php -d memory_limit=3G artisan wow:population --fresh          # re-measure the archive
php artisan wow:population --bundle=population-archive.jsonl.gz
# upload it (DEPLOY.md, "Connecting"), then on the server:
sudo -u christian php -d memory_limit=1G artisan wow:population --aggregate --archive=<file> --live
```

## The research tools

`tools/match-review/` (indexed, with the question each answered, in `match-review-tools.md`):
`patternread` (patterns over every stored game) · `cdledger` (the ledger) · `warrant` (was each
defensive needed) · `dispelread` · `kickread` · `tagaudit` · `specread` (one spec, side by side) ·
`feralread` · `killread` · `rotation` · `sessionread` · `hiddencds` · `describe`. Their output names other players
and is never committed.

**Leave a tool behind.** A one-off script that answered a question becomes a tool here, plus a
line in `match-review-tools.md`, so the next session runs one command instead of re-deriving it.

## Traps in this area

- **In the retired `MindCollectorLogs.ps1`:** PowerShell variable names ignore case (a loop variable
  `$c` replaced the colour table `$C` and the app died at startup), and the script stays plain ASCII
  (PowerShell 5.1 reads it as ANSI).
- **A Blade directive glued to a letter is not compiled** (`a game@if`): the template then fails
  with an unbalanced `@endif`.
- **The card cleanup deletes every `.html` that is not a game**, unless it is excluded by prefix.
  It deleted the Improve pages on every run until `improve-` and `comp-` were exempted (`player-`
  too, since the Classes page, and `mate-` and `teammates.html` since the Teammates page). A new kind of page needs its prefix added there.
- **The classification's `byName` is keyed by the exact name**, not lower case. Lower case missed
  Roar of Sacrifice.
- **A talent is not "ready" unless the player took it**: profiles are the default build
  (`CooldownLedgerService::takes()`).
- **The Garrote aura is the 18-second bleed, not the 3-second silence.**
- **`collect(...)->first()` is null on an empty side**: `null + [...]` throws.
- **A removal in the log is not a dispel.** SPELL_DISPEL also records Phantasm, a shapeshift
  breaking a root and Blessing of Freedom: 115 of a Feral's 133 "dispels" were Cat or Bear Form.
  A dispel is a spell with a `Dispel (38)` effect in the spell data
  (`ImprovementService::dispelSpells()`).
- **A session is read against the player's range of sessions, never their average.** Against the
  average, an ordinary 4-game session read as "better". A rate on a small denominator needs a
  floor too: two dispels on a session's few seconds of poison read as 15 a minute.

## Open items

- The warrant read is stored (version 9) without its replay: whether a defensive *did* its job
  (the damage it removed) still needs `warrant.php` and the raw log.
- Comp advice needs other players' games against the same comp. The site's comp cards read the pool (`/wow/comps/played`, `CompLibraryService::buildPool()`); the app's own Comps page does not yet.
- A before-the-gates card needs the addon to read enemy specs in the prep room; the combat log has
  only your own team until the gates open.
- Clips or screenshots at each enemy cooldown: measure the combat log's write delay first.
