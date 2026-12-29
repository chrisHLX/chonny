# Vision

A website that gives a player everything they need to reach Gladiator or higher in WoW arena.

There are no certainties in the path to Gladiator each season. But the game itself is knowable, and that is what the site captures.

It combines comprehensive class and spell data derived directly from the game with in-depth insight from real players and real match data. Together, an aspiring Gladiator can find what they need to model and simulate what happens in arena.

## The website

- **Speed** — the technology prioritises speed for the user.
- **Optimisation** — the architecture stays simple: the minimum number of parts needed to do the job.
- **Clean formatting** — information is presented with resolved, finished formatting. No broken icons or asset links, no placeholder symbols, no `(varies)` or raw formula calculations, no duplicate spells.
- **Clean data** — an accurate, up-to-date representation of spells, abilities, talents, and mechanics.

## The direction (2026-10-02)

**The product is specific to each player.** The player and the AI are a team, and the AI's job is
to move that player's rating up, session by session. It reads their own arena games: their class
and talents, the teammates they queue with, the comps they face. It measures them against the
players they actually meet, names one thing to work on, and measures it again next session.
Guides, spec reads and the arena model are the baseline a player is measured against, not the
product itself. The map of this work: `match-review.md`.

The spell data below stays the foundation: every coaching read sees a button only through it.

## Skill is a habit, expressed through a spec, against a comp (2026-12-28)

Chriso's model, and the way MindCollector should look for what makes a player better:

1. **The habit is general.** Avoiding crowd control, controlling the enemy healer in your goes, kicking, staying
   active. A habit belongs to the player, whatever they play.
2. **The spec decides how it is done.** Avoiding control as a Discipline Priest is line of sight, a timed Fade
   (with Phase Shift), fear immunity. A Preservation Evoker does it by flying. Same habit, different buttons.
3. **The comp decides what it asks for.** Against heavy control, such as mage and warlock, the same habit may
   need other timing, talents and playstyle than it does against a melee team.

So a read goes down three levels: which habit, how this spec does it, and what better players of the spec do
about it against this kind of comp. It applies to every habit and role, damage included.

**The comparison is with better players, not with the players you meet.** Matchmaking pairs equals, so win
rates sit near 50% and the opponents of your own spec are about your level. "Better" comes from outside the
games being read (best rating, Gladiator seasons). Each player counts once, is set against their own spec, and
a result has to hold in two separate halves of the players.

**Comps are grouped by what they ask of you** (how much control they aim at you, cast or instant), not by exact
matchup: nearly every exact matchup has too few games to read.

**A habit has to earn its place.** It is shown as something to work on only if better players do it more. If it
goes with winning but not with better players, the page says so. First test, and what it changed:
`docs/learning/population-findings-2026-12-28-players.md`.

## The platform (2026-10-17)

**MindCollector is a platform, one game at a time.** The same idea (read a player's own games against
the players they meet, name one thing to work on, measure it next session) applies to any competitive
game with a record of what happened. World of Warcraft arena is the first and the only one open.
StarCraft II is next: its replays hold the whole game, and its unit and upgrade data is public.
League of Legends is shown as coming (`docs/lol/plan.md`). Both are on the website only: neither goes in the
desktop app until its reviews are right there (Chriso, 2026-12-29).

The site says so: `/` is MindCollector's home with a card per game, each game has its own home (`/wow`,
`/sc2`, `/lol`) and its own menu, and a game that is not open yet has a page that says what is
coming and lets a player ask to be told. The games are listed once, in `config/platform.php`. A new
game gets its own route group and its own pages, never a parameter on WoW's (see the `/wow` route
group's comment in `routes/web.php`). What SC2 starts with is still to be chosen: replay reviews or a
unit and build reference (`docs/sc2/plan.md`). Achievements and credit rewards for improving are
proposed in `docs/achievements.md`.

## What building it has taught (2026-10-23)

Chriso's account of how building MindCollector changed his view of improvement. Full text, verbatim:
`docs/vision/feedback-loops-2026-10-23.md` (written with ChatGPT from his conversation; a view, not a
measurement).

**Improvement is a feedback loop, not information.** Goal, sensor, comparison, controller, action,
feedback: a thermostat, an arena player and a business run the same loop. Data improves nothing until
it is used to adjust behaviour and is then measured again.

What arena taught, each true beyond it:

- **The goal decides how feedback is read.** The same 150-rating loss is information, a failing
  strategy or a reason to quit, depending on the goal. Competing goals can look like a lack of
  direction. Hold goals steady; revise them deliberately.
