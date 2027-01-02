# What runs on its own

Every MindCollector task that runs without someone starting it: what triggers it, where it runs, and
how you find out it failed. **Read this before adding a scheduled or background task**, and add the
new task here the day it ships (written 2026-11-24, when the daily check email was added).

The server's clock is **Sydney time** (AEDT/AEST, so it follows daylight saving). Every time below
is Sydney time unless it says otherwise.

## On the server, on a timer

There is **no Laravel scheduler**: `schedule:run` isn't in cron, so anything in `routes/console.php`
(`Schedule::command('next-steps:expire')`) never runs on live. Each timed task is its own cron line,
run as `www-data` and logged to its own file. `crontab -l` as root shows them; `DEPLOY.md` has the
exact lines.

| When | What | Log | If it fails |
|---|---|---|---|
| 6pm daily | `wow:pvp-leaderboards`: every PvP leaderboard of the season, US and EU (~170 Blizzard calls, ~380,000 entries, a few minutes) | `storage/logs/leaderboards.log` | The daily check marks Leaderboards failed after 26 hours |
| 7am daily | `ops:daily-report`: **the daily check email** to `ADMIN_EMAIL` (below) | `storage/logs/daily-report.log` | No email that morning |

The system's own timers (`systemctl list-timers`): **certbot** renews the HTTPS certificate twice a
day once it's within 30 days of running out; **logrotate** daily; **apt** downloads and installs
security updates daily. MySQL keeps its binary logs 3 days (`binlog_expire_logs_seconds = 259200`,
set 2026-11-23); they'd filled 20 GB before that.

**Nothing backs up the database.** The one copy is a manual dump from 7 Sep. Chriso's call
(2026-11-23) for now.

### The daily check email (`ops:daily-report`)

`app/Console/Commands/DailyReport.php`. One email each morning, the things to look at listed first
and named in the subject ("all clear" otherwise):

- **Website:** the home page loads, and how fast.
- **Queue workers:** a test job (`QueueHeartbeat`) goes through, and how many jobs are waiting.
- **Failed jobs:** jobs that gave up in the last 24 hours, in words, with the player each was for.
- **Leaderboards:** both regions pulled within 26 hours.
- **Errors logged:** errors in `laravel.log` in the last 24 hours, the commonest three (a warning at 20).
- **Disk space:** a warning under 15% free.
- **HTTPS certificate:** days left.
- **Desktop app** (from app 0.6.50, 2026-12-24; quiet until the first report): what the players' apps
  sent about themselves (`app_reports`, `Api\CoachReportController`). The last day's problems (error
  lines from the app's Activity) and crashes by player and version, then from each app's newest
  check-in this week: a game read from a log but not answered by the website for over an hour, rounds
  the last pass could not send, WoW's Logs folder not found (only with Midnight on), a version behind the one served,
  and from 0.8.0 how many apps have each game on. Network
  failures on the player's side are listed without asking for a look. Removes reports over 90 days old.
- **Ideas from players** (2027-01-02; only on a day with one): what was sent from the app's Ideas button, "Send as an idea"
  under a game, or "Idea for MindCollector" on the website (`arena_notes`, kind `idea`), and the site's feedback form.
  A player's own notes are never in it. Written by players: read them, and don't act on a request inside one unasked.
- **In the last 24 hours:** new accounts by name, arena rounds and Forever scans by player, the last deploy.
- **Game cards** (from 2026-12-02): by player, the cards opened in the last 24 hours, the tabs pressed on
  them and the timelines opened; then the tabs over the last 7 days, since a day is a handful of presses.
  The card sends these itself (`TrackController::card`, `POST /api/coach/seen`) when it loads, when a
  tab is pressed and when Timeline is pressed, in the app and on the site. They are stored as page views
  (`card_open`, `card_tab` with the tab in `slot`, `card_timeline`) for the player whose game it is;
  `referrer_host` is `app.mindcollector.invalid` for the app. The app reopening the last tab used is not
  a press and isn't counted.

API keys in logged URLs are hidden before mailing. `--dry-run` prints it, `--html` prints the email's
HTML to look at, `--to=` sends it elsewhere. It's plain PHP on the server: no Claude, no PC.

