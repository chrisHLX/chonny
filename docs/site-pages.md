# The site's pages

*Moved here word for word from CLAUDE.md on 2026-10-04, to keep that file to orientation and rules.*

- `/` — MindCollector's home, a card per game (`PlatformController`, `config/platform.php`). `/wow` —
  `Landing`, WoW's home; signed-in players go to `dashboard`.
- **The sidebar's tabs (2026-11-19):** Midnight (retail, `/wow/*`), Forever (`/wow/forever`, and since
  2026-11-23 `/wow/forever/pvp`, since 2026-11-26 `/wow/forever/crafts`, since 2026-11-27 `/wow/forever/gear`) and SC2, each with its own menu under the switcher. Forever's menu is
  mostly the Forever page's parts
  (`#professions`, `#auction`, `#uses`, `#ledger`, `#prices`, `#pvp`, `#start`, `#faq`): keep those ids
  if the page is laid out again. A page of no one game (the home, profile, friends) keeps the last tab,
  from the session (`PlatformController::navGame`).
- `/dashboard` — `Home`. Since 2026-11-03 it leads with your own games (`RecentGamesService`, read
  from the Your games index): the latest session's record, team MMR, its games with the comp met as
  icons, the Improve focus for the character played most, and the last loss, each opening that page
  on Your games (`#game=` / `#improve=`). An account without games gets the step it needs instead
  (get the app, play a game, or "N rounds arrived" while pages build). Then other players' guides,
  with game-data updates folded into one line, and your guides, characters and friends beside them.
  The phone tab bar is Menu, the gold Your Games, then one tab per game (Midnight, Forever, SC2;
  2026-11-24), the page's game lit in its colour; Comps and Guides are in that game's sidebar menu.
- `/wow/matchup-lab` — `MatchupLab`. Two comps on one clock: whose kill window opens first,
  and why, read at three execution settings. The only page answering a question about a
  *matchup* rather than about one spec or one comp.
  - **How a side trades its answers** (2026-10-07, `TradePlanService`, follows the trigger table's
    toggle): each enemy go with the answers it took, their stacked reduction **multiplied** from each
    spell's own "Modify Damage Taken%" effect (Barkskin 20% + Survival Instincts 50% = 60%, not 70%),
    what the thinnest player held when the next go came, and advice from their go cadence against
    the side's cooldowns (alternate the short answers when they go often; two on one go is affordable
    when they go rarely). Grounded in `docs/learning/population-findings-2026-10-07-trading.md`:
    spending more per go did not win more, an answer back for the next go did. Cooldowns shortened
    in play (Savage Momentum) are named as a limit, not modelled.
- `/wow/game-review/{id?}` — `GameReview`, the **same-spec review** page that "Your games" links to
  (the upload moved to Your games; the raw tool output at `/wow/game-review/analysis` is admin-only
  since 2026-10-05). The matchup read **backwards**, off a game that
  actually happened: rounds won and lost, every player's effective healing, absorbs, overheal and
  damage, and a **same-spec mirror** diff of talents, PvP talents, gear and stats. The mirror is
  the unit because an identical kit leaves only build, gear and play.
  - **`auth` middleware, and private to the viewer.** A review names five other players with
    their talents and their gear. It is a signed-in player's record of their own games, never a
    public browser — it shipped public for about twenty minutes on 2026-09-25. The route's
    middleware and the component's own scoping are both meant to be there.
  - **Solo Shuffle only** (`LobbyReviewService::reviewable()` filters on `isRoundBased()`). A
    shuffle reliably produces the mirror; more importantly the 16 oldest archive matches came
    from the wowarenalogs feed and are **other people's games**, which the bracket filter
    excludes by construction rather than by a maintained list of ids. Bringing 3v3 back needs an
    owner recorded at ingest, not a bracket check.
  - **The review artifact is gitignored, not committed.** It was briefly committed, which
    published it. A review is user data; it reaches production by being uploaded by its owner,
    never by a deploy.
  - Reads **only** `data/arena-logs/lobby-reviews/*.json`, never the gitignored archive, per
    rule 14 — there is a test that deletes the archive and still expects the page to render.
    Throughput comes from `CombatantThroughputService`, the first thing here to measure output at
    all; its field offsets are read from the end of each log line and every one was measured, not
    assumed.
- `/wow/coach` — `CoachController`, **"Your games"** (was "Your coach"; since 2026-10-05 the one page
  for a player's own games, merged from Game Review, Your analysis and Your coach). Tabs: Games,
  Improve, Comps, Shuffle, **Classes** (the app's pages; Classes from 2026-10-07: the
  highest-rated and the most experienced player of each spec you met, by class, each with a page
  of what they pressed, `ClassLibraryService`), **Same spec** (the lobby reviews below, each opening on
  its own page) and **Upload** (the browser upload, `GamesUpload`, plus the desktop app key). A
  browser upload now builds the same pages as the app's (`ArenaUploadController::assemble`
  dispatches `BuildCoachPages`), so a player needs nothing installed. Before the merge it was the desktop app's pages (each game, Improve,
  Comps, Shuffle) for a signed-in player, built on the server from the games the app uploads with the
  player's key (made on this page, shown once). Auth, read only from the viewer's own folder. One copy
  of every page with the app; see `match-review.md`, "The same pages on the website".
