# Plays: Improve and Moments as one thing (2026-12-28, local only until Chriso has seen it)

**Why.** Improve said how much; Moments said when; neither named the action to practise. Chriso, 28 Dec: the unit is a
**decision** (a chance, and what the player did with it), against stronger players given the same chance, not how often
a spell is pressed. A moment is the evidence for a play, so the two tabs became one.

- **Improve page** (`desktop/improve` → `partials/plays`): one play to practise, you against stronger and weaker players, the last
  session, the moments to watch, then the other plays, each opening to its own moments. The older measures sit under "All your
  measures". A spec with no plays keeps the older page.
- **Game card, Improve tab** (was Moments; its id and tracking key are still `moments`): the same plays in that one game, then
  "More moments", those no play covers (`GameMomentsService`). A spec with no plays shows its moments.
- **Watch** opens the timeline at the moment: `watch-{lobby}.html#r=ROUND&t=SECONDS`, round from 0. The desktop app draws pages from
  a string, so it passes the same text as `window.mcAt`. App 0.6.51 and older open the timeline at its start.

**How it looks** (Chriso, 28 Dec: "simplify the wording and represent it as visually as we can similar to the summary page"). A chance is a row
of icons, not a sentence: when, who and what they cast, your button (gold ring if you made the play, grey if not), whose health paid, Watch.
The timing is drawn (`picture` in the spec's file). On a card, plays about one cooldown share a table: a row a press, a column a play.
The older moments are folded under "More moments".

**Where it lives.** `PlaysService` reads one round's chances from the stored `timeline` (version 16 on), about 0.4 ms a round. No
`RoundAnalysisService::VERSION` bump, no change to `RoundSlim`, no AI call, nothing sent by the app again.
`data/plays/{spec}.json` lists a spec's plays, most telling first, with what stronger and weaker players do.

**Every spec (28 Dec).** 32 specs have a file. Discipline and Assassination are the two lists Chriso checked (Discipline's dispel play was added from the study); the rest were written by one rule from
`docs/learning/plays-study-2026-12-28.md`; to refresh them run its scripts, don't edit numbers by hand. `players` is how many stronger and weaker players
a figure rests on; `weaker: null` means too few to show, and the page leaves that bar out. No file yet for Outlaw, Augmentation or the tanks
(too few games), so they keep the older page. `data/plays/shared/main-cooldowns.json` holds each damage spec's main cooldown.

**Measures.** `avoidCast`, `groundCast`, `kickControl`, `dispelControl`, `answerGo`, `answerCooldown`, `healerInGoes`, `controlInPartner`, `healerInCooldown`,
`controlInCooldown`, `stunnedAtCooldown`, `withCooldown`, `withPartner`, `perMinute`. Change one and the numbers must be worked out again.

**What decides the one play.** The first in the file where you are under 88% of the stronger players' rate, on 20 or more
chances. "You" is your latest 200 chances (50 rounds for a play counted by the minute), so practice shows.

**Against a team (28 Dec).** `PlaysService::against(your spec, their specs)`: your plays for the team in front of you, on each comp's page
(`plays-against`) and on the app's This game (`POST /api/coach/against`, asked once a matchup). From 3,537 rounds: **who you face decides which
plays come up** (chances to kick a control: Balance Druid 3.0 a round, Discipline Priest 0.2), while how often stronger players make one mostly
follows the play (their control on a healer is 48 to 54% whoever the healer is). Kicks differ most (Fire Mage 37%, Restoration Druid 14%), but
that mixes in who has which kick, so the page quotes the play's own rate. `data/plays/shared/enemy-cues.json` holds what each spec brings;
scripts: `E:/MindCollector/research/players/before/` (study.php K 8 OUT, ana.py, write_cues.py). WoW's log names the enemy team only as the
gates open, so This game can't show it in the prep room.

**Left out, and why.** Mass Dispel on Ice Block and Deathmark into a defensive need the defensive uptimes, which `RoundSlim` drops; adding them
recuts every player's copies on the server. Pain Suppression's numbers are an early sign (44 weaker players), and Assassination has 19 weaker players.

## From Chriso's first night with it (2027-01-02)

Notes on six games from 1 and 2 January, and what changed:

- "Hard to understand": the cooldown's rows now sit under a plain heading, **"Crowd control during cooldowns"** (Chriso's
  wording), with the cooldown's name under it, and the missed icon says what was missing ("No stun"). A spec whose list
  also holds something else (Kingsbane with Deathmark) reads "During your cooldowns".
- **Name a play by what happened, in full words**, never as an order in shorthand: "Healer in crowd control", "Crowd
  control kicked", "Pain Suppression during their cooldowns", not "Lock their healer", "Kick their control", "Save Pain
  Suppression". The names are the `title`s in `data/plays/*.json`.
- A 90-second loss had one line on Improve. `PlaysService::missed()` adds the main cooldown never pressed (alive 45
  seconds or more, with how often it was tried while locked) and, at your death, the defensives that fit the damage
  (`DefensiveFit`) and were ready or pressed in the last 12 seconds. The Medallion counts only after 3 of the last 10
  seconds crowd controlled.
- "Is a low count because I was snared or crowd controlled?" The count is already per minute free to act, so crowd control
  is out of it; a snare is not. The tile now gives the presses lost to range, line of sight and facing.
- They read the two or three plays as a pick of the most important. They are all a spec has. More plays behind a scroller,
  perhaps paid, is an idea to talk through, not a decision.

**Basics is drawn the same way** (`GameBasicsService` adds `short`, `cells`, `bars` and the like beside the sentences,
`desktop.partials.basics`): a column for each go, tiles against the usual for the spec, and the sentences folded under "What
these mean". **Tooltips** (`App\Support\CardTips`, `desktop.partials.tips`): an icon names its ability in `data-sp`, and the
page carries the text of the ones on it (about 90, 17 KB), so a hover asks the server for nothing. `SpellTips::plain()`
makes the descriptions fit to read.