- **Feedback is late.** A decision right for the moment observed can be wrong by the moment it lands.
  Experts look faster because they read earlier signals and anticipate: feedforward on top of feedback.
- **Actions change the system, not only the score.** A go forces answers, which changes what both
  sides have for the next go, and reveals how the other side responds. Pressure is worth the state it
  leaves, not the damage it does. The population findings point the same way: in every tier, what
  decides games is healer CC per go, defensives drawn and answers held
  (`docs/learning/population-findings-2026-10-07-top-tier.md`).
- **A measure can predict without explaining.** Losing with fewer than two defensives may be the
  consequence of losing control earlier, not the cause. Base rates, confounding, reverse causality,
  selection and timing all stand between a pattern and a recommendation.
- **Second-order effects feed back.** A cooldown that forces an answer can leave you open; a cut in
  labour cost can raise repeat jobs.
- **Loops compound both ways.** Confidence and practice reinforce each other; so do frustration and
  avoidance.
- **People are not thermostats.** They change their own goals and readings; attention, emotion and
  conflicting goals sit inside the loop.

**The missing piece is validation.** Three separate questions:

1. **Analytical validity:** is the reading of the data right?
2. **Behavioural validity:** does the recommendation change what the player does?
3. **Outcome validity:** does that change improve results?

A rating gain after using MindCollector proves none of them. Measure the specific behaviour, compare
like with like, and rule out other explanations. The same holds for business analytics: a dashboard is
not an improvement. **The product is the improvement process, with evidence that it works.**

The full cycle: **Observe → Model → Interpret → Decide → Act → Measure → Validate → Revise.** When a
recommendation fails, the system reconsiders its assumptions instead of producing another convincing
explanation.

**The broader question:** how do you understand a complex system well enough to make it perform better,
and show that your intervention caused the improvement? It applies to games, education, business
operations, personal development and possibly autonomous AI. Arena is where it is built and tested
first: a microcosm with a complete record of what happened.

> A system is not intelligent because it can explain what happened or recommend what to do next. Its
> practical intelligence is how well it uses feedback from reality to improve the next decision.

### Training (built 2026-10-23)

The reasoning behind this (cybernetics, causal reasoning, statistics, systems thinking, decisions,
incentives, AI literacy) is **Training** (`/training`), a section inside MindCollector, built here
first rather than as a separate product: if the ideas work in competitive games they work in
business, and a player's own games are both the examples and the test. How it works:
`docs/training.md`.

- Training sits **outside the game switcher**, beside Home, always visible, because it spans every
  game.
- **One notebook across the site.** Notes on a lesson passage and on a match finding come back for a
  revisit, where the player records whether their reading changed. Marking a finding "disagree" or
  "confusing" is also the coach's own feedback: which reads players keep disputing.
- **Lessons open on a problem**, ask for the player's reading before teaching, and count mastery only on
  a new situation in a different domain, first attempt. A before-and-after check on different problems
  measures transfer.
