# MindCollector desktop app

The downloadable version of the desktop app: it needs no copy of this project, no PHP and no
database. Built 2026-10-08 for a two-player test (Chriso and Cbags) of the app as a shipped
product talking to the live site. The developer's PowerShell app (`tools/log-manager`) stays as it
is, for the archive and the research tools.

## What it does

1. **Connects with the player's key.** The player makes the key on mindcollector.com under Your
   games > Upload (`/wow/coach`) and pastes it into Settings. The app checks it with the site
   before saving it, and stores it encrypted for that Windows user.
2. **Watches WoW's Logs folder** and finds finished arena rounds. It uses the same rule as the
   site's browser upload: a round runs from `ARENA_MATCH_START` to `ARENA_MATCH_END` or to the next
   start. A round still being written is left alone, and each log is read on from where the last
   read stopped. (`RoundScanner`)
3. **Sends each finished round's log text** to `POST /api/coach/round`, compressed, in 768 KB
   parts when larger. The **server** measures every round itself (`CoachUploadController` â†’
   `ingestRound()`), the same code `wow:sync` runs; the app never sends a measurement. After a
   batch, and only between shuffle lobbies, it calls `POST /api/coach/done`, which assembles the
   lobbies and builds the player's pages in the background. (`Syncer`, `ApiClient`)
4. **Shows the player's pages** (Games, Improve, Comps, Classes) from `GET /api/coach/index` and
   `GET /api/coach/page/{file}`, in WebView2. Unchanged pages are not downloaded again (ETag), and
   the last copy shows when offline. (`MainForm`)
5. **Installs the arena-log addon** (`AddonInstaller`, at start and from Settings). The addon is
   built into the app from `tools/wow-addon/MindCollectorArenaLog`, and goes into
   `_retail_\Interface\AddOns`, beside the Logs folder. It never overwrites a copy it did not put
   there (no `.installed-by-mindcollector` marker) unless the player clicks *Install the addon*.
   A fix to the addon reaches every player with the next app version.
6. **Moves each log out of WoW's folder** once all of it is sent and WoW has let go of it: it copies,
   checks the size, then deletes. Moved logs are kept. When the site's measure version goes up, the
   app sends every kept log again so old games are measured with the new code.

7. **Records each arena game with OBS** (0.5.6, 2026-10-25, off until turned on in Settings). See
   "Recording" below.

8. **This game, notes and marks** (0.5.7, 2026-10-25, from the developer app). See "This game"
   below.
9. **A character picker** over the Games list, once the games hold two characters (remembered).

Not in this version: linking one game logged by two players.

## This game, notes and marks (0.5.7, 2026-10-25)

What the developer app (`tools/log-manager`) had beside its matches, brought here so it could be
retired:

- **"This game"** (first in the navigation, with a gold dot while you are in an arena): the arena,
  the bracket and round, a clock from the gates, and both teams in class colours with each player's
  Gladiator seasons and best 3v3. `LiveGame` reads the log as the Recorder follows it (once a
  second, whether or not recording is on); the experience comes from the website
  (`POST /api/coach/players`, known players at once, the rest looked up and asked again 15s later).
  The enemy team appears as the gates open: until then the log holds only your own team, and WoW
  often writes the prep only at the gates. Checked on the 25 Oct 11:41 shuffle with
  `--check-live`: every round's two teams and specs match the arena frames in that game's video.
- **Notes:** the box on "This game" writes to the round being played (a prep-room note joins the
  round that follows), and a box under every game's card writes to that game. Either can keep a
  note "for next game". **Ctrl+Shift+M** from inside WoW marks the moment with a sound; click the
  mark on "This game" afterwards to write what happened (Settings has no switch: `MarkHotkey` in
  settings.json turns it off). The tray menu has "Mark this moment" too.
- **Ideas (0.10.0, 2027-01-02).** Two kinds of note: the player's own, on the card, and an idea for MindCollector,
  which goes on no card and is listed in our morning check email (`docs/automation.md`). "Send as an idea" is beside
  the note buttons, and **Ideas** at the bottom of the window (and in the tray menu) opens `IdeaForm` from any game's
  side. Kind `idea`, sent and kept like any other note; the website refuses the kind before the 2027-01-02 deploy, so
  deploy the site first.
- **Where notes go:** `POST /api/coach/note` (CoachAppController) into `arena_notes`. A note during
  a game has no game yet, so it carries its time (and round) and the website files it by time when
  the cards are built, the rule the developer app's notes.json used (GameCardService::attachNotes).
  Notes are kept in settings.json until the website answers "stored" (a PHP error page arrives as
  200 OK and must not count), so none is lost offline or before the website has the endpoint. The
  app's own id makes a retry or a written-up mark update in place. The developer app's notes.json
  is brought over once.

## Developer mode (2026-10-25): the local archive without the developer app

On the developer's PC this app does the developer app's other job: after each lobby is sent, it
reads the logs into this project's local archive and database with the same two commands the
developer app ran (`wow:ingest-combatlog "<log>"`, then `wow:sync --skip-ingest`), then rebuilds the
Watch pages when the app records. The research tools, `wow:population` and the Watch page read what
these write. It is set in settings.json only, never in Settings, because a player has no copy of
the project:

```json
"LocalSyncDir": "C:\\Users\\chris\\Herd\\chonny",
"LocalSyncUser": 2,
"LocalSyncSince": "2026-10-25T13:40:00"
```

- `php` must be on the PATH (Herd puts it there) and Herd's MySQL running; a failed run is logged
  and tried again after the next game or when WoW closes.
- A log is moved out of WoW's folder only once the local archive has read it, so "Move logs" can be
  on (Chriso's PC: to `D:\MindCollector\wow-logs`, where the developer app put them).
- `WARNING:` lines from the ingest (a new patch or log version) come up as a tray balloon, as they
  did in the developer app.
- Logs last written before `LocalSyncSince` are left alone: the developer app had read them.
- **`wow:sync` is given `--user=LocalSyncUser` (0.6.33).** Before, it guessed the user, and two throwaway
  accounts from checking 0.6.0 on 26 Oct ("Sync test 0.6.0", an `@example.org` address the guess doesn't
  skip) made it refuse: every local build failed from 28 Oct to 22 Nov ("building reviews failed. 23
  kozey.lilla@example.com", the last line of its list of users). The logs were still read into the archive.
- **Trap (2026-10-25):** "Move logs to" is also read for logs to send, so pointing it at a folder of
  logs another app already sent sends them all again (it did: about 95 rounds re-measured on the
  one-core server before it was stopped). Mark such logs as sent first: a `Files` entry per log with
  `Offset` and `LocalOffset` at its length.

## Recording (0.5.6, 2026-10-25)

The app drives the player's own OBS; it does not record anything itself (docs/vision-experiment.md:
"do not build a recorder"). OBS has a remote control built in since 28, obs-websocket 5 on
127.0.0.1:4455, and the app talks to it with no library (`ObsClient`).

- **Setting it up:** Settings > Set up OBS. It reads OBS's port and password from OBS's own
  settings file (`%APPDATA%\obs-studio\plugin_config\obs-websocket\config.json`), so nothing is typed
  or kept here; turns the server on in that file if it is off and OBS is closed (an open OBS writes
  its own copy back on exit, so then it says where to turn it on); opens OBS in the tray; connects;
  and checks the recording format, since WebView2 plays MP4 but not MKV. (`ObsSetup`)
- **When:** `GameTrigger` decides, `Recorder` reads the newest log once a second. It starts when you
  zone into an arena, so the prep is in the video: a new log appearing (the addon turns logging on as
  you zone in) or a `ZONE_CHANGE` naming an arena's instance id, for a log left on all session.
  `ARENA_MATCH_START`, written as the gates open about a minute later, starts it too if nothing did,
  and marks each round. It stops 8s after `ARENA_MATCH_END` (one per shuffle lobby, so a shuffle is
  one video), or when WoW closes, after 90 minutes, or for a game that never wrote its END, at the
  next game's START or after 20 minutes with nothing written. A video with no game in it after 4
  minutes is deleted. OBS is opened if it is closed.
- **Safe Mode (0.6.8, 2026-11-03).** OBS 32 offers Safe Mode after a session that did not exit
  cleanly, despite `--disable-shutdown-check`: it finds the crash from a `run_` file left in
  `%APPDATA%\obs-studio\.sentinel`. Safe Mode loads no third-party plugins, so no WebSocket server,
  and on 3 Nov a whole evening went unrecorded behind "OBS is not answering ... Enable WebSocket
  server", which was on. The app now clears those files before it opens OBS (OBS is closed then, so
  every one is stale), and when OBS is open but silent it reads OBS's newest log for "Safe Mode
  enabled" and says so. Checked with `--obs-test` against the Safe Mode OBS of that evening.