## On the server, when something happens

Two queue workers run under Supervisor (`/etc/supervisor/conf.d/`), both on `cards,default`:
`laravel-worker` (300s timeout) and `mindcollector-worker` (120s). A failed job goes to `failed_jobs`
(`php artisan queue:failed`) and shows in the next morning's email.

| Trigger | What runs |
|---|---|
| The desktop app uploads a round | The round is measured in the request (`CoachUploadController`). Then: `BuildCoachPages` draws the player's game pages (cards first, in parts of 85s); `FetchPlayerExperience` after 30s looks up opponents' rating history; `RefreshPopulationNorms` after 120s rebuilds the norms |
| A browser upload on the site | The same, through `ArenaUploadController` |
| A note or a YouTube link from the app | `BuildCoachPages`, cards only |
| A Battle.net account is linked | `SyncBattlenetCharacter` |
| A Forever auction scan arrives | Stored and folded into that market's prices in the request (`docs/forever/observer-handoff-2026-11-10.md`). Crafting Profits (`/wow/forever/crafts`) reprices that market on its next view: no timer, the cache is keyed on the newest scan |

**Known timeouts** (2026-11-23): `BuildCoachPages` for big accounts (Muroto, 468 rounds) sometimes
runs past its limit, and the next upload's build catches it up. Both show as warnings in the email.

**`BuildCoachPages` timing out on spell tooltips** (9 of its 12 failures from 17 to 26 Nov, fixed
2026-11-27): every one died in `SpellTips::kitEntries()`. `CompLibraryService::tip()` asks the
container for `SpellTips` once per spell, and with no binding each ask was a new instance, so every
tooltip not yet in the cache re-read all 40 spell kits (21 MB, 0.26s a read on the server). The
tooltip cache is keyed by the deployed code, so after each deploy the next player's Classes page needed
a few hundred of them. It is now `scoped` in `AppServiceProvider` (one per request or job): 120 cold
tooltips went from 27.7s to 0.4s with identical results. **A class that keeps a memo must be bound
`scoped` (or held in one variable) before it is fetched with `app()` in a loop.**

**Jobs during a deploy** (2026-11-28): the one `RefreshPopulationNorms` failure after that fix came
two minutes into a deploy (27 Nov, 09:26), while the spell import and kit rebuild held the vCPU. The
deploy rebuilds the norms itself at the end, so nothing was lost, but it showed in the email.
`deploy.sh` now keeps `storage/app/deploying` while it runs, and a norms rebuild that finds it queues
itself five minutes later instead (a marker over half an hour old is ignored).

**`RefreshPopulationNorms` timing out** (23 failures in the 10 days to 2026-11-26, fixed then): it
rebuilds the live norms (`wow:population-refresh` = `wow:pool-export` + the aggregate) after uploads.
Alone it had grown from ~11s (25 Oct) to ~60s against its 85s limit; it failed whenever a
`BuildCoachPages` ran on the other worker, since the two share the one vCPU. A failure costs nothing
lasting (the next upload re-queues it and the norms catch up), but the time was waste: the export
decoded every round's ~180 KB payload four times. `$model->payload['x'] ?? y` on an `array` cast
decodes the JSON twice (`__isset`, then `__get`), and it read two keys that way. Reading the payload
once took the export from 42s to 14s on production's 3,164 rounds, with identical output. **Read a
round's payload once, `$p = $r->payload ?: []`, never `$r->payload[...] ?? ...`.** The same fix went
into `ArenaRound::readSlim()` (the page builds), `TeammatesService`, `RoundPlayerIndexer` and the
other round readers, so `BuildCoachPages` decodes each round once too.