- `/wow/videos` and `/wow/videos/{youtube id}` — `VideoController`, **games on video** (2026-10-28).
  The games players uploaded to their own YouTube channel from the app, each on a page with the video
  and the game's timeline under it (the Watch page in a frame, `/wow/videos/{id}/timeline`), and a
  library filtered by what the log knows exactly: a spec in the game, the recording player's spec, a
  class against them, bracket, result, MMR. **Public, and that is deliberate:** a page exists only while
  YouTube lets others watch the video (unlisted or public; a private video's page is its owner's
  alone), and it names specs, never players: `WatchPageService::html(public: true)` relabels each
  round's players in memory ("Disc Priest", "Their Disc Priest") and scrubs any name left on the page.
  The library holds videos public on YouTube unless the owner chose otherwise (`youtube_videos.listed`,
  set on the owner's page or Your games > Videos). What YouTube says (privacy, processing, views) is
  asked by `YouTubeVideoService::refresh`: the owner's upload link if Google lets that scope read, a
  plain API key (`YOUTUBE_API_KEY`) if set, else oEmbed (playable or not, no views).
  **Layout (2026-10-29):** the page's heading is two short lines and on a wide screen the frame takes
  the rest of the window, because watching and reading the timeline at once was hard under the old
  tall heading. Inside the Watch page the players sit beside the video when the window is 1,100px+
  wide, under it in their own scrolling box otherwise (below 760px not a box: the teams stack and the
  page scrolls, or the enemy team reads as missing, 2026-10-30), and fold away; the video's height has five
  steps. All of that is remembered per viewer (`localStorage` `watch-view`) and applies to every Watch
  page, the app's and Your games' too. Previous/Next and the Show filters stay under the video as it
  scrolls; how to read it and the line-up fold, open only when the video must be lined up by hand; a
  round's moments fold, and in a Solo Shuffle each opens as the video reaches it. The timeline's cache
  key carries the view file's time, so a deploy redraws it.
- `/wow/match-analysis` — **redirects to `/wow/coach` since 2026-10-05** (Improve replaces it; the
  component and its service are kept, unrouted). Before that `MatchAnalysis`, **"Your analysis"**: a player's own uploaded games combined
  into the wins-against-losses read (review table, who you played, what differed, a takeaway for your
  role). Auth, scoped to the viewer. Each game is measured at upload by `RoundAnalysisService` (the raw
  log is discarded straight after) and every player's experience is looked up by a queued job. See
  `match-review-operations.md`, "Your analysis".
- `/wow/comps` (was `/wow-comps`) — `WowComps`, the heaviest page. Tabs: **How to play it** (first
  and default since 2026-10-05), **Learn** (was Basics until 2026-10-30), Offensive/Defensive Cooldowns, Mobility, Crowd Control, PvP Talents,
  Burst Window. Since 2026-10-05 the eight basics are their own **Basics** tab, so "How to play
  it" starts with the team's plan (Chriso: people had to scroll past the basics to reach it).
  - **This season's top comps** (`CompBoard`, lazy, below the three slots). From 2026-10-19 to
    10-21 this was the whole board; now it is a preview of the leaderboard (Chriso: "just the top
    5 different comps and MMR as a preview that allows people to then click the comps
    leaderboard"). **The page is for choosing and learning a comp; the leaderboard is for real
    games**, and the preview follows that: with no comp picked it is the top five (games, win
    rate, MMR), and a row loads that comp's most-played line-up into the slots
    (`WowComps::pickLineup()`, the `pick-lineup` event); once a comp is picked it is one line,
    that comp in real games, with "See its games" (its card) and the leaderboard. Remounted by
    its `:key` when the comp changes (`WowComps::boardKey()`).
  - **Leaderboards** (`/wow/leaderboards`, `Leaderboards`, in the sidebar under Plan, 2026-10-21).
    Three tabs (`?tab=games`, `?tab=players`). Since 2026-10-29 the dashboard layout: a header with
    an icon, each comp's most-played line-up as spec icons, the team's experience as a badge (the
    board's bands: Rival 1800+, Duelist 2100+, 2400+; "R1" and Gladiator titles cannot be read from a
    best rating), a spec filter (`?spec=`, Blizzard's id, `CompLeaderboardService::board($exp, $spec)`),
    and a side column with the newest games, the top US ladder players seen in uploads and the app.
    **Filters (2026-10-30**, Chriso: "the grey filtering boxes on top look too basic and we don't have
    the ability to filter properly"): one panel for Comps and Games (`livewire.partials.leaderboard-filters`),
    pill rows and the spec picker (`x-spec-picker`, 2026-10-30: no native dropdowns, `docs/design-system.md`), with the chosen filters as chips under it and Clear all.
    Both tabs: a spec on either team (`?spec=`) and the region (`?from=`, `CompLeaderboardService::REGIONS`,
    Chinese games apart). Comps: experience (`?exp=`) and sort (`?sort=` games, rate, mmr, exp; a win
    rate over fewer than 5 games sorts last). Games: a comp on either team (`?comp=`) and the game's
    rating, its two teams' MMR averaged (`?mmr=`). The teams are read from the cache once a request
    and each filtered list is cached 30 minutes, so a filter costs a cache read.
    **Games** (2026-10-27, Chriso: "have in leaderboard
    individual matches so we can click on the match card"): every 3v3 game this season, newest
    first, one row a match (`CompLeaderboardService::recentGames()`), each opening its own card.
    - **Comps** (Chriso: "comps with exp and mmr and then matches ... just comp filtered by
      EXP"). Every 3v3 comp in the games uploaded since the PvP season began (Blizzard's season
      start, cached a day), by its three classes (RMP and RMD apart), both teams of every game, a
      game uploaded twice counted once: games, record, win rate, the teams' MMR and exp, its
      most-played line-up, and the three highest-rated players on Blizzard's 3v3 ladder seen
      playing it ("Played by", each linked to their player page). Filtered by the team's
      experience (`CompLeaderboardService::EXP_BANDS`: 1800, 2100, 2400, the rating milestones
      players name; `?exp=`); a team whose experience Blizzard cannot give is left out of a
      filter, and the page says how many are known. No comp-vs-comp: the record against each comp
      stays in the board's data (a `/vs` card still opens) but is not drawn. Read from
      `arena_round_players`.
    - **Players** (Chriso: "integrate the comps to player leaderboard"). Blizzard's 3v3 ladder
      for a region (`?region=`, `pvp_leaderboard_entries`, pulled daily), 100 at a time to 1,000,
      each player with their newest games (`LADDER_GAMES`), each linked to the game and drawn as both
      teams' spec icons; "Seen in uploaded games" keeps only those. Blizzard's ladder names no team, so "seen on" is only ever what
      uploads show, and the page says how many ladder players have any. A 3v3 entry names no spec,
      so a player's class comes from their Shuffle or Blitz entry, else from their games. Matched
      on region, realm (`RealmDirectory::key()`) and name (`CompLeaderboardService::whoKey()`).
      **Class and spec filters (2026-10-31**, Chriso: "the ability to filter by class and spec as
      well"): `?class=` (a row of class icons, then that class's specs) and the tabs' shared
      `?spec=`, which decides the class when both are set. A spec means one the player has played:
      their uploaded games first, then their Shuffle and Blitz entries, so it can differ from what
      they play in 3v3, and the page says so and how many players have a known class; the rest are
      left out of a filter. **A grid, not a table:** the games' width pushed the rating off a
      phone. Below `lg` a player's games go under them, and the header and rows share one column
      set (`$ladderGrid`).
    Players are named here, where the comp card names no one: only players on Blizzard's public
    ladder, and the same games already show on their public player page.
  - **A comp's card** (`/wow/comps/played/{comp}/{vs?}`, `CompsPlayed`): the desktop app's comp
    page (`CompLibraryService::buildPool()`) from every uploader's games against it, each read from
    the side that faced it (`CompLeaderboardService::flip()`), every name replaced by its spec.
    Signed out, a sign-up overlay over the sample comp page, blurred; any account opens the card
    (`CompsPlayed::canOpen()`, `CompCardController`). Until 2026-10-27 it needed the app connected
    too (Chriso: "they need to install the app and sign up"); in that month 16 of 17 visitors who
    opened a card hit the wall and none got through, and since the card names no one, the sign-up
    is now the whole ask. The app opens a player's own games.
  - **One game** (`/wow/comps/game/{round}`, `CompGame`, 2026-10-27): the app's game card for one
    game of the board, every name swapped for its spec before it is drawn and the page checked for
    any name left (`GameCardService::pooled()`; it is not shown if one is). Basics, Moments, Checks,
    Worth a look and notes stay off: they are about the uploader's own play. **The timeline** is one button
    above the card (`/wow/comps/game-timeline/{round}`, `CompLeaderboardService::timeline()`, 2026-10-30): the
    Watch page with every name swapped and never the uploader's video, whose channel would name them;
    same access rule. A player's page links here too ("Open game"). Opened from
    each game on a comp card ("Open this game", read as the team facing the comp, `?as=them` when
    that is the side the uploader played) and from the Games tab (read as the uploader's team).
    `?from`/`?vs` name the comp card the back link returns to, landing on its games (`#games`);
    without them it goes back to the Games tab. Same access rule as a comp card. Both frames grow
    with their page (a ResizeObserver), so a phone never scrolls inside a frame; the comp card's
    open game no longer ran off a phone's edge once `tr.more td` stopped padding the tables inside it.
  - **How to play it** (`CompPlaybookService`, `livewire/partials/comp-playbook.blade.php`) is a
    plain guide for a player new to arena, so someone can be sent to the page. The eight basics went on
    2026-10-30 for a **Learn your spec** card (the **Learn** tab): PvP guides and class quizzes, with a guide
    and a quiz for each picked spec. Then for the three specs:
    lock their healer, the buttons to press together, control for the player being killed,
    defensives one at a time, kicks and peels. Everything from play is in
    `data/comp-playbook/go-cooldowns.json` (`wow:go-cooldowns`):
    - **The healer lock is each spec's signature combo put together** (Chriso's idea, 2026-10-05):
      a Hunter's most common run on the healer is Intimidation > Freezing Trap, a Disc Priest's is
      Psychic Scream, so Jungle reads "Maim or Intimidation > Freezing Trap > Psychic Scream". One
      step per kind of control, stuns first; two players with the same kind are alternatives. A
      spec seen controlling a healer in under 10 goes falls back to the CC formula's pick.
    - **Kill-target control is where players put each stun or silence, counted per player:** each
      player with 5+ placements votes their share on the target, so one prolific player cannot
      decide it (per cast, Rastic's Maim on the healer 108 to 36 outvoted Crawlordx's on the target
      64 to 22). Mean vote 0.6+: kill target (Kidney Shot 0.62, Storm Bolt, Leg Sweep). 0.4–0.6:
      split, settled by **range** (Chriso: the melee is already on the kill target, ranged control
      reaches the healer): melee (10 yd or less) goes on the target (Maim 0.50), ranged on the healer
      (Binding Shot 0.54). Split with no range in the data: shown **both ways** (Chaos Nova). Only
      stuns and silences can be kill-target control; a healer's own stuns stay in its lock. Under 2 voters or 20 placements, the kit's stuns and silences round it out. A run
      holding a kill-target stun is skipped for the lock; a healer's split stun stays in the lock.
    - **Not measured yet:** roots and Solar Beam's silence are not control in the goes, so a Balance
      Druid's "root, beam" cannot come from play.
    - "Never crowd control the player you are hitting" was removed as a basic (Chriso, 2026-10-05).
  - **Why counted from play:** the longest cooldown made Shattering Throw Arms's big button, and the
    classifier's Buff/Spell label made Tricks of the Trade Subtlety's. A spec with too few measured
    goes says so. It does not say which defensives can go on a teammate: the data has no
    personal/external split (see `MatchupProfileService`).
- `/guides/{slug}/edit` — `Guides\Builder` + `Guides\Palette`; `/g/{username}/{slug}` —
  `Guides\Show`; plus `/browse-guides` and `/claudes-comp-guides` (machine-drafted).
- `/pvp-guides/{class}/{spec}` — `PvpGuides` shell over four panels (kit, burst, spells,
  counters), each also standalone at `/class-guide`, `/burst-guides`, `/spells`,
  `/spell-counters`. Under the header, the **Empowered spells** box (2026-11-01,
  `partials/empowered-casts`, `App\Support\EmpoweredCasts`): cast, buff, result, from the committed
  `data/empowered-casts` files (`docs/class-mechanics.md`). The same box is on `/wow/pvp/{class}/{spec}`,
  which is where the sidebar's PvP Guides leads.
- **Teammates** (`/wow/coach` tab and the app, 2026-11-01): `TeammatesService`, `desktop/teammates`,
  `desktop/teammate`. Who you queue with in 2v2 and 3v3, your record with each, your own comps' records,
  and what we already hold on a teammate. Never asks Blizzard. Best win rate first from 10 games.
- `/spell/{id}` — `SpellDetail`; shared `SpellDetailModal` everywhere else.
- `/wow/quiz/basics/{class?}/{spec?}` — `Quizzes\BasicsCheckPlay`, the **arena basics check**: one
  question per basic (the comp page's list), built by `App\Quiz\Wow\BasicsCheck` from the spec the
  player plays where the data allows (their go button and a partner's from the go-cooldowns file,
  their DR, their defensives; kick questions from the game's cast-time control), authored where it
  cannot (what a go is, when to swap, line of sight), every answer from an [OBS]/[DER] claim with its
  brain.md anchor. The result says basic by basic what to work on. No mastery written (rule 35).
  Linked from the quiz index and the comp page's basics.
- `/wow/quiz` — `Quizzes\WowQuizIndex` / `WowQuizPlay`, plus concept drills at
  `/wow/quiz/{class}/{spec}/drill/{concept}` (`Quizzes\ConceptDrillPlay`). A level and a concept
  are two ways of choosing the same generated question types; `App\Learning\ConceptCoverage` maps
  concept → `brain.md` sections → types, and names why four of the seven concepts have none.
  Drill results are **never** written to `UserConceptMastery` — see the Rules.
- `/characters` — `Battlenet\Characters` / `CharacterShow`.
- `/wow/players` and `/wow/player/{region}/{realm}/{name}` (`Players\Search`, `Players\Show`,
  2026-10-19, Chriso: "build our own version of check pvp"): any character's exp, titles, ratings,
  the rating history this site has seen (`player_rating_snapshots`), gear and talents. A looked-up
  character is a `battlenet_characters` row with no account (`looked_up_at` set), the same row its
  owner's link would find. The page serves what is stored; only a browser (`wire:init`) asks
  Blizzard, when nothing is stored or it is over 6 hours old, 15 lookups a minute per address. The
  talent tree is drawn the same way, after load: ~330 KB of HTML a character (it was also 5s and
  750 queries until `TalentSelector` kept one description service per tree, 2026-10-19; now
  ~0.2s, its resolved descriptions cached per spell cache version). Public data only, nothing says whether a character is linked here. Looked-up players
  are in the sitemap; linked-only ones never are.
  Also on a player page, none of it asking Blizzard: their places on Blizzard's leaderboards
  (`pvp_leaderboard_entries`, pulled daily by cron, `wow:pvp-leaderboards`), their rating history
  (`player_rating_history`: one row per character, bracket and season, a point per change, written
  by both the pull and a lookup), and every uploaded game they were in, whoever uploaded it
  (`arena_round_players`, indexed whenever a round's payload is saved; Chriso 2026-10-19: "just
  show everything for now"). So a leaderboard player or one seen in a game has an indexable page
  before anyone looks them up. The search box suggests names as you type from all three
  (`Search::suggestions()`), the way Check-PvP does.
- `/top-damage-rotations`, `/cc-chains`, `/cc-review`, `/friends`, `/guilds`, `/profile`.
- `/`, `/wow`, `/sc2`, `/lol` (2026-10-17, Chriso: "look more like a platform"). `/` is MindCollector's
  home (`PlatformController::home`): what it is, and a card per game from `config/platform.php`
  (WoW live, SC2 and LoL coming soon). The WoW front page (`App\Livewire\Landing`) moved to `/wow`
  unchanged, still logged as `landing`; signed-in players are still sent from it to `/dashboard`.
  `/sc2` and `/lol` say what is coming and take "tell me when it's ready" (`game_interests`: by the
  account when signed in, by email otherwise, with a hidden field against scripts; counts on
  `/admin/page-usage`). The sidebar has a game switcher; WoW's menu, its reference pages and its
  training show on WoW's pages only, and a coming game's page shows its own short menu.
- **The 2026-10-18 pass on reading as one product** (Chriso: "Does the website look coherent enough
  as a product?"; the review and its nine points are in the session, the fixes here):
  - `/wow/sample` (`SampleGameController`): four real pages the app drew (a 3v3 game, a Solo
    Shuffle, Improve, a comp) with every name swapped by `tools/app-pictures/anon.py`, committed in
    `resources/sample/wow/`, in a frame with tabs. Anyone can open it. **"Your games" (`/wow/coach`)
    sends a signed-out visitor there** rather than to a bare sign-in box, with "Sign in to see yours".
    Tracked as `wow_sample`. Regenerate it the way the app's pictures are (`tools/app-pictures/README.md`).
    **"Watch a game"** (2026-10-26) is the Watch page of 25 Oct 19:11 on the game's own clock: falls,
    arena frames and the casts line, names swapped at the source by `tools/app-pictures/watchsample.php`
    and checked against every name held. `/wow/sample?tab=watch` opens on it; `/wow/app`'s "Watch any
    game back" section links there, and its new optional step sets up OBS recording.
    **"If something isn't working"** (`/wow/app#help`, 2026-10-26): the install problems the first
    players hit (Windows or antivirus, Connect, WoW not found, no games, old games, where to ask), in
    the app's own words. Keep it matching the app's labels when they change.
    **`/wow/forever/pvp/{class}`** (2026-11-23, `ForeverPvpController`, tracked as `forever_pvp`, in Forever's
    menu as PvP Guides): each class's abilities by retail's categories, no talent builds yet
    (`docs/forever/pvp-guides.md`).
    **`/wow/forever/crafts`** (2026-11-26, `ForeverCraftsController`, tracked as `forever_crafts` with the
    auction house as slot, in Forever's menu as Crafting Profits, linked from `/wow/forever#prices`): what
    each craft earns on one auction house right now, at each item's newest price in the 7 days up to
    its newest shared scan, with the week's median beside it as "usually" (2026-12-14), most profit a
    craft first. `ForeverCraftsService` does the sums, cached until the market's next scan; the recipes
    are the addon's own Data.lua (`ForeverRecipes`), cooldowns `data/forever/recipe-cooldowns.json`
    (`forever:recipe-cooldowns`). The crafts go to the browser as JSON and are drawn there 100 at a
    time: drawn as HTML, 1,200 crafts were 3.3 MB (505 KB now, 76 KB gzipped). See
    `docs/forever/observer-handoff-2026-11-10.md`, "Crafting Profits". **Blizzard's changes (2026-12-16):** a
    craft whose product or recipe a Forever fact names gets a blue "Blizzard changed it <day>" tag and, opened,
    "What Blizzard changed" (newest four, each linking its post), from `ContextLibrary::foreverByName`
    (`docs/context.md`). "Only the N crafts Blizzard changed" shows just those, losing or rarely listed too.
    Cooldown tags went grey so blue means Blizzard only.
    **`/wow/forever/gear`** (2026-11-27, `ForeverGearFinderController`, tracked as `forever_gear` with the
    picked stats as slot, in Forever's menu as Gear Finder, linked from `/wow/forever#prices`): the best
    weapons and armour for a level by the stats the player picks, each with a weight (Chriso: players put
    in the stats they want; no priorities of ours). Filters: level, class (from items' "Classes:" lines),
    slot, lowest quality, armour and weapon types. A plain GET form, so a search is a link.
    `ForeverGearFinder` ranks the addon's sweep (`forever_items`, plus suffix versions) and adds the AH
    price this week, vendors and the recipe that makes it. Hit and crit count as the tooltip's %. Items
    with no level requirement more than 10 item levels above the player are hidden unless asked: many
    boss drops have none. See `docs/forever/observer-handoff-2026-11-10.md`, "Gear".
    **`/wow/forever`** (2026-11-12, `AppDownloadController::forever`, `app/forever.blade.php`, tracked
    as `forever_page`): what the app and its Auction House addon (Observer in code) do in WoW Forever (professions, the
    auction house and shared prices, the ledger, PvP clips), getting started, and what it reads and
    shares. Same download as `/wow/app`, which links to it from a card under its showcase, and whose
    privacy line now says it reads the Forever addon's file and shares auction scans. Every claim is
    what app 0.6.11 does: keep it true when the app changes.
  - `/wow` (`Landing`) is the WoW hub: the sample and the app's page up top, then the planning
    tools, "Learn the game" (basics check, class quizzes, spells) and the latest guides. The app's
    pitch, slides and setup steps are `/wow/app`'s alone; the two pages were nearly the same.
  - **`/wow/updates`** (2026-12-16, `GameUpdatesController`, tracked as `game_updates`, in the WoW menu
    after Player Lookup as Latest Updates, linked from the Home feed's game-data item): each spell-data
    import's changes by class, from `spell_changes` (`GameUpdatesService`). Cooldown, charges and
    duration as before, plus each effect's base value and SP, AP and PvP coefficients (recorded since
    2026-12-16, for any spell a class owns so spec-aura tuning shows), and the numbers that moved in a
    tooltip whose words stayed the same. Each change is green when the spell got stronger (a shorter
    cooldown, a bigger number either side of zero), red when weaker. A tooltip number gets a colour
    only when the words around it make it an amount of damage, healing or absorption; a cost, a
    duration or "damage taken" stays gold and counts as neither (`tooltipDirection`). Fed weekly by
    `wow:weekly-spell-refresh` (`docs/automation.md`).

    **From Blizzard** comes first (`#blizzard`, from 2026-12-16): the newest 40 context entries (`ContextLibrary`,
    `data/context/`, `docs/context.md`), with an All / Retail / Forever filter.
    - Each entry shows its date, game, kind, title and our summary. The first three are open.
    - Its facts are grouped by class, or by topic (Raids, Items...). Each fact is marked stronger or weaker
      from the reader's `change`, never from our own judgement of the numbers.
    - A retail fact links each ability it names to that class's spell of that name, the copy in the spellbook.
    - Every entry ends with a link to Blizzard's post, which is the authority.
    - The spell-data changes follow under "In the game's data" (`#data`).
  - The WoW menu (2026-10-27): Your games, Get the app, Leaderboards, Player lookup; then Plan
    (3v3 Comps, Matchup Lab), Guides (PvP Guides, Player guides), Learn (Class quizzes, Arena basics
    check). Arena Kit left the menu: its pages stay, reached from each PvP guide's "talents and kit"
    link, and PvP Guides is lit on them. **Lab** (Claude's comp guides, Top Burst Windows, Top 10 CC
    Chains) and Training show for admins only, at about 10 sessions a month each; their pages stay
    up. "Your library" shows only to a signed-in player. The Brain stays out of the menu (2026-10-05).
  - 3v3 Comps and Matchup Lab still open with empty slots (WowComps::PRESET_COMPS says why), and
    their empty state now offers the common comps one click away (Matchup Lab: "RMD against Jungle",
    `applyMatchup()`, counted as two presets).
  - Arena Kit (`components/spells/table.blade.php`): no raw spell ids under names; a modifier that
    names the spell itself, or repeats one already listed (one per internal copy, rule 3), is shown
    once. A signed-in player with Battle.net characters opens on their own spec. The "(varies)" text
    is a resolver gap, counted in `knowledge-gaps.md`.
  - League of Legends was unlisted until 2026-12-29, when it went on the home, the switcher and the sitemap
    with its playstyle questions open at `/lol/diagnostic` and Riot's notice
    on `/lol` (`docs/lol/plan.md`). Four games sit two by two in the sidebar's switcher. `/diagnostic`, the old cross-game picker with its own header,
    redirects to `/`.
- `/sc2/quiz`, `/sc2/quiz/{race}`, `/sc2/quiz/{race}/level/{level}`, `/sc2/diagnostic` (2026-10-18,
  Chriso: "do the diagnostic and game quizzes for sc2 so there is some content"). SC2's first
  content, listed as "Open now" on `/sc2` and in its sidebar (`config/platform.php` `now`,
  `PlatformController::openNow`). The quizzes run on the shared engine (`QuizService::GAMES['sc2']`,
  `App\Quiz\Sc2`): four levels per race (costs, supply and time, the tech tree, Light/Armored and
  what an attack hits), every question built from `data/sc2/techtree.json` (the game's own data
  at 5.0.14, sc2-techtree, MIT) brought up to 5.0.17 by `data/sc2/roster.json`'s corrections, each
  from Blizzard's notes. Tracked as `sc2_quiz`, `sc2_quiz_play` (slot `race:level`).
- `/sc2/app` (0.9.0, 2026-12-31): the same page inside the desktop app, without the menu and out of search (`docs/app-games.md`).
- `/sc2/review` (**Replay reviews**, 2026-12-30): a player's `.SC2Replay` files read, measured and kept in their own browser
  (`resources/js/sc2`, tests `npm test`). What it shows, why, and its limits: `docs/sc2/plan.md`. Tracked as `sc2_review` (opens only).
- `/sc2/diagnostic`, `/lol/diagnostic` (**How do you play?**, rebuilt 2026-12-29; `Quizzes\PlaystylePlay`,
  `App\Quiz\Playstyle`, `data/playstyle/`). Pick a race or role, then ten questions with no right answer,
  some of them only for that race or role. The site works the style out itself: four scales, the first two
  making one of four styles. A question can be asked as a map, a slider or a list with a clock (`play` in the data,
  drawn from `quizzes/scenes/`, run by `resources/js/playstyle.js`): each is another way to pick the same four
  options, so scoring never depends on it. The result replays the answers, and "Share as a picture" is drawn on the
  visitor's device (`playstyle-card.js`, loaded when pressed), so none of it costs the server a request. `PlaystyleTest` holds that random answers land on each about equally, so run it
  after editing a question. An AI writes one thing, a paragraph comparing the player's answers
  (`PlaystyleNoteService`, Gemini, `services.gemini.note_model`), asked for after the result shows and left off
  when it fails. A player can write their own answer to up to five of the ten ("Something else"). `PlaystyleReader`
  sends those to the AI and takes back only four whole numbers for each; the result shows how each was read and
  the player can pick the closest option instead. **Typed text is untrusted:** it never reaches a call that writes
  text (the note gets the numbers' meaning), and it is blanked after 30 days. A finished quiz is a `playstyle_results` row, with the player's own yes, partly or no to
  "Does this sound like you?" in `fits`: read those before trusting the styles. Tracked as `sc2_diagnostic` and
  `lol_diagnostic`, with slots `start:{role}` and `done:{style}` for presses.
  **Why it was rebuilt:** the learning platform's diagnostic added up twelve traits offered unevenly (random
  answers came out patient or reactive 56% of the time in SC2, 50% in League), sent the AI the totals but not
  the answers, and asked for a race or role it never used. Its two modules redirect here
  (`ModuleQuizController`); WoW's still runs the old way at `/modules`, dormant.
- `/training` and everything under it (`Training\*` controllers, 2026-10-23, Chriso: "our steersman
  will be part of mindcollector under training") — **Training**: reasoning lessons (cybernetics,
  causal reasoning, statistics, systems, decisions, epistemology, experiments, incentives, AI,
  human factors) where the problem comes first, notes on any passage come back for a revisit, and
  mastery counts only new situations. Beside Home in the sidebar, not in the game switcher: it spans
  every game; the number on the link is what is due today. The link shows for admins only since
  2026-10-27 (Chriso's own test; the page stays public). `/training` is public (what Training
  is); `/training/lessons/{slug}`, `/notebook`, `/progress`, `/claims`, `/check/{A|B}` need an
  account; `/training/course-feedback` is admin. Plain controllers and Blade, not Livewire: the
  lesson's scripts (`public/js/training/`) expect a full page load, so the sidebar link has no
  `wire:navigate`. Took the `/training` address from the dormant learning profile, now
  `/learning-profile`. Tracked as `training_*` (ten keys). Everything else: `docs/training.md`.
- `/wow/pvp` and `/wow/pvp/{class}/{spec}` (`SpecPvpController`, 2026-10-16) — the spec guides
  written for search. Each answers what players type into Google ("ret paladin pvp talents",
  "disc priest pvp guide midnight": the autocomplete research is in the commit) with numbers counted
  from every player in every measured game: PvP talent pick rates, the cooldowns pressed in a go and
  the CC on the healer (`go-cooldowns.json`), deaths and first deaths against every spec, the
  defensives pressed when a go lands on them, interrupts, and the 3v3 comps they played with their
  record. The numbers are `data/population/spec-pages.json` (`App\Support\SpecPages`), written by
  `wow:population`'s aggregate beside the norms, so the server's `wow:population-refresh` keeps a
  live copy fresh from every uploaded round. A spec with under 8 rounds has no page (no thin pages).
  Every page states its sample, dates, rating band and how much of it is the uploaders' own games,
  and ends with the app. The old `/wow/pvp-guides` pages are titled "Arena Kit" since, so the two
  do not compete for the same searches, and link to the guide.
  **What to kick (2026-10-16):** each page lists the spec's casts worth an interrupt, in the tiers
  of Skill Capped's list for the patch (linked; names and tiers only), each with how often it was
  stopped when that spec cast it in the archive, a never-stopped cast saying so, and the casts
  kicked often that the list leaves out (`App\Support\KickPriorities`, `data/kick-priorities/`).
  "{Spec}s as kickers" gives the share of high-priority casts the spec's players stopped with their
  kick ready (measure 15), against every spec with a kick; under 20 chances it is left out.
  **Fixed the same day:** rows under 5% are left out of the goes and healer-control lists like
  every other list on the page (a "0%" chain was shown), a spec with under 20 measured goes shows
  no go section ("over 1 goes ... Touch of Death 100%" on Mistweaver), and the spec is named as a
  noun throughout ("a Fire Mage", not "a Fire"). **In the menu as "PvP Guides"** (under Plan, and
  the landing page's planning cards); the kit pages are "Arena Kit" there, as their titles are.
- `/admin` (`Admin\Overview`, 2026-10-19, Chriso: "combine the analytics into one spot"): the
  numbers in one place, people only. A visitor is a session where a browser ran a page
  (`confirmed_at`) or someone was signed in; where they came from is each visitor's first outside
  referrer or "Direct or an app link", so the rows sum to the total; the path from a visit to an
  uploaded game; accounts by method; 14 days by day; crawlers and scripts counted apart. Every admin
  page carries a tab strip (`admin/partials/tabs.blade.php`, shown by `layouts.app` on admin routes),
  and the sidebar has one "Admin" link under Home instead of the collapsed group at the bottom.
  Page usage's "engaged" now uses the same rule: it was "two or more rows", which one quiz load by
  a crawler met (276 of 303 "engaged" sessions of 12-19 Oct never ran a page). Diagnostic stats'
  sign-up form count shows people beside the raw page loads, and accounts created by any method.
- Admin: `/admin/content`, `/admin/talent-builds`, `/admin/page-usage`, `/admin/weak-areas`,
  `/admin/diagnostic-stats`, `/admin/api-usage`, `/admin/matches`, `/admin/search-pages`.
- `/admin/search-pages` (`Admin\SearchPages`) — how the spec guides do: readers (browser-confirmed
  sessions), how many came from a search engine, crawler visits, and what readers did next (the
  app's page, the download, connecting the app). Which searches bring them needs Google Search
  Console, not yet connected.
- `/admin/matches` (`Admin\Matches`, 2026-10-15) — every game uploaded to the site, by everyone:
  totals, games per day, each uploader (including anyone who connected the app and has sent
  nothing yet), and each game with both teams, the result, MMR and length, opening into its rounds
  and the uploader's own game card (`/admin/matches/{user}/{lobby}.html`). Built from
  `arena_reviews`; only the page's 30 rows are decoded, and MMR is read from the rounds in SQL.
  Played times are the uploader's clock (Australian games read 11 hours ahead of UTC). A game two
  people uploaded is two rows.