- **Concepts stay universal; a declared context (games, business) chooses the examples**, as in the
  player model (CLAUDE.md). Lessons are titled by the question a player asks ("Does a full go beat half
  a go?"), with the discipline as a label.
- Built: all 19 lessons across ten subjects from the `steersman` prototype (now superseded), notes
  that come back, the reasoning check, claims with calibration, and the course's own feedback page.
  The burst lesson sets its teaching model against what the archive measured (the population
  findings of 2026-10-07).
- Not built yet: notes on match findings in the same notebook (`ArenaNote` holds notes on games), a
  games context that opens a lesson on the player's own round, and a business context.

## A library of how arena is played (2026-10-26)

**The bigger product may be the best players' games made searchable and understandable, with a
player's own analysis as one feature of it.** Players want to improve, and to see what better players
do in their exact situation: "five games of Discipline Priest against Rogue Mage around 2,600, which
were won, what they ran, when they traded cooldowns, what happened in the decisive moments". Today
that is scattered across Check-PvP and Drustvar (rankings), Twitch and YouTube (footage), ArenaLogs
(combat data) and Skill Capped (teaching), with nothing joining the question to the game that answers
it. YouTube organises video around creators, Twitch around broadcasters; this organises it around
the competitive situation, and can sit on top of video hosted anywhere.

What MindCollector already has is the hard part: each game's comps, specs, ratings, result, talents,
every cooldown press, and its falls (where health dropped, what caused it, how in sync the control
landed), which become a video's chapters and a library's index. The footage is the evidence; the
analysis adds to it instead of having to carry the whole proposition. "Watch high-rated players play
your exact matchup" is understood at once; "trust an AI's read of your play" asks for more.

How it fits together:
- **Your own games are how the library fills.** A library game needs its combat log, so it can only
  come from a player running the app (no third-party log feeds: rule 12). Nobody installs a desktop app
  to feed someone else's library; they install it for their own reviews, and publishing is one press on
  top. Personal value, then installs, then footage, then the library, then visitors, then installs.
- **Publishing is per game and opt-in.** Nobody has to show every loss or experiment.
- **Hosting is interchangeable.** A game carries a video id and a provider (YouTube first; Cloudflare
  Stream, Bunny or Mux later if the economics fit). Timelines, search and leaderboards never depend on
  where the video lives.
- **Leaderboards and player pages are the way in:** a top Discipline Priest's page leads to their
  published games, and a high-rated player's real games become their public profile, without editing
  or streaming.
- **Decided before the library is public:** how much of each opponent (their talents, cooldown timing,
  rating) shows beside a published game.

**Prove the behaviour before building more.** The experiment is about a hundred properly indexed
games from high-rated players (recruited to run the app with OBS for a week or two), searchable by spec,
comp against comp, rating and result, each with its timeline, put in front of r/worldofpvp. Then
watch what people do, not what they say: do they search their own matchup, watch more than one game,
come back, share links to moments, upload their own? If they do, invest in recording, uploading,
analysis and a larger library. Don't charge for the library early; its value depends on people using it.

## Data and the tools that read it (2026-12-01)

**Players own the game data they record; tools read it.** Every arena game and Auction House scan a
player records is theirs: kept private until they share it, without their name or under it, and theirs
to download or delete. Tools work on what's shared: comparing two players, how a team sets up a kill,
how someone does their burst, how people make gold in Forever. Anyone could build a tool; the data
stays the players'. Chriso sees this relationship, not guides and matchups, as what to advertise.

- **Comparison runs both ways, and the person running a tool picks what's compared.** A 1900 Priest
  reads a Gladiator's games; a Gladiator reads a 1900 Priest's to give feedback. Your own games are only
  useful against something, so every upload is something for someone else. That's the reason to reward
  uploads with credits.
- **A tool never picks its own games.** Each tool is a box: open it, gather the games for each side,
  run it. A set can skew a read (a Priest beside a Feral purges more), so each side shows what it holds
  before the result.
- **Two kinds of tool:** gatherers build a set of games (a comp, a rating band, the same situation as
  mine), readers run on sets (compare two players).
- **Credits:** free on your own games, paid on other players', paid to the players whose games were
  read. Kept inside MindCollector; no blockchain to start.

**How ownership works (decided 2026-12-01).** The point is the matches, not the other players in them.

- **You own what you record.** A player can do whatever they want with the games they record, the
  other five players included: keep them, download them, trade them.
- **A match can have several recordings.** Each combat log sees the match from one seat, so when two
  players record the same match, those are two recordings, not copies, and together they show more.
- **Credits follow the recorder, never the uploader.** The log says whose game client wrote it.
  Bought or copied games are yours to use, but they earn nothing on MindCollector, so reselling a copy
  here gets the reseller nothing. Copies outside MindCollector can't be stopped, and don't need to be:
  what's worth paying for is fresh games, verified games and reads, and a copy is none of those.
- **A read pays per match, split between its recorders.** Nobody pays twice for one game, a later
  recorder takes nothing already earned, and a second recording verifies the game is genuine.
- **New players find their games already here**, recorded by the people they played with and
  against, and earn a share by recording their own.

The first tool, comparing two players of one spec, what its first run taught, and ownership in full:
`docs/tools.md`. Not built yet: joining two uploaders' recordings of the same match into one match.

### Context from outside the games (2026-12-16)

**What Blizzard announced and changed, and what good players and teachers say, kept as dated context.** It sits
beside the three things the site already reads: players' games and Auction House scans, the game's own data, and
what we know (the arena model, the Brain).

Each item is dated and tagged with the classes, spells, items and events it is about, so it lines up with games,
spell changes and prices on one timeline:
- the hotfix beside a herb's price chart;
- the rework beside a spec's games.

It starts with Blizzard's blue posts and patch notes, read every 3–4 days. Later, short notes on how named players
and teachers play a comp follow the sources process.

Context is shown as what was said, by whom and when. It never claims to explain a measurement. Whether an event
moved a price or a result is something to test. Plan, sources and open decisions: `docs/context.md`.

### The same direction, told as a story

Chriso asked for it told the way a narrator would, and kept it (2026-12-01):

> Every night, somewhere, a player sits down and queues for arena. Three against three. And when the
> gates open, something remarkable happens that nobody ever sees: every spell, every cooldown, every
> mistake is written down. The combat log remembers what the player forgets.
>
> For years those records were thrown away.
>
> MindCollector began with a simple idea: keep them. Read a player's own games and show them what
> really happened. But a record on its own is a lonely thing. You can't know whether you're fast or
> slow, careful or reckless, until you have something to hold yourself against.
>
> That's where the story turns.
>
> Each game a player records belongs to them. It stays private until they decide to share it, with
> their name or without it, and they can take it back whenever they like. And when they do share it,
> it becomes something more: a mirror for someone else. A 1900 Priest can watch how a Gladiator spends
> Power Infusion. A Gladiator can look at a 1900 Priest's games and tell them what they're missing.
> The comparison runs both ways, and the player chooses who stands on each side.
>
> Around this data grows a second kind of thing: the tools. Some gather games, some read them. One
> finds every game against a Rogue and Mage. Another lays two Priests side by side. Anyone could build
> one. The tools come and go, but the data stays with the players who made it.
>
> And there's a lesson the very first tool taught us. On the surface, one Priest purged eight times as
> often as the other. A tool that picked its own games would have called that a difference in skill.
> But when we compared only games where both healed beside a Feral, the gap was gone. It was the
> company he kept, not the player. So no tool here picks its own games. The person running it does.
> They open the box, choose the games for each side, and only then press run.
>
> When someone's games help another player, the owner earns credits for it. Your own games are free
> to read. Reading anyone else's costs credits, and those credits go back to the players who shared.
>
> There are questions still unanswered. When you record a game, who owns the other five people in it?
> Those answers will come.
>
> But the direction is clear. A game's history kept by the people who played it, shared on their
> terms, and read by tools built by anyone.
>
> And somewhere tonight, the gates open again.

## The current focus

Getting the spell data confidently correct — accurate cooldowns, charges, talent modifiers, CC durations, and mechanics, presented cleanly. Every `(varies)`, every unresolved `$s1`/`${...}` token, every duplicate spell row, every missing icon is a defect to close, not a limitation to accept. Where a real value genuinely cannot be computed yet, the answer is to get the data — never to ship a placeholder, and never to fabricate a number.

## The future

Undecided. Once the spell data is confidently correct, the project moves on to whatever comes next.

## On the `.md` files

The Markdown files in this repo are reference and history, not gates. Follow the vision; implementation is Claude's domain. Where a note says something "can break," treat it as a warning to check before relying on it — not a rule that stops the work.

Sections in `CLAUDE.md` and elsewhere describing the older learning-platform direction (modules, quizzes, diagnostics, credits, AI content generation, the Next Step / Reflection loop) are kept as a record of how the code got here. They are not the current direction, and the systems they describe are dormant.

## Vision history

1. **Content-first** — the value was the size and quality of an AI-generated question/module bank.
2. **Diagnostics-first** — the value shifted to profiling the player and routing them to content.
3. **Expertise-capture** — the value was capturing how experts think, with content/diagnostics/recommendations as downstream representations.
4. **WoW arena spell data** — a fast, clean, accurate reference for class/spell/talent/mechanics data plus player and match insight, aimed squarely at players pushing for Gladiator.
5. **A coach for one player (2026-10-02)** — the player's own games read against the players they meet, through the spell data, the arena model and the desktop app. Diagnostics return (stage 2), now with evidence from the combat log rather than self-report.
6. **A platform for more than one game (2026-10-17)** — the same coach, game by game: WoW arena open, StarCraft II next, League of Legends shown as coming.
7. **Improvement as a validated feedback loop (2026-10-23)** — the coach is judged by whether its reads are right, change what a player does, and improve results, not by how good its explanations sound. The reasoning behind it becomes Training, a section across every game.
8. **A library of how arena is played (2026-10-26)** — the best players' games made searchable by competitive situation, with their timelines and video; a player's own analysis is how the library fills. To be proved with about a hundred high-rated games before more is built.
9. **Data players own, tools that read it (current, 2026-12-01)** — the library becomes the players' own data, shared on their terms; tools (built by anyone) read the games a person picks, and credits pay the players whose games were read. The first tool compares two players of one spec (`docs/tools.md`).
10. **Skill as habits (2026-12-28)** — how the coach of stage 5 finds what to work on: a general habit, how the spec does it, what the comp asks, read against better players rather than the ones you meet.