- **The Recording light (0.6.8, 2026-11-03)**, beside Activity in the bottom bar: red and lit while a
  game records, a green dot when the next one will, amber "Not recording" when something will stop
  it (the reason in its tooltip and on a click), grey when recording is off (a click opens
  Settings). It checks every 5 seconds without connecting to OBS (`ObsSetup.Problem`: installed,
  server on, and when OBS is open, something listening on its port), so a problem shows before the
  first game rather than in Activity after each one. `--check-record-light` writes what it would say
  now and draws the four states off-screen; at the 900px minimum window the bar's right side has
  494px and needs 476px.
- **WoW writes its log in bursts**, so the file goes quiet mid-game: on 25 Oct round 6 ran 3.5
  minutes with nothing reaching the disk, and a "3 minutes quiet" stop cut that video 35s short.
  Quiet is now a sign only before a game. The same buffering held the zone-in back until round 1's
  START, so the prep is recorded only when the arena opens a new log (the first arena of a WoW
  session); later arenas in that session start at their gates, about 0.4s after the START line.
- **OBS is left as found.** Its folder is pointed at the videos folder only while a recording starts
  and put straight back; a recording the player started is never touched; only the app's own videos
  are ever deleted (Settings: "Keep up to (GB)", 100 by default, oldest first).