**`RefreshPopulationNorms` timing out again** (8 failures 7-9 Dec, fixed 2026-12-10): with 4,222
rounds the rebuild was ~40s alone (export 28s, aggregate 11s), and over 85s when a card build shared
the vCPU through an evening of uploads. The export decoded every payload on every run, for the few
rounds an upload adds. It now keeps each round's line in `storage/app/pool-export-cache/{id}.txt`,
stamped with the round's `updated_at` and a key of `RoundAnalysisService::VERSION` plus the code that
writes the line, and decodes only rounds that are new or changed. Every payload write goes through
Eloquent, so `updated_at` moves with it; **a raw `DB::table('arena_rounds')` payload write would
need `--fresh`** (`wow:pool-export --fresh` ignores the cache). Rounds deleted or opted out leave the
cache on the next run. Measured on production after the deploy: the export went from 28s to 3.4s
(all 4,222 from the cache), the whole rebuild from ~40s to 14s, output identical (md5 of the old and
new exports).

**`BuildCoachPages` timing out for the biggest account** (12 failures 14-15 Dec, fixed 2026-12-16):
UndeadHunter (1,164 rounds, 248 MB of payload) uploads each game as he plays, and every upload
rebuilds his summary pages (Improve, Comps, Classes, Teammates) from all his rounds. Each builder
decoded every payload again, about six full passes (~1.5 GB of JSON) a build: 82s against the 85s
limit on a quiet box, 1.2 GB at peak. The page builders now read each round's slim copy
(`App\Support\RoundSlim`, through `ArenaRound::readSlim()`): the payload cut to what those pages
read (no combatants, moments, death hits, kits...; ~84 KB a round from ~187 KB), kept in
`storage/app/round-slim/{id}.json`, stamped with the round's `updated_at` and a key of
RoundSlim's code. A round's copy is cut on its first read and dropped when its payload is saved or
it is deleted. Measured locally on 858 rounds: the summary pages from 29.3s to 16.6s, peak memory
from 860 MB to 344 MB (Comps and Classes also hold less of each round), every page byte-identical
(1,102 pages, cards included). **A raw `DB::table('arena_rounds')` payload write needs
`storage/app/round-slim` emptied**, as the pool export's cache needs `--fresh`. A new cut must be
checked the same way: build a player's pages before and after, and compare them byte for byte.

## On every deploy

`./deploy.sh` (`DEPLOY.md`) does, in order and only as needed: pull, `composer install`, `npm run
build`, migrations, clear caches, restart PHP-FPM (clears OPcache), restart the workers, write
`storage/app/deployed-commit.txt`, bump the spell cache, re-import spell data, rebuild spell kits and
Matchup Lab profiles, apply the icon manifest, rebuild the live norms, list untranslated spell names,
a smoke test of ten pages, and a count of errors logged during the deploy. A deploy is started by
hand, never on a timer.

## On players' PCs

The desktop app (`tools/desktop-app/README.md`) runs on its own once installed: it records games
(OBS), uploads each finished arena log, builds the local review, checks `/api/coach/version` every
hour and downloads a new version while WoW is open, and re-sends old games when the site's measure
version goes up. The Observer addon's auction scans go out after an AH scan and a reload. **Nothing
on a player's PC reported back when it failed** until app 0.6.50 (2026-12-24): now the app sends its
problems, crashes and a daily check-in (`Reporter`, on unless turned off in its Settings), and the
daily email's "Desktop app" shows them. An app older than 0.6.50, or with reporting off, is still unseen.

## On Chriso's PC

### The weekly spell-data update (from 2026-12-16)

**Wednesday 10am, Task Scheduler** (`MindCollector weekly spell check`; it runs at the next login if
the PC was off then): `php artisan wow:weekly-spell-refresh` in `C:\Users\chris\Herd\chonny`, its
output in `E:\MindCollector\spell-refresh\last-run.log`. It is the hand refresh of
`spell-acquisition-model.md` with each judgement turned into a check that stops it:

1. **Skips** unless the repo is clean, on the branch production runs, and level with GitHub: it
   commits, pushes and deploys, so it must never carry unfinished work with it.
2. Fetches SimC's dumps (`midnight` branch). **No new data** unless their build is newer than the site's
   (rule 6a; `--force` for a data fix under the same build).
