# The desktop app: pick your games

Status: **steps 1 and 2 built as 0.8.0 on 2026-12-31, not released; step 3 (SC2) is next.** Chriso asked whether SC2 should be an extra install or part of the app. The answer is one
app, where a player turns on the games they play. This is how, and in what order.

**Why not an extra install.** The app is 79 MB, nearly all of it .NET, and the SC2 reader is 0.15 MB. A separate piece would save nothing and
need its own updates, its own Store listing or a way around it, and its own "is it installed" problems. The cost of more games is clutter, and work
done for a game nobody plays there. Turning a game off fixes both. A separate download makes sense only for something large, like a recorder.

## What a player sees

- **New player:** one page before Connect, "Which games do you play?". A card for each game, the ones found on the PC already on. One has to be on.
- **Everyone already using the app:** no page and nothing changes. Midnight is on, and Forever is on if its folder was found, its recording is on or its side
  was the one last open. SC2 starts off, and gets a card on What's new in 0.9.0.
- **The switch at the top of the menu** lists the games that are on. With one game there is no switch. Names follow the website, so Retail becomes Midnight.
- **Settings > Games** has the same cards. A game's own section in Settings shows only while it is on.
- **Off means off:** no tabs, no folder watched, no addon installed or updated, OBS not started for it. Nothing is deleted: games, videos and notes come
  back when it is turned on, and an addon already in WoW stays (the page says how to remove it).

## How it is built

`Games` in `AppSettings`: a list of ids, empty until a new player picks. One record per game (`Games.cs`) replaces the pairs of `if (InForever)` in `MainForm`:

| A game says | Midnight | Forever | StarCraft II |
|---|---|---|---|
| Tabs | the seven now | the four now | Replays, Practise, Builds |
| Found by | `DetectWowLogs` | `DetectForeverLogs` | `Documents\StarCraft II\Accounts` (Documents may be in OneDrive) |
| Runs while on | `Syncer`, `Recorder`, `LiveGame`, addon | `ForeverRecorder`, `MarketShare`, addons | a watch on the replay folder |
| Needs an account | yes | no (only to share scans and fights) | no |
| Sync button, recording light | both | light only | neither |
| Its process, so an update waits | `Wow` | `Wow` in `_forever_` | `SC2_x64` |

What has to change with it, found by reading the code (0.7.1):

- `_tab` is one name across all games, and the open game is worked out from it (`Games.Of`). So a page's name belongs to one game: SC2's list will be
  "Replays", since Midnight has "Games".
- `Section` ("forever" or null) becomes the last open game's id; old values are read once.
- `SectionSwitch` draws two halves. It has to draw one to four, with each game's badge.
- `StartAsync` starts every worker whatever is played, and `TickAsync` looks for WoW every minute, all drives included, when it isn't found. Both must ask
  whether the game is on, or an SC2 player's PC is searched for WoW for ever.
- `ShowWelcome`, `WatchingText` and a first run that goes straight to Connect all assume WoW. SC2 or Forever alone must work without an account.
- `Syncer.WowRunning()` decides when an update may install: it has to be "any game that is on is running".
- The recorder's check of `WowRunning` cannot tell the two WoWs apart; look at that before Midnight can be off with Forever on.

## StarCraft II in the app

The page is the website's (`/sc2/review`), opened in the app without the site's menu, so a fix reaches everyone with a deploy, as with the arena pages. The
app hands it the replays from the folder. **They stay on the PC:** nothing is sent, as on the website. When a game ends, its review opens by itself, which
the website can't do: that is the reason to have it in the app at all.

To check when building: the page keeps replays in the browser's own storage, and the app's is a different one from Chrome's, so own builds don't carry across.
Offer to copy one over as text, which the page already reads.

## Order of work

| Step | What | Release |
|---|---|---|
| 1 | One class per game, Midnight and Forever moved onto it, no visible change | with step 2 |
| 2 | The picker, Settings > Games, the switch for one to four games | 0.8.0 |
| 3 | StarCraft II's folder, tabs and the review that opens after a game | 0.9.0 |
| 4 | League of Legends | Not planned: it reads from Riot's service, not this PC, and waits on Riot's approval (docs/lol/plan.md) |

Steps 1 and 2 go out before SC2 so that, if something breaks for WoW players, there is only one thing it can be.

**Tested before each release:** settings files from 0.7.1 (WoW only, Forever only, both, never connected) open to the same tabs as before; each of the seven
combinations of the three games starts, switches and closes; a PC with no WoW and only SC2 is never searched; turning a game off and on again loses nothing;
the Store build does the same.

## Decided (Chriso, 2026-12-31)

1. SC2 goes in the desktop app, in 0.9.0.
2. The daily check-in says which games are on (`checkin.games`; `logsFolder` is null without Midnight). Settings says so beside the switch that turns
   the check-in off, and so does the privacy page. The website has to be deployed before the app that sends it.

## Checked for 0.8.0

Run on separate data folders with made-up WoW folders, driving the real window: a new player (both games, and Forever alone), and settings from 0.7.1 with
Midnight only, both, and Forever last open. Until a new player picks, no addon is installed and no log moved. With Forever off its log stays put and its
folder isn't touched. Forever turned off in Settings and on again: every file and every setting the same, except which game was last open.