- **Each video has a timing file** beside it, `<video>.mindcollector.json`: the wall-clock time of the
  first frame (OBS's RecordStateChanged STARTED event) and each round's `ARENA_MATCH_START`, both on
  this PC's clock, which is the combat log's clock too. RoundAnalysisService's clock is zero at the
  START line, so round n is (its START minus the first frame) seconds into the video, to the
  millisecond. `php artisan wow:watch-page --user=N --videos=FOLDER` reads it, opens the video by
  itself and places every round with no lining up by hand.

**Checked 2026-10-25:**
- `--check-recorder` over the 19 Oct log (two shuffles, 28 3v3s, logging on all session) and the
  25 Oct shuffle (its own log): 31 videos, all 40 STARTs placed, about 53s of prep before every 3v3
  and 59s before each shuffle (the replay reads line times, so it cannot show the buffering below).
  The one 3v3 with no END runs 24 minutes, to the 20-minute rule: a long video, but a whole one.
- `--obs-test 6` against OBS 32.2.2 (obs-websocket 5.7.4) on Chriso's PC: the server turned on, OBS
  opened in the tray, a 6s MP4 written into the videos folder, and OBS's own folder (`D:/`) put back.
  The timing file's first frame was 11:21:31.280; OBS's own log says "Recording Start" at
  11:21:31.289. A cold OBS took about 6s from the request to the first frame, well inside the prep.
- A page opened from disk (as the Watch page is) loads the video by its `file:///` address in Edge.
- **The first real game (25 Oct, 11:41 shuffle):** recorded from 0.4s after round 1's START, all six
  rounds in the timing file, 851.8s of video against 852.1s between the file's start and stop.
  Frames pulled at the page's computed positions: 2-4s before round 1's measured death the teammate
  is alive and 2.5s after it "Round Lost / Phergo has died" is on screen; round 4, eight minutes
  later, the same 2.5s to "Round Won" with the warrior skulled. The same lag in both means no drift.
  That game is also where the buffering above was found (it stopped on the old quiet rule).

## WoW Forever: PvP fights from the replay buffer (2026-11-06)

Forever (Blizzard's level-60 game, launched 2026-11-04) has no arenas, so nothing above fires there.
Settings > "Save each PvP fight in WoW Forever" (`RecordForever`) saves each fight against a player
instead, with `ForeverRecorder`. Forever installs beside retail (`World of Warcraft\_forever_`, its exe
also `Wow.exe`), and its log is the retail format (COMBAT_LOG_VERSION 22, your own lines 0x511).

**What was measured first (2026-11-06, Forever 1.60.1.70790, a probe addon and a file watcher on Chriso's PC):**
- An addon can call `LoggingCombat(true)` at `PLAYER_REGEN_DISABLED` (lockdown is not on yet). A
  `/reload` turns logging off.
- **WoW writes a fight to the file only when combat ends**, 0.3-0.5s after, for all seven writes
  watched; nothing during a fight. Turning logging off and on keeps the same file (a new
  COMBAT_LOG_VERSION header, no new file). So unlike arenas, nothing on disk says a fight has begun,
  and the app cannot start OBS at the first hit.

**So it uses OBS's replay buffer**, which keeps the last `ForeverBufferSeconds` (600) of video in memory
and writes nothing until asked, then **cuts the clip to the fight** (`ClipCutter`): `ForeverLeadSeconds`
(60) before the first hit to `ForeverTailSeconds` (8) after the last. Chriso asked for "1 min before,
then until the fight is over"; holding ten minutes and cutting afterwards is how, since nothing says a
fight has begun until it ends. Both are sliders in Settings since 2026-11-09 (before 0-120s, after
0-60s): Chriso found a minute before was usually about 40s of nothing. The cut is Windows' own transcoder (Windows.Media.Transcoding, hence
the Windows 10 target for every build since 0.6.9): frame-exact, at the source's measured bitrate, on
the graphics card, about 11s for a 90s clip. The full clip and its timing file are written first and
replaced only when the cut works. **`TrimStopTime` is where in the source to stop, not how much to take
off the end**, whatever Microsoft's page says. The first test (`--replay-test 90`, 90s cut to 70.07s)
passed only because it cut nothing off the end, and a stop of 0 means "to the end". The first real
fight then failed (16:05, a 600s clip: a stop of 7s before a start of 519s throws a
NullReferenceException from `PrepareFileTranscodeAsync`), and so did 5s/5s, which gave a 0.02s clip.
Measured with `--cut SOURCE TARGET FROM_START FROM_END` (writes `cut.txt`): start 100 and stop 130 on
a 179s clip gave 30.00s; the fixed cut of that 600s fight gave 74.03s (74.02s expected), 733 MB to
90 MB, at the same 1.22 MB/s, in 16s.
**Then it would not play in the window** ("error 3: PIPELINE_ERROR_DECODE: Failed to send audio packet
for decoding", timestamp 0). Given the source's own audio profile, Windows copies the audio across
without encoding it and starts the copy partway through an AAC frame: the first packet was 379 bytes
lasting 640 samples and starting `1d 0a`, where every whole frame starts `21`. Edge's decoder refuses
it and gives up on the whole video (headless Edge, muted, played it fine, which hid it). So the cut
gives a fresh AAC profile (the source's rate and channels, 192 kbps) and the audio is encoded again:
first packet 1024 samples, starting `21 7b`, and the clip plays in the window.

**The games that are on (0.8.0, 2026-12-31; `Games.cs`, `docs/app-games.md`).** Each game is one record: its
name, badge, pages and start page. `AppSettings.Games` lists the ids that are on; a new player picks them
on the first page (`Games.PickPage`), a player from before 0.8.0 keeps Midnight, plus Forever if they used it
or have it (`Games.Before`), and Settings > Games changes them. Off means its pages, folder watching, addons
and OBS stop; nothing is deleted. Anything that works for one game asks `_settings.Plays(id)` first. The list
is replaced whole, never changed in place, because the recorders read it from their own threads. A page's
name belongs to one game. StarCraft II (0.9.0, `Replays.cs`) is the website's `/sc2/app` with the replays
handed to it here; docs/app-games.md has the messages. The switch under the wordmark shows the games that are on, and hides with one.

**Retail (now called Midnight) or Forever (2026-11-06).** A switch under the wordmark picks the side; each has its own pages
(`Games.All`), and the side follows the open page, so opening "This game"
from the tray brings retail back. Forever has **Fights** (its clips, newest first, "Kill", "Died" or
"Trade" as the badge; since 0.6.16 one row per battleground game or stretch in one zone, kills-deaths as
its badge, opening that game's fights in order: `ForeverPages.Groups`, by the zone and when the log said
you entered it, or for older clips the same zone no more than 10 minutes apart. Chriso's first Arathi
Basin made 21 clips; `--fight-groups DIR` prints the grouping. Since 0.6.19 each game is a folder on
disk too, "Forever 2026-11-13 00-34 Arathi Basin", so deleting a game is deleting its folder: a new
clip goes in the last clip's folder when it's the same game, loose clips from before are moved in at
start (`FileIntoFolders`, `--file-forever DIR` on a test copy), a video's Name is its path inside the
videos folder, and a FileSystemWatcher redraws the list when files or folders go) and **Opponents** (everyone in them, your kills of them and your deaths, a page
of their fights: `ForeverPages`), and an overview of what it is watching when nothing is open. Its
clips no longer show under retail's Videos. Sync hides on the Forever side, which sends nothing to the
website yet. The side open last is kept (`Section` in settings.json).
- **The addon** (`tools/wow-addon/MindCollectorForeverLog`, installed into `_forever_\Interface\AddOns`
  when the setting is on) keeps logging on out in the world. About 3 MB an hour of questing. In a
  city or inn and out of combat it turns logging off (0.6.15, after big frame drops in a crowded
  Orgrimmar, where WoW's main thread was at 97% of a core): every line the app uses puts you in
  combat, which turns it on at once; it goes off again 10s after combat, once WoW has written the fight.
- **A fight** (`FightFinder`) is lines between you (or your pet) and a hostile player-controlled unit
  (flags 0x40 and 0x100), no more than 15s apart, and at least 3 lines or a death. Mobs are NPC-controlled
  and never count. It is saved 15s after its last line: `SaveReplayBuffer`, the clip moved into the
  videos folder as `Forever <first hit>.mp4`, with a timing file whose first frame is (the moment the
  save was asked) less (the clip's length, read from the MP4's `mvhd`). Its one "round" is the fight's
  first line, so the Videos tab has a **Fight starts** button. A fight longer than about nine minutes
  loses its start, and the timing file says `startCutOff`.
- **The buffer** starts when Forever is running and stops when it closes, if the app started it. A
  closed OBS gets the buffer turned on in its profile (`basic.ini`, both output modes: `RecRB`,
  `RecRBTime` 600, `RecRBSize` 4096 MB: up to ~2.4 GB of memory at 32 Mbps) before the app opens it. An open OBS without one is told to
  restart, since OBS builds its replay buffer only as it starts. These stay set in the player's
  profile. A buffer the player started is used and left running.
- **Size:** Chriso's OBS records at 13-32 Mbps, so a cut clip of a 20s duel (about 90s) is 0.15-0.35 GB;
  the same "Keep up to (GB)" limit removes the oldest, arena videos and clips together.

- **The logs** (`ForeverLogKeeper`, 0.6.35, 2026-11-24): when Forever closes (and at start, if it
  is closed), each game folder whose clips' timing files name a log gets that game's lines under the
  log's own name, so the clip and its lines sit together and go when the folder is deleted. A
  battleground runs from entering to leaving it; a world fight from 15 min before the first fight
  to 5 min after the last, or leaving the zone. Then every finished log is moved to
  `forever-logs` beside the retail logs' folder (copy, check the size, delete; oldest first, stopping at
  the first that fails, since the recorder follows the newest). The size limit removes a folder's lines
  with its last clip; the whole log stays in `forever-logs`. `MoveForeverLogs` in settings.json turns it
  off. First run on Chriso's PC: 40 logs, 594 MB, off C: in 1.5s, and 16 game folders given 0.15-12.5 MB
  each. `--keep-forever-logs LOGS VIDEOS ARCHIVE` runs it on test copies.

Checks: `--check-forever LOG` lists the fights a log would give; `--replay-test [SECONDS]` runs the
buffer and saves and cuts one clip as a fight would be; `--cut` runs the cutter alone on a file and
prints what Windows reads of it; `--replay-stop` stops a buffer a killed app left. `RunningRetail()` now skips `_forever_`: before, a player
with no retail folder found would have had Forever's logs taken as the arena logs.

**The first real fight (2026-11-06, a duel in Durotar):** a duel opponent carries 0x10548 (hostile,
player-controlled), so duels count with nothing special. 24 lines from 14:01:48.939 to 14:02:09.769,
saved at 14:02:25.7 (OBS's log: "Wrote replay buffer" 14:02:26.452), a 179.45s clip with the duel at
2:22.7-2:43.5. `--replay-test` before it: the clip's computed first frame 13:57:16.601 against OBS's
"Replay Buffer Start" at 13:57:16.639. Questing beside it (275 lines with mobs, 0x0a48) made no fight.

**The whole chain on a real fight (2026-11-08, world PvP in Stonetalon Mountains):** 14 lines from
00:04:39.176 to 00:04:53.751, a kill. Saved at 00:05:58 (596s, 807 MB), cut to 82.58s in 28s (82.58s
expected; 112 MB), the clip running 00:03:39.176 to 00:05:01.757, so exactly 60s before the first
hit to 8s after the last, and its audio starts on whole AAC frames. The published single-file
Release exe cuts the same way (179.45s less 30s and 20s gave 129.45s), so the Windows 10 target
works in the one file that ships. A cut the app is closed in the middle of leaves
`Forever â€¦.mp4.cutting`; the next start deletes it.

**NVIDIA Instant Replay was tried and dropped (2026-11-07).** NVIDIA gives another program no way
to ask for a save, so the app could only press Alt+F10 and wait for a file. The keys did work (NVIDIA
logs them as hotkey 0, then `IR_SAVE`, and the clip is the last N seconds up to the press). But the
app can't turn Instant Replay on or see whether it is recording, and NVIDIA records nothing when its
overlay started after the game. On Chriso's PC, Forever had to be restarted before a save worked. Any
press could come to nothing without a word, so OBS, which the app drives and which reports each save,
is the only capturer.

**The app's own OBS scene: a Game Capture of WoW (2026-11-08, `ObsSetup.UseWowSceneAsync`).** Before
this, recordings were whatever OBS showed; on Chriso's PC that was a Display Capture of the whole
165 Hz game screen. Measured that day with Windows' own DXGI trace (`logman` + `tracerpt`, Present
events per process; PresentMon needs admin), Forever at the login screen at 60 fps, twice each:

| OBS showing | DWM composites WoW's frames | WoW frame time (sd) | OBS GPU |
|---|---|---|---|
| Display Capture of the screen | yes, 303 of 303 in 5 s | 16.67 ms (0.30) | 2.5â€“4.3% |
| Game Capture of WoW | no, 0 | 16.68 ms (0.31) | 1.9% |
| nothing | no, 0 | 16.67 ms (0.28) | 1.7% |

Neither capture slows the game or makes its pacing uneven; a Display Capture makes Windows put every
frame through the compositor (a refresh of delay) and records whatever else is on that screen. So
while the app records (an arena game, or Forever's replay buffer) it switches OBS to the scene
`MindCollector: WoW` (made once: Game Capture of Wow.exe, limited to OBS's frame rate, no cursor,
fitted to the canvas) and back to the player's scene when it stops. Only when the player's scene is
nothing but screen or window captures (or empty): a webcam, overlay, its own audio or a game capture
of its own means it is theirs and is recorded as it is. Never while OBS streams. Settings has the
switch (`ObsGameCapture`, on). `--obs-scene-test [SECONDS]` switches, holds and switches back
(obs-scene-test.txt); checked on OBS 33.0.1 with the hook taking Forever's D3D12 frames and the
player's scene put back. The scene owed back is kept in settings.json (`ObsSceneToRestore`) until
it is put back, since 0.6.10: on 2026-11-08 the app closed with Windows while its scene showed, and
the next start found its own scene up and no longer knew the player's. Now that start reads it from
the file, and the next stop puts it back.

**WoW in the background is the game's own cap, not the recording.** "Choppy while I was in Visual
Studio" (Chriso, 2026-11-08): WoW measured 30.0 fps with another window focused and 60 with WoW
focused (login screen, twice; Windows often refuses to move focus by script, so check the foreground
window before believing such a test). 30 fps on 165 Hz holds frames 5 and 6 refreshes in turn, and
the recording gets each frame twice. The fix is WoW's System > Graphics "Max Background FPS".

Not yet: a battleground as one video (a fight longer than about nine minutes loses its start), and
moving or deleting old Forever logs, which stay in `_forever_\Logs`.

**A fight goes on through its breaks (0.6.47, 2026-12-14, `FightFinder`).** Cbags showed Chriso world
fights he had to find in pieces: "in the world fight sequences last a long time and have little breaks in
between ... if someone is pollied or blinded and sapped it still counts". Two causes, both measured:
- **WoW writes the rest of a fight late.** It writes on leaving combat, so a moment out of combat (a Sap,
  a Vanish) writes the first part and the rest comes with the next combat's end; your own death came 1-5
  minutes after it happened. The app saved 15s after the last line it could see, so of Chriso's 196 November
  clips 83 began under 15s after the one before (73 against the same player), 43 of them a "you died" clip
  of one or two lines (activity log against the timing files). Now the last fight saved stays open: more
  of it, by the lines' own times, takes it up again, and when it is due **its clip is made longer**: OBS's
  new save (which still holds the start) is cut to the whole fight and takes the old clip's place and name,
  keeping its name and star (`MakeLonger`, `LongerAsync`). Cuts run one after another in order (`Queue`),
  so a first cut finishing late never overwrites the longer clip. When the start is no longer in the
  buffer, the clip was trimmed or deleted, or the file is in use, the rest is saved as the next clip
  instead, with only its own deaths (`Fight.KeepOnlyContinuation`).
- **The 15s rule split real fights.** Now a fight also goes on while a crowd control between the sides is
  on (Sap, Polymorph, Blind, Fear, traps, stuns: `FightFinder.CrowdControl`, at most 60s after it was put
  on), for up to 45s when it's someone already in the fight, and, on map 0 or 1 only (the open world, the
  first number of ZONE_CHANGE), with your party's lines counted too. Party lines in a battleground made one
  16-minute "fight" of a whole game, so they stay out there. A fight is due 45s after its last line with
  no crowd control on (was 15s), so a clip shows about a minute after the fight.
- **Measured** with `--check-forever FOLDER` (now every log in a folder, with totals) on Chriso's 65 logs:
  118 fights where the old rule gave 158; a three-minute duel with a rogue backstabbing every 12-25s
  (1 Dec, Tanaris, 8 clips at the time) is one fight; two deaths written after a later line joined their
  fights. `--replay-test SECONDS --longer SECONDS` runs a save and then a longer save of the same fight
  through OBS.

**Which fight is which (0.6.47).** A game's page numbers its fights in order; a clip's page says "Warsong
Gulch · fight 21 of 41" and has ← Fight 20, All 41 fights and Fight 22 → (`FightPlace`,
`mc-app://fightgame/`). `--forever-pages VIDEOS OUT` writes the biggest game's page and two clip pages as
HTML to look at.

**Fight lines to the website (0.6.47, `ForeverFightShare`).** Each saved game's log piece goes to
`POST /api/forever/fights` when `ForeverLogKeeper` runs, for measuring the fight rules on everyone's play:
`docs/forever/fight-logs.md`. On unless turned off in Settings; refused for players who turned sharing off
on Your games. `--send-forever-fights` runs it once (checked against a local site: two real pieces, 2 and
4 parts, stored byte for byte; a second run sends nothing; an opted-out player is told why).

**The Videos tab (2026-10-25, `VideoLibrary`):** every video in the videos folder, newest first, named
after its game when its round 1 matches a game on the website (the index's `playedAt` is that START
cut to the second). It plays in the window: WebView2 serves the folder under a made-up host
(`SetVirtualHostNameToFolderMapping`), so nothing is copied and no file:/// address is needed. A
button per round jumps to its start, from the timing file. A game with a video shows â–¶ in the Games
list and a "Watch the video" button on its card; the video page links back to the game.

Not yet: the Watch page (the timeline under the video) inside this app's window (its pages come from the website, and a local video
needs a local page), and the prep for later arenas of a session.

**Pages from a made-up address, not NavigateToString (0.6.33, 2026-11-22, `PageHost`).** Chriso's two
shuffles of 21 Nov played with no timeline, and an uploaded 3v3's timeline showed YouTube's "error 153".
Two faults of NavigateToString, which drew every page:
- **It refuses a page over 2 MB once URL-encoded** ("Value does not fall within the expected range",
  thrown at once). Quotes, brackets and spaces cost three bytes each, so the limit falls between 1.2 and
  1.6 MB of shuffle timeline. The 16:48 shuffle's page (1.57 MB) was refused and the app fell back to the
  plain player; six of the nine shuffle videos then on disk are 1.05-1.66 MB. The 1.18 MB 18:31 page
  loaded: its players were only missing at 0:00 (below).
- **A page from a string has no address**, so YouTube's embed got no Referer and answered error 153. The
  card's "Watch the timeline" (`watch-<lobby>.html`, built on the website without the recording) plays
  YouTube for an uploaded game, so every uploaded game failed in the window. It played on the website.

Now every page is answered from memory at `https://app.mindcollector.invalid/page/N`
(WebResourceRequested), with no size limit, and that address is the Referer. "Watch the timeline" for a
game with a recording on this PC opens the recording instead of YouTube's copy. Checked with
`--check-pages` on the pages the app is sent: the 16:48 shuffle refused before, loaded after with its
17:38 video and 62 ability buttons; the YouTube page "Video player configuration error, Error 153"
before, the 412s video ready after.

**A round's players from 0:00 (website, watch.blade.php).** The frames draw a round from 60s before
its start, so a recording with a long prep (the 18:31 shuffle: round 1 at 72s) showed an empty players
column until 0:12. Before round 1's minute, round 1's players show.

**The buffer's state is watched, not assumed (0.6.23, 2026-11-14).** Before, `_bufferOn` was set once
when the app started the buffer and cleared only when the app stopped it. OBS closed, crashed, or the
player pressing Stop Replay Buffer in OBS's window left the app believing it ran: the next fight's save
said "not running" and left it so, and nothing was saved again until the app restarted. Now
obs-websocket's `ReplayBufferStateChanged` clears it, every tick checks the connection is still open,
and the next tick opens OBS and starts the buffer again. Two smaller ones from the same pass: the clip's
length is read again a few times when the MP4 header isn't there the instant OBS says "saved" (without
it the clip's start was guessed from the buffer setting and the clip was never cut), and the Logs folder
is listed every fifth second rather than every one.

**Updates reach a player whose WoW is open (0.6.24, 2026-11-14).** The self-update ran at start and
every three hours, and skipped itself whenever WoW was running. A player who starts WoW, then keeps
the app in the tray all evening, was never updated: Cbags sat on a build with a known echo for days.
Now the newer version is downloaded while WoW is open (checked against the website's hash, reused if
already there), the status bar says so, and it installs on the first ten-second tick after WoW closes.
Update still installs at once, after asking, when WoW is open.

## Settings fit a laptop screen (0.6.42, 2026-11-27)

Settings was a fixed dialog 1022 high, so on Chriso's laptop (125% scaling, 1020 pixels above the
taskbar) its bottom rows and Save and Cancel were off the screen, with no way to resize or scroll to
them. The window is now sizeable, no taller than the screen it opens on and placed wholly on it, the
settings scroll (Windows' dark scrollbar, as in the clip list) and the buttons stay under them. Long
tick-box lines wrap to the column (`WrapCheck`) instead of running past the edge: a CheckBox asks for
its text on one line whatever room it is given. `--settings-shot PATH [WIDTH]` draws it at a width;
checked at the default 778 and at 560.

## Clips: rename, star, trim and delete (0.6.36, 2026-11-25)

Chriso: "allow users to rename and organise their mindcollector clips ... and trim", "pay particular
attention to UI/UX"; crop was left out on purpose. Retail videos and Forever fight clips alike
(`ClipTools`, `ClipFilter`, `DarkMenu` in Theme.cs).

- **Where the buttons are.** Every clip's page has Star, Rename, Trim and Delete: under the video on
  the app's own player (`VideoLibrary.Page`), and in the header beside "Open this game" and "Show in
  folder" on the website's Watch page, where `MainForm.ShowVideo` adds the same block of CSS and script
  (`ClipTools.Snippet`). Clicking the title also renames; F2 renames and Del deletes, on the page and
  in the list. A right-click on a clip in the list (Videos, or Fights while searching) gives Open,
  Rename, Star, Trim, Show in folder and Delete; the row stays lit while the menu is open
  (`LibraryList.MenuIndex`).
- **A name and a star are kept in the clip's timing file** (`"title"`, `"starred"`), never as the
  file's name: renaming the file would cut off the page playing it and its Forever game folder. A
  renamed clip keeps the app's name in its second line, and under the title on its page. Names are one
  line, at most 80 characters; "Use the original name" takes it off.
- **Search and Starred** sit above the Videos and Fights lists. The search looks through the clip's own
  name, the app's name, the players, the zone, the bracket and the day (every word must match).
  Searching or Starred turns Fights from one row per game into one row per clip, so each can be
  right-clicked. Ctrl+F from the list goes to the box; Esc clears it.
- **Trim** opens a panel under the video (above it on the Watch page): gold handles to drag (dragging
  scrubs the video), I and O to set the start and end at the playhead (past the other end, the other
  end moves out of the way, as in video editors), arrow keys on a handle (0.1s, Shift 1s), Preview
  plays the kept part and stops at its end. Save cuts with `ClipCutter` to `NAME.trimming.mp4`, shows
  its progress, and only then sends the original and its timing file to the **Recycle Bin**
  (`SHFileOperation` with undo) and moves the trim into its place. The page lets go of the video first
  (it removes the `src`), and recycling is tried for three seconds in case the player still holds it.
  The timing file's `recordingStarted` moves on by what was cut and `recordingStopped` is the new end,
  so round buttons, the Watch page's timeline (lined up by the start) and YouTube chapters stay right;
  the rounds keep their real times, and a round cut off has no button. `"trimmed"` records what was
  done. Measured with `--clip-test` on copies of real clips: a 23.77s Forever clip cut to 10-20s gave
  10.00s, its "Fight starts" moved from 15.00s to 5.00s, 84.5 MB to 35.7 MB in 4.6s.
- **Delete** asks once (Delete is focused: it can be undone), then the clip and its timing file go to the
  Recycle Bin; a Forever game folder left with no clip goes too (its log lines are a copy: forever-logs
  keeps the whole log). The row below opens in its place, as in Explorer, with "Deleted ... It's in the
  Recycle Bin" on the page and in the status bar.
- **A video's address carries its file's size** (`?v=`, `VideoLibrary.Src` and `WithSrc`, 0.6.37). The
  window caches what it plays by address, and the folder mapping doesn't notice a file change: in
  0.6.36 the first real trim (a 2:07 Arathi Basin clip to 1:54) came back with "MEDIA_ELEMENT_ERROR:
  Format error", the old clip's cached bytes served for the new file. `--swap-test DIR A B` shows it: B
  put in A's place plays at A's length until the address changes.
- **Only the clip a page is showing can be changed** from it (`OnClipMessage` checks the name against
  `_shownVideo`): the Watch page comes from the website, and no page can name another file.
- **0.7.0 (2026-12-28).** Settings in five sections that save as you change them (`SettingsForm`; `--settings-test`, `--settings-shot`). The
  bottom bar is Sync, the recording light and Settings; Update, Activity and Website moved into Settings > About. `WhatsNew` shows one page
  the first time a version with something to say opens (change `For` and the text for the next one). Offline is said once and logged once.
  This game lists your plays against the team (`LiveGame.Matchup`, `ApiClient.AgainstAsync`; `--check-live` prints what it asked). `Logger`
  is found again each arena visit: it stuck to the first character played, so after switching, no side was yours. `ForeverRecorder.MakeLonger`
  gives each longer clip its own temporary name: a fight that went on twice reused one and failed with 0x80070323.
- **A whole Forever game: rename and delete from outside its clips (0.6.51, 2026-12-25).** Chriso: "a
  button to delete videos outside of the individual video so you can delete and rename the group from
  outside". A game with several fights is one row in Fights, and had no menu: now a right-click on it
  gives Open, Rename, Show in folder and Delete game (N fights), F2 and Del work on its row, and its page
  has Rename and Delete game buttons, and its title renames when clicked (`ClipTools.GameSnippet`, the
  clip's dialogs and look). The name is kept as `"gameTitle"` in every clip's timing file, so it stays
  with them; the row and the page show it with the zone underneath, and search finds it. Delete game
  sends each clip as Delete does, then the empty folder (with its copy of the log lines), to the Recycle
  Bin; the row below opens in its place. Only the game a page is showing can be changed from it
  (`OnGameMessage` checks its first clip against `_shownGroup`). `--game-test DIR TITLE [delete]` checks
  it on a test copy (`game-test.txt`, `game-test.html`): on copies of two real games, the name with `&`
  and `<` showed escaped, came off and went back on every clip, and delete took a 4-fight game's clips
  and folder and left the other game.
- **Checking it:** `--clip-test DIR NAME FROM TO [delete]` names, stars, trims and (optionally) deletes
  a clip in a test copy of a videos folder (`clip-test.txt`); `--clip-page DIR NAME OUT [tool] [toast]`
  writes a clip's page to look at in a browser; `--library-shot PATH` draws the list, search and menu
  off-screen (WinForms draws overlapping controls in the wrong order there, so a TextBox's placeholder
  doesn't show in it).

## Installing OBS for the player (0.6.11, 2026-11-12)

Settings > Set up OBS, with no OBS on the PC, asks "Install OBS Studio?" and on yes runs Windows'
winget with OBS's official package (`winget install --id OBSProject.OBSStudio --exact --silent
--accept-source-agreements --accept-package-agreements`; checked with `winget show`, publisher OBS
Project, 33.0.0 on 2026-11-12), then carries on with the usual setup. Windows asks for permission as
the installer starts. No winget, a failure or more than 10 minutes opens obsproject.com/download
instead (`ObsInstaller`). Not run end to end on Chriso's PC, which already has OBS.

## Set up OBS, proved with a test (2026-11-12, unreleased)

After Cbags hit "OBS's replay buffer was off ... close OBS and open it again", Settings > Set up OBS
(`ObsCheck.SetUpAndTestAsync`) fixes what it can instead of telling the player to, then proves it:
installs OBS if missing (`ObsInstaller`), turns the remote control on, adds the WoW scene, sets MP4,
turns the replay buffer on when Forever recording is ticked, and **restarts OBS itself** when a
setting only takes effect as OBS starts (asking first in Settings; never while OBS records, streams or
runs its virtual camera). It says ready only after a test: a 6s recording the way a game gets one, and
for Forever a real save from the replay buffer, each read back by Windows (length, picture, sound, and
not black while WoW is open), then deleted. `ForeverRecorder` does the same restart on its own when
Forever opens and OBS's buffer is off, as long as OBS isn't busy.

The restart closes OBS the way its own close button does (WM_CLOSE to its main window, so it saves its
settings and leaves no crash marker), after stopping a running replay buffer and **waiting until OBS
says it has stopped**: closing straight after the stop request got OBS's "Active Outputs, exit anyway?"
on 12 Nov. If OBS asks anyway, the app answers no and leaves OBS as it was.

Checked on Chriso's PC: `--obs-check forever` READY (Forever clip and a 5.4s test recording, 1920x1080
60 fps with sound); Cbags' OBS reproduced with `--obs-buffer-off` (OBS restarted with RecRB=false), then
`--obs-check forever` NOT READY when the restart was refused and READY in 30s when allowed (RecRB back
to true). A PowerShell `Start-Process -Wait` on a check that restarts OBS waits for OBS too (it is the
check's child): wait on the process itself.

**An echo (13 Nov, `--obs-audio`, read-only).** The first battleground clips echoed: the app on that PC
was still 0.6.10, from before WoW-only sound, while an earlier test had left the app's Game Capture
capturing WoW's audio, and Desktop Audio and the microphone were unmuted, so WoW was recorded twice a
few milliseconds apart (and his voice). From 0.6.12 the app mutes Desktop Audio while it records; from
0.6.16 the microphone too.

**Music in the clips on an up-to-date app (15 Nov, Cbags).** WoW-only sound was applied only when the
app switched OBS to its own scene. A player whose OBS was empty gets the app's "World of Warcraft" Game
Capture added to their own scene instead (`EnsureWowCaptureAsync`), and that scene is a game capture, so
nothing was switched and the sound step was skipped: Desktop Audio stayed on, with the music. From
0.6.30 that capture gets the same treatment (game audio on, Desktop Audio and the microphone muted while
the app records), and its game audio is turned off again afterwards (`ObsOwnCaptureAudio`), so OBS on
its own doesn't hear WoW twice. A scene the player built themselves is still recorded as it is. The
window title shows the version from 0.6.30, since there was no way to tell which one a player had.

**WoW-only sound and the encoder (same day, `--loudness`, `--obs-set-encoder`).** With music playing,
two 10s recordings back to back: "everything" -16.0 dBFS and level every second (the music); WoW only
-41.8 dBFS, moving with the game: 26 dB quieter, the music gone, Desktop Audio unmuted afterwards. The
encoder: OBS set to the processor (`--obs-set-encoder x264 Stream x264`, the fresh-PC case), then setup
moved recording to `nvenc` at `RecQuality=Small` in 31s, tests passed; streaming is left alone. **A bug
this caught:** with the stream on `nvenc` and `RecEncoder=x264`, raising the quality alone moved
recording onto the processor (leaving "same as stream" makes OBS use RecEncoder). Setup now makes
RecEncoder the graphics card's, or the stream's when that already is.

**The app's own recorder was tried and shelved the same day** (`NativeRecorder`, `AudioLoopback`,
`--rec-test`): Windows' window capture into the hardware encoder, a steady 60 fps, WoW-only sound. It
worked, and was as sharp as OBS on a still (edge measure 14.7 against OBS's 14.0), but cost WoW 2.5 of
71.7 fps (3.5%) where OBS's Game Capture cost nothing measurable (`logman` DXGI presents, standing still).
OBS's capture hooks the game's own frames; doing that ourselves means code inside WoW's process, which
risks Warden and antivirus for a new unsigned app. Chriso's call: stay with OBS and make it smooth.

## Shared auction prices in Forever (0.6.11, 2026-11-12)

`MarketShare` sends each new auction house scan the Observer addon saved to `POST /api/forever/scan`,
and writes everyone's prices for that market (`GET /api/forever/market`) into the addon as
`Market.lua`. Only the scan goes: per item the cheapest unit price, how many are listed and how many
sit in each time-left band, with the realm, region and faction. Settings > "Share my auction house
scans" (`ShareScans`) is on unless turned off; prices come back either way. It runs on its own timer,
never on the window's thread or the recorder's, and logs any failure to Activity. Its state
(`LastSent`, the market, when it last fetched) is `market.json` beside settings.json. The website
side and its rules: `docs/forever/observer-handoff-2026-11-10.md`, "Shared auction prices".

**0.6.38 (2026-11-26).** The realm is optional: from 22 Nov the game reports none, and every scan was
refused; a market is region and faction, and a state needs only those two to fetch. A failed fetch
waits 30 minutes (`State.Tried`) instead of retrying every 30 seconds. The bundled addon saves no
empty realm, and prices what a craft makes at its usual price (handoff doc, "Crafting Profits").

**0.6.39 (2026-11-27): gear.** The addon carries `Gear.lua` and `GearIds.lua` (`/mco items` reads every
weapon and armour piece from the game; scans keep suffix versions apart; vendor lists are kept), and
`MarketShare.SendGearAsync` sends a finished sweep once (parts of 4,000 items to `/api/forever/items`),
new suffix versions, and vendor lists newer than the last sent (`/api/forever/vendors`); a scan carries
`variants`. Only with sharing on. `--gear-json FILE DIR` writes the sweep's parts without sending. The
website's side and the Gear Finder page: `docs/forever/observer-handoff-2026-11-10.md`, "Gear".

**0.6.40 (2026-11-27): no Ask, a Gear tab, less memory.** The Ask tab, its bridge (Claude Code or the
website's search) and its settings are gone, with the addon's /ask and Research button; the addon's Ask
tab is now Gear (stats in order, the best on the auction house per slot against what you wear). Suffix
versions on the auction house keep their own key (0.6.39 gave them all "1"). The addon used 47 MB of
game memory: it now keeps the scan before last and the goblin house's scan packed into one string each
(`SavedVariables.ScanPrices` reads either form; `--scan-json FILE KEY OUT` writes one scan as it would
be sent, and a packed and an unpacked copy of the same scan gave identical JSON), lets its copy of the
item sweep go once Market.lua says it was sent (`itemsSent`), and drops the Market and Gear tabs' lists
when you leave the tab or close the window. Market.lua also carries day by day prices (`history`) for
the items you track or have looked at, from `/api/forever/history`; the website keeps those days for
good (handoff doc, "Memory and price history").

**0.6.41 (2026-11-27).** After 0.6.40 the game reported 39.9 MB: with suffix versions kept apart, the
newest scan held about 15,000 small tables for them. The addon packs each item's into one string, and
`SavedVariables.Variants` reads either form; `--scan-json` on Chriso's scan gave identical JSON (6,964
items, 16,157 suffix prices) for the table, the string and the packed scan. `/mco mem` in game measures
the addon's memory by part.

**From Blizzard (0.6.48, 2026-12-16).** A Forever tab with Blizzard's Forever posts from `GET /api/forever/context`
(`ForeverContext`, `ContextPages`; at most once an hour, kept in `context.json`), and on each looked-at item's
page the days Blizzard changed something about it, as blue lines on the chart and a list below. Kept in the
app, never in Market.lua, so WoW holds none of it (`docs/context.md`, "On Forever prices"). Check it without
the window: `--context-pages SAVEDVARIABLES OUTDIR [SERVER]`.

Check it without the window: `MindCollector.exe --share-market SAVEDVARIABLES SERVER KEY OUT.lua
[REGION REALM FACTION]` sends the file's last scan and writes the pooled Lua to OUT.lua
(`share-market.txt` in the data folder). Run it with `MINDCOLLECTOR_DATA` set and a local site's key.

## A first sync, and an empty list (0.6.0, 2026-10-26)

The first stranger to connect (26 Oct) sent 113 rounds from two weeks of logs over eight minutes
while the window said only "Watching your WoW logs" and the list stayed empty, and the app stopped
before it asked the website for pages ("done" came only after the last log), so they had none.

- **Progress:** `Syncer.Progress` after every 5 rounds and each log; the status line and the empty
  list say "Sending your games from the last two weeks: 45 sent so far, log 3 of 9. Keep the app open".
- **Pages as it goes:** "done" after each finished log of a catch-up, and the list refreshes while
  the sync is still running, so games appear as they are built. The website also builds pages two
  minutes after any upload (`BuildCoachPages::backup`), for apps older than this.
- **Samples:** an empty Games list shows "Your games arrive here" and the website's three samples
  (`/wow/sample/page/{game,shuffle,watch}`: real games, names hidden), opened in the window.

Checked: `--sync-once` against a local site with three copied logs: progress at 5, 6, 10, 14, 15
rounds, pages asked for after logs 1 and 2, done at the end, 15 sent, none failed.

## Finding WoW (0.6.1, 2026-10-26)

A player in China connected and the app never read a log: it had looked for WoW in two registry keys
and six folders, once, at start. `AppSettings.DetectWowLogs()` now tries, in order: the running game
itself (`Wow.exe`'s folder), every uninstall entry naming World of Warcraft or é­”å…½ä¸–ç•Œ (32- and 64-bit
views, and this user), Battle.net's installed-games list (`ProgramData\Battle.net\Agent\product.db`,
its paths are plain text: on Chriso's PC it gives `C:/World of Warcraft`), the usual folders, then every
fixed drive at the top and one folder down. While WoW is still missing the app looks again: the
running game every tick, the whole search every minute, so starting WoW afterwards fixes it.

## A round that never ends, and a refused round (0.6.2, 2026-10-27)

A player in China sent 130 rounds in 1,434 uploads. Two causes, both fixed:
- **A round with no ARENA_MATCH_END ran on to the next START**, through whatever was logged in
  between, past the server's 24 MB. `RoundScanner` now also ends a round at a ZONE_CHANGE (leaving
  the arena). In 38 of Chriso's logs every ZONE_CHANGE inside a round was the player leaving for
  Silvermoon, never one mid-round; the two such 3v3s of 25 Oct still read with all six specs. The
  server cuts at the same place (`ArenaReviewIngestService::untilLeaving`) for older apps.
- **A refused round held its whole log back.** `Syncer` treated "rejected" like a network failure,
  so the log's offset never moved and every round in it was sent, and measured, again each pass.
  "rejected" and a 422 are now final: logged in Activity and passed over. The server also answers
  a round too large even after the cut with "skipped", which older apps already pass over.
- **The server's limit was too low anyway:** 24 MB, against real 3v3s of up to 17 MB for 6.5 minutes.
  It is 48 MB now (memory measured in `ArenaReviewIngestService::MAX_ROUND_BYTES`).

## YouTube uploads (2026-10-26, shown once the website has it set up)

**Who sees it (2026-10-27):** until Google verifies the app only its test users can link, so the
website offers YouTube (and the index's `youtube` flag shows the app's row) only to admins and to the
accounts in `YOUTUBE_TESTERS` (user ids; Chriso's app sends to account 8). `YOUTUBE_PUBLIC=true` opens
it to everyone once Google has approved. Google project: `mindcollector-youtube`.

The Videos tab's first row, **Upload to YouTubeâ€¦**, opens `YouTubeQueueForm`: the recordings matched
to a game and not on YouTube yet, the last day's ticked, and who can see them (unlisted unless the
player picks otherwise). For each ticked game the website's `/api/coach/youtube/prepare` gives a
short-lived token and the title and chapters (written from the game, specs never names), then
`YouTubeUploader` sends the file straight to YouTube (resumable, 8 MB pieces, resumes after a drop,
a fresh token after an hour), reports the id to `/uploaded` (the game's Watch page then plays it from
YouTube) and notes it in the video's timing file (`"youtube": {id, privacy, at}`), so it is never sent
twice and the list says "on YouTube". The player links the channel on the website (Your games >
YouTube). The row appears only when the website's index says `youtube: true` (its Google client set
up); shipped in 0.6.1 hidden, and to be checked with one real upload before it is relied on.

**Sharing (2026-10-28).** The row is now **YouTube: upload and shareâ€¦**, and the window has a second
half, **On your channel**: each uploaded video as the website last heard from YouTube
(`/api/coach/youtube/videos`): public, unlisted, private or gone, still processing, in the video
library, its views. **Open its page** and **Copy link** give the game's page on the website
(`/wow/videos/{id}`, the video with its timeline, names hidden), the one to send to people; **Manage on
the website** opens Your games > Videos. Each privacy choice says under it what it means for that page:
a private video plays for nobody else, on YouTube or on the website. Telling unlisted from public needs
the website's `YOUTUBE_API_KEY` (Google will not let the upload link read, and oEmbed plays both the
same): with it, a video uploaded unlisted and made public in YouTube Studio joins the library within 15
minutes; without it, it never does (2026-10-30).

**0.6.5 (2026-10-30)** fixed the window's bottom half: its rows were added in flow, so the hidden
progress bar got no cell, everything under it moved up a row, and On your channel sat in a 32px strip
with the empty space below. Each control is now placed in its own numbered row.

**Picking (2026-10-29).** The upload list holds every recorded game, the ones on YouTube marked "on
YouTube" and never tickable. A character picker (shown once there are two characters, starting on the
Games tab's) narrows it, **Tick all** and **Untick all** act on what it shows, and the button says how
many go ("Upload 3 games"). Only shown games stay ticked, so the count is what is sent.

**Teammates (0.6.6, 2026-11-01).** A new tab lists who you queue with, best record first, and your own
comps (`TeammatesService`); the rows come from `teammates` in `index.json`, in its `order`. The list's
heading for Comps now reads "Comps you've faced".

**Not a tester yet (0.6.4, 2026-10-29). When the website is set up for YouTube but the player is not
one of its testers, the index says `youtubeInvite: true` and the Videos tab's first row reads
**YouTube uploads: testers for now**; clicking it opens Your games' YouTube box, which says to ask on
Discord. Adding a tester, and what Google needs to open it to everyone: `docs/youtube-verification.md`.

## Watch opens at the moment (0.6.52, 2026-12-28)

A Watch link on the Improve page or a game's Improve tab ends in `#r=ROUND&t=SECONDS`. The window draws pages from a string, so a page
has no address to read that from: `AtMoment` passes it as `window.mcAt`, and `watch.blade.php` reads either. Older versions open the
timeline at its start (`docs/plays.md`).

## The page view in use at the start (0.10.0, 2027-01-02)

One crash on the day 0.9.0 went out: "The requested resource is in use" (0x800700AA) as the app opened, most likely the
old copy's browser still holding the folder after the update (not reproduced). `StartViewAsync` tries again for about ten seconds.

## Problem reports (0.6.50, 2026-12-24)

Until this, nothing on a player's PC reached us when it went wrong: the daily check email could not
tell an app that stopped sending from a player who stopped playing. `Reporter` sends, to
`POST /api/coach/report` with the player's key:

- **Problems:** every Activity line that says something went wrong (`Reporter.IsProblem`: "Could not",
  "Couldn't", "Error:", a refused or untaken round, the Logs folder not found, a failed cut), one entry
  per message with a count. At most every fifteen minutes, up to 50 kinds a batch; what is left when the
  app closes waits in `reports-pending.json`.
- **Crashes:** an exception nothing caught (the window's thread, another thread, a task nobody waited
  for) goes to `crash.json` as it happens, and is sent on the next tick or the next start. On the
  window's thread the app now says so in a box and carries on, as WinForms' own Continue did.
  From 0.7.1 the two timers' checks no longer end there: one that fails is logged once and tried again
  (`MainForm.GuardedAsync`; a PC briefly out of memory had been reported as a crash).
- **A check-in, once a day:** the app's and Windows' versions, when a round was last read from a log
  (`LastFoundUtc`) and last answered by the website (`LastSentUtc`), the newest log's time, the rounds
  the last pass could not send, whether WoW's Logs folder is found (null without Midnight), and from
  0.8.0 which games are on.

Scrubbed before sending (`Reporter.Scrub`) and again on the website (`AppReport::scrub`): the Windows
user's folder becomes `%USERPROFILE%`, any other `C:\Users\name` loses the name, email addresses,
keys and long tokens go. On unless "Send the app's problems to MindCollector" is turned off in
Settings (Chriso's call); off clears what is waiting. Shown in the daily check email's "Desktop app"
(docs/automation.md); kept 90 days. `--report-once --server URL --key KEY` sends a test batch, a
crash and the check-in straight away (`report-once.txt`); its body, caught on 2026-12-24, is
`tests/fixtures/app-report-0.6.50.json`, which `CoachReportTest` sends to the website as it is.

## To improve later

- **A card sooner after a game: built in 0.6.49 (2026-12-24), described below; the note is kept for the
  numbers.** Measured on a player's game
  of 27 Oct 01:56:38 UTC: sent and "done" at 01:57:01, card written 01:57:03, opened 01:57:25. Of the
  ~25s, the server takes 2; the rest is the app waiting for the log to be quiet (`Syncer.Quiet`, 8s)
  and for its next tick (`MainForm._timer`, 10s). Send a round as soon as its ARENA_MATCH_END (or
  ZONE_CHANGE) is in the log, for example with a FileSystemWatcher on the live log, instead of
  waiting for the quiet period and the tick: about 5-10s from the end of a game to its card.
  **How 0.6.49 does it:** `LiveGame.Ended` fires once per game, on ARENA_MATCH_END or on leaving the
  arena (a Solo Shuffle: once, after its last round), from the lines the recorder already reads each
  second. A second later the window runs a pass with `justEnded`, which reads the newest log without
  the 8 quiet seconds (safe: a live log is read only to its last finished round), and then asks for
  the list every two seconds for up to 45s, until the new game is in it. Checked with `--check-live`,
  which now cuts the log at each "ended" and lists what the sender finds there: a 3v3 log of 17
  games (3 Nov) and a Solo Shuffle (16 Dec) had every finished game ready, and the END that calls
  "done", at the line where it fired. Not yet timed on a live game.

## Getting it (2026-10-11): one file, one click

A new player is sent to **mindcollector.com/wow/app** (public, unlisted): what the app does and three
steps. From there:

1. **Download** (`/wow/coach/app`, public: the app does nothing until it is connected to an account).
   The exe is not code-signed, so SmartScreen warns; the page says to click More info, Run anyway.
2. **First run installs it** (`Installer`): copies itself to `%LOCALAPPDATA%\Programs\MindCollector`,
   adds Start menu and desktop shortcuts, starts with Windows minimised to the taskbar (Settings turns it off), and
   opens the installed copy with `--first-run`. Opening a newer download later replaces the installed
   copy the same way, closing the running one first: that is how an update installs.
3. **Connect** (`MainForm.ConnectAsync`): on `--first-run` the app opens `/wow/app/connect?code=...`
   with a fresh random code. The player signs in or makes an account (the intended URL brings them
   back), clicks Connect, and the app picks its key up from `/api/coach/connect/{code}` within two
   seconds (`AppDownloadController`). No key to copy; the Connect button in the app and in Settings
   starts the same flow again.
4. **WoW is found** from Battle.net's registry entry (`WowRegistry`), then the usual folders; the addon
   installs beside it.

Opening the app while it is in the tray brings its window up instead of a message.

**Started with Windows it opens minimised on the taskbar** (`--minimized`, 2026-11-02), one click away and taking no focus from a game. It used to start hidden, and Windows tucks a new tray icon into the overflow, where a player could not know it existed. An app cannot pin its own tray icon. Closing the window still sends it to the tray, with a balloon saying so.

Checked end to end on 2026-10-11 against a local server with a throwaway account: first run, Connect,
approval, the key picked up, one real round sent, measured and built, and the game in the library.

**Testing without touching the real install:** set `MINDCOLLECTOR_DATA` to a folder (its own data,
its own single-instance lock, and no self-install); add `MINDCOLLECTOR_NO_BROWSER=1` to have Connect
write its link to the activity log instead of opening a browser.

**Updates itself (0.5.0, 2026-10-11).** The pages are the website's, so a page, analysis or design
change reaches every player with a deploy. The window around them (this code) checks
`/api/coach/app-version` at start and every three hours; when the website serves a newer version and
WoW is not running, `Updater` downloads it and the installer swaps it in, back minimised on the taskbar. Players on
0.4.0 or older have no updater and need one more download from /wow/app.

**The Update button (0.6.14).** Beside Settings, and "Update the app and addons" in the tray menu: checks
now instead of waiting up to three hours. A newer version installs straight away (asking first when WoW
is open, since the app closes for a few seconds); when this one is newest, every addon the player uses is
written again from this build, replacing a different copy, and a box says so.

**Publishing a new version:** bump `<Version>` in the csproj, `dotnet publish`, then upload
`publish\MindCollector.exe` to the server's `storage/app/desktop/MindCollector.exe` **and** write
`storage/app/desktop/version.json` as `{"version": "x.y.z", "sha256": "..."}` (DEPLOY.md, "Uploading a file"), the
hash being the exe's, lower case: from 0.6.6 the app refuses a download that doesn't match it. Upload
the exe first: an app that sees the new version before the new exe is there downloads the old one,
finds nothing newer to install, and tries again in three hours.

## Building

The .NET 8 SDK is in `%LOCALAPPDATA%\Microsoft\dotnet8` on Chriso's PC (installed with
Microsoft's `dotnet-install.ps1`, so it is not on the PATH):

```powershell
$dn = "$env:LOCALAPPDATA\Microsoft\dotnet8\dotnet.exe"
& $dn build -c Debug                                        # bin\Debug\net8.0-windows10.0.19041.0\win-x64\MindCollector.exe
& $dn publish -c Release -o publish                         # publish\MindCollector.exe: one file, .NET inside
```

The published exe carries the .NET runtime, so a tester installs nothing else. WebView2 comes with
Windows 11. The exe is not code-signed, so Windows SmartScreen warns on first run ("More info" >
"Run anyway"). That is acceptable for testers and not for the public.

## Checking it without the window

Each switch writes its report to the app's data folder (`%APPDATA%\MindCollector Desktop`, or
`MINDCOLLECTOR_DATA` when set, which tests use so a real install is never touched):

- `MindCollector.exe --check-log "path\to\WoWCombatLog-....txt"` lists every round the app would
  send from that log and sends nothing (`check-log.txt`). Ask a tester for this when their games do
  not show up.
- `MindCollector.exe --install-addon --logs FOLDER [--replace]` installs or updates the addon for that
  WoW Logs folder (`install-addon.txt`). Checked against a fake WoW folder: installs when missing,
  leaves an identical or a foreign copy alone, updates its own copy, replaces a foreign one only
  with `--replace`, and writes nothing to a folder that is not WoW.
- `MindCollector.exe --report-once --server URL --key KEY` sends a test problem report now (Problem
  reports, above; `report-once.txt`). Run it with `MINDCOLLECTOR_DATA` set.
- `MindCollector.exe --sync-once --server URL --key KEY --logs FOLDER [--move FOLDER]` runs one sync
  pass (`sync-once.txt`).
- `MindCollector.exe --check-recorder LOG [LOG...]` replays logs through the recording rules and lists
  where each video would start and stop and where each round falls in it (`check-recorder.txt`).
  Records nothing.
- `MindCollector.exe --check-live LOG [FROM-LINE]` replays a log as "This game" reads it and lists each
  round's two teams, specs and which player is you (`check-live.txt`).
- `MindCollector.exe --check-pages FILE [FILE...]` loads saved pages (a Watch page as
  `/api/coach/watch/{lobby}` sends it) in a real WebView2, by NavigateToString and by `PageHost`, and
  reports for each whether it loaded, its ability buttons at 0:00 and at 2:00, the video's or YouTube
  player's state, with pictures (`check-pages.txt`, `check-pages-N.png`). Opens a window while it runs.
  To fetch a page as the app does, send `video`, `started` and `rounds[]` from the video's timing file.
- `MindCollector.exe --check-notes --server URL --key KEY [--players NAME...]` brings the developer
  app's notes over, writes a note, a mark and a next-game note, sends them, and asks about the
  players (`check-notes.txt`). Run it with `MINDCOLLECTOR_DATA` set, against a local server.
- `MindCollector.exe --obs-test [SECONDS]` finds and opens OBS, connects, and reports what it records;
  with SECONDS it records that long into the videos folder as a game would (`obs-test.txt`). Run it
  with `MINDCOLLECTOR_DATA` set to keep the clip out of the real videos folder. From PowerShell, do
  not use `Start-Process -Wait`: it also waits for the OBS the test opened.

**Checked 2026-10-08:**
- `--check-log` on the 30 Sep shuffle log found the same 6 rounds, with the same start times, as
  `wow:ingest-combatlog`.
- `--sync-once` against a local server with a throwaway account:
  - 6 rounds sent, including the 8 MB final round in parts;
  - stored at analysis version 11 and assembled into one lobby;
  - pages built, and the log moved.
- A second run sent nothing.
- The window listed the game and showed its card with icons from the site.

A local test server must be Laravel's router started from `public`
(`php -S 127.0.0.1:8321 ...\Illuminate\Foundation\resources\server.php`). Plain `php -S -t public`
answers any `.html` path as a missing static file and never reaches the API.

## Data

- `%APPDATA%\MindCollector Desktop\settings.json`: the site, the key (encrypted), the folders, and how
  far each log has been read.
- `pages\`: the last copy of each page, with its ETag.
- `activity.log`: what the app did, rolled over at 1 MB.
- `WebView2\`: the browser control's own cache.

It is separate from the PowerShell app's `%APPDATA%\MindCollector`. **Since 2026-10-25 the PowerShell
app no longer runs on Chriso's PC:** this app sends the games, moves the logs to
`D:\MindCollector\wow-logs`, and keeps the local archive in developer mode. Running both again would
send every round twice (harmless, as the server keys a round by its match, but wasted work) and the
PowerShell app could move a log before this one has read it.

## The Microsoft Store build (2026-10-19)

The downloaded exe is not code-signed, so Windows warns about it. The Store version is signed by
Microsoft when it is published, so it installs with no warning. Individual developer accounts are
free; the account and the reserved name "MindCollector" are Chriso's (Partner Center, Product
identity), and `store/AppxManifest.xml` carries its three identity values, which must match exactly.

- **Build:** `powershell -ExecutionPolicy Bypass -File tools\desktop-app\store\build-store.ps1`
  gives `store\out\MindCollector-<version>.msix` to upload. Needs the .NET 8 SDK and makeappx /
  makepri (the Windows SDK, or the Microsoft.Windows.SDK.BuildTools NuGet package, passed as
  `-Tools`). On Chriso's PC that package is unpacked in `%LOCALAPPDATA%\Microsoft\winsdk-buildtools\pkg`
  (2026-12-29), where the script looks by itself. Each upload needs a higher `<Version>` in the csproj.
- **What the Store holds now:** `https://displaycatalog.mp.microsoft.com/v7.0/products?bigIds=9PJ5BQLJBGJ5&market=US&languages=en-us`
  names the live package's version. It was still 0.5.5 on 2026-12-29, with 0.6.2 and 0.6.4 built and never live.
- **What differs (`-p:Store=true`, the `STORE` constant):** no self-install (`Installer`) and no
  self-update (`Updater`): the Store installs and updates it. Starting with Windows is the package's
  StartupTask (`StoreStartup`), on from the first launch; one the player turns off in Task Manager
  can only be turned on there again. The first launch goes straight to Connect, as `--first-run`
  does for the download. Settings and the WebView2 data stay in %APPDATA%, which Windows keeps
  per package.
- **Not tested on this PC:** an unsigned package installs only with Developer Mode on, which is
  off here. The Store's certification runs it before publishing.