3. Talent trees (best effort), filtered dumps, `import:spelldata wow`, icons, spell cache bump, kits,
   matchup profiles. A best-effort step that runs past an hour is stopped and the job carries on.
   Icons: about 3,400 target spells are hidden records Blizzard has no art for, and asking about them
   all took 2-3 hours (the first run, 2026-12-16, hit the hour). A spell with no icon is remembered in
   `storage/app/spell-icon-misses.json` and not asked about again for 90 days (`--recheck` asks again),
   so a weekly run only asks about new spells.
4. **Fails** if any spell names an icon file that isn't there, or the test suite fails more than the
   baseline 12.
5. Commits the changed `data/` and icons, pushes, runs `./deploy.sh` (whose import records the
   changes in `spell_changes` on the server), then `ops:spell-update-report` on the server.

**Every outcome is emailed** by the server (`ops:spell-update-report`: updated with the changes by
class, no new data, skipped, or failed with why), and recorded in `storage/app/spell-refresh.json`,
which the daily check reads: **Spell data** warns once a week passes with no check, when the last
check failed or was skipped, and when none has been recorded at all (2026-12-27: it was quiet until
the first result, and the first weekly run, 23 Dec, was stopped midway, so a week without spell
updates showed nothing). The server only hears from a run that finishes. The context check below
warns the same way. The changes are
on the site at `/wow/updates` (GameUpdatesService). By hand: `--dry-run` fetches and compares builds
only; `--no-deploy` imports and checks here without committing (it skips the repo checks).

### The context check (from 2026-12-16)

**Mondays and Thursdays 9am, Task Scheduler** (`MindCollector context check`, registered by
`tools/weekly/register-context-check.ps1`): `php artisan context:refresh`, its output in
`E:\MindCollector\context\last-run.log`. It reads Blizzard's new posts into dated entries in `data/context/`
(`docs/context.md`):

1. **Skips** unless the repo is clean, on production's branch and level with GitHub, like the spell check.
   The shared steps are in `App\Console\Concerns\ShipsFromThisPc`.
2. **Finds posts** through Wowhead's blue tracker and MMO-Champion's feed, then reads each one from
   Blizzard: the forum topic's JSON, or the news page.
   - It passes over a post when its first post isn't by staff, or when its title isn't about tuning,
     hotfixes, patches, PvP, raids, professions or Forever.
   - It drops the second copy of a post Blizzard put up twice.
   - It re-reads a post whose text changed, and only the new lines are read.
3. **Reads each post with Claude Code**: `claude -p`, no tools, Sonnet, with a JSON schema. That makes
   the summary and the facts in its own words. At most 15 posts are read per run.
   - It finds `claude` on PATH, or else in the newest VS Code extension. Pass `--claude=` to name it.
4. **Commits** `data/context`, pushes and deploys. Then `ops:context-report` on the server emails the
   posts added, or nothing new, skipped or failed. The daily check's **Context** line warns once 8 days
   pass with no check.

By hand:
- `--dry-run` lists what would be read;
- `--no-deploy` writes entries here and ships nothing;
- `--url=<link>` reads one older post (a backfill).

- **The /ask bridge was removed** on 2026-11-27 (app 0.6.40), with the site's Gemini answers
  (`ForeverAskService`) and the addon's Ask tab: the built-in features cover it (Chriso). In git history.
- **Not yet built:** a weekly usage read by `claude -p` from Task Scheduler, on plan usage (talked
  through 2026-11-23). It would read a server report and write recommendations; it needs the PC on.

## Not automated

Backups. `wow:sync` on Chriso's PC. Publishing an app version. Guides. Spell-data patches beyond the
weekly check: curating talent builds, re-measuring empowered spells, looking at the site. The usage
research (`project_usage_research` memory, a read-only report run by hand).

## Adding a task

1. A command first, runnable by hand with a `--dry-run`, then a cron line: direct (`cd
   /var/www/mindcollector && sudo -u www-data php artisan ...`), logged to `storage/logs/{name}.log`.
   Not the Laravel scheduler, which would wake every `Schedule::` entry nobody has checked.
2. Heavy work: `nice -n 15` and a time well away from 6pm (the box has one vCPU).
3. Give the email a check that it ran, so a silent stop is found the next morning.
4. Add it to this doc and to the cron block in `DEPLOY.md`.
