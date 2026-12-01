# Tools on the data

How MindCollector's tools read players' games: the idea, where the code sits, the tools built so far,
and what a new tool has to handle. Started 2026-12-01.

Read the idea section for why it works this way, "Adding a tool" before writing one, and "What the
first comparison taught" before trusting any comparison.

## The idea

Players own the games they record. Tools read them. The two are separate: anyone could build a tool,
and the data stays the players' (`VISION.md`, "Data and the tools that read it").

**A comparison runs both ways, and the person running it picks what's compared.** A 1900 Priest can
read a Gladiator Priest's games, and a Gladiator can read a 1900 Priest's to give them feedback. The
tool doesn't choose. That two-way use is why uploading matters: a player's own games are only useful
when there's something to set them against, and every upload is something for someone else.

**A tool never picks its own games.** The person running it picks a set of games for each side,
because a set can skew a read. A Disc Priest beside a Feral purges more than one beside a Hunter, so
comparing them on purges compares the comps. The first comparison showed exactly this (below).

Chriso's picture of how it looks (2026-12-01): each tool is a box in a window. Open it, add games to
each side (filters first, then tick rounds off by hand), and run it. Before the result, each side shows
what it holds: how many rounds, which comps, which brackets, what rating.

## Two kinds of tool: gatherers and readers

To the question "do we need tools that gather different kinds of games?": yes, they're half the system.

- **A gatherer builds a game set.** Today that's the filters on `GameSet`: a character, spec, bracket,
  teammates' specs, opponents' specs, team MMR, dates, and rounds left out or named by hand.
- **A reader runs on one or more game sets** and says what it found. The compare tool is the first.

**Built: the same situation as mine** (`SameSituation`, `wow:compare --match`, 2026-12-01). It keeps
only the situations both players played, and inside each one pairs their rounds one to one, closest
team MMR first, so each side has the same number of rounds of each situation at as near the same
rating as the games allow. What has to match is chosen:

| `--match=` | A situation is |
|---|---|
| `teammates` | the same teammate specs |
| `teammate-classes` | the same teammate classes |
| `opponents` | the same opponent specs |
| `opponent-classes` | the same opponent classes |
| `opponent-dps` | the same opponent classes, their healer left out |

Combine them with commas; `--mmr-gap=N` keeps only pairs within N team MMR. The stricter the match, the
fewer rounds survive, so it always reports what it kept from how many, in how many situations, and how
far apart the paired rounds were. A match nothing survives is an error, never an empty read.

**What matching showed: trust the differences that survive every fair match.** Skylake against
Vampembrace, Disc, 3v3, effects dispelled or purged and two presses, a free minute:

| Matched on | Rounds a side | Team MMR | Dispelled or purged | Shadow Word: Pain | Power Infusion |
|---|---|---|---|---|---|
| Nothing | 265 / 38 | 2121 / 1978 | 1.41 / 3.03 | 4.21 / 2.74 | 1.44 / 0.66 |
| `teammates` | 14 | 2126 / 2001 | 1.61 / 3.83 | 4.28 / 2.52 | 1.52 / 0.68 |
| `teammate-classes,opponent-dps` | 12 | 2106 / 1991 | 1.12 / 0.51 | 4.13 / 2.79 | 1.19 / 0.80 |
| `opponent-dps` | 32 | 2078 / 1978 | 1.57 / 1.87 | 4.35 / 2.80 | 1.38 / 0.73 |
| `opponent-dps`, `--mmr-gap=50` | 13 | 1999 / 1998 | 1.05 / 2.02 | 4.35 / 2.70 | 1.43 / 0.75 |

Dispels swing from twice as many to half as many depending on the match: they belong to the
situation. Shadow Word: Pain and Power Infusion hold under every match, even at the same rating, so
those are the player. All of these sets are small, so treat it as a difference to look at in the
games, not a verdict. A reader that runs the comparison under several matches and marks which
differences hold would make this automatic; not built.

Gatherers worth building next, each a way of making two sides fair or finding the games worth reading:

- **Games against a comp**, across every player who shared theirs: "Disc Priest against Rogue Mage".
- **The highest-rated games of a spec** in the shared pool.
- **Games where something happened**: a go landed on the healer, a kill inside a minute, a trinket
  pressed under 40% health. Built from what `RoundAnalysisService` already measures.

A set should be something a person can save, name and reuse with any reader, and later share. That's
not built yet: today a set is the filters on one command line.

## Where it sits in the code

| Piece | Where |
|---|---|
| A game set: which rounds, picked how | `app/Tools/GameSet.php` (reads `arena_round_players`, so building a set decodes no payloads) |
| What a tool is | `app/Tools/Tool.php`: a name, how many sets it reads, and `run()` returning data, not HTML |
| What a gatherer is | `app/Tools/Gatherer.php`: takes game sets, returns narrower ones and a report of what it kept |
| The same situation as mine | `app/Tools/SameSituation.php`, run by `wow:compare --match` |
| Compare two players | `app/Tools/CompareTool.php`, run by `wow:compare`; tests in `tests/Feature/CompareToolTest.php` |

There's no page yet. A page would show the tools as boxes, gather each side's games, and draw what
`run()` returns. The command is the same thing on one line:

```bash
php -d memory_limit=2G artisan wow:compare Skylake Vampembrace --bracket=3v3
php -d memory_limit=2G artisan wow:compare Skylake Vampembrace --bracket=3v3 --with=feral --list
php -d memory_limit=2G artisan wow:compare Skylake Vampembrace --bracket=3v3 --exclude=512 --exclude=513
php -d memory_limit=2G artisan wow:compare Skylake Vampembrace --bracket=3v3 --match=opponent-dps --mmr-gap=100 --list
```

The filters apply to both players. `--list` prints each player's rounds with their comps, so you can
see what a set holds and leave rounds out with `--exclude`. `--json` prints what a page would draw.

## The compare tool

Two players of one spec side by side: what they pressed a minute free to act (the Classes page's
measure, so time spent crowd-controlled doesn't count against anyone), healing and damage by spell,
gear, PvP talents, defensives by spell, deaths, and who each played with and against. The spec is the
one asked for, or the first player's most played.

It says nothing about who is better. It shows differences, and cautions that name what could skew
them: a small sample (under 30 rounds), mixed brackets, mostly different teammates, or team MMR
medians 150 or more apart.

## What the first comparison taught (2026-12-01)

Skylake (Chriso's Disc Priest, 265 rounds from his own log) against Vampembrace (a Disc Priest met in
Crawlordx's games, 38 rounds, none from his own log), 3v3.

1. **Pick the games.** The first run mixed Skylake's Shuffle, 2v2 and 18 rounds on another spec with
   Vampembrace's 3v3. Over all their 3v3 rounds, Vampembrace removed twice as many effects a free
   minute (3.03 against 1.41). With only rounds beside a Feral on both sides (53 and 17), it's 1.07
   against 1.03, so the gap came from the comps and opponents, not the Priest. 12 of his 38 rounds were
   with a Rogue and Fire Mage: he was on the other team.
2. **Counts mislead.** Read as one "pressed when needed" share, Skylake's defensives looked worse (39%
   against 53%). Almost all of it was Fade, which he presses about twice a round at full health (Phase
   Shift, dodging crowd control). Without Fade and the Medallion the two were level (46% and 45%). So
   the tool lists defensives by spell and never as one share. A count is not a fault (the three
   questions, `match-review.md`).
3. **One button, two names.** The log names Flash Heal and Shadow Mend separately. Spell 1252217 says
   "Flash Heal is upgraded to Shadow Mend", a proc from Shadow Word: Pain damage (1252215). Skylake's
   0.37 + 1.14 a minute was Vampembrace's 1.52 under one name. `CompareTool::SAME_BUTTON` counts them
   once. Add a line there only with the spell id that shows it's one button.
4. **Whose games are these?** Every Vampembrace round came from someone else's log. Answered in
   "Recordings, ownership and credits", below: they're Crawlordx's recordings.

What held with the comp matched: Skylake keeps Shadow Word: Pain up more (4.1 against 2.9 presses a
free minute, 31% of his damage against 14%) and presses Power Infusion more often (1.4 against 0.8). He
also played about 190 team MMR higher with 13 more item levels, so none of it says why.

## Recordings, ownership and credits (decided 2026-12-01)

**The point is the matches, not the other players.** A player can do whatever they want with the
games they record, the other five players in them included: download them, keep them, trade them.
Warcraft Logs already publishes logs with every player named, so this has precedent. (This replaces
an earlier idea that other players stay anonymous until they claim their character.)

**A match can have several recordings.** A combat log is written by one player's game client, so each
log sees the match from one seat: its own buffs and casts in full, others' less, and nothing out of
range. When teammates or opponents both record a match, those are two recordings of one match, not
copies, and together they show more than either does.

**You own your recordings.** The log itself says whose client wrote it (the `logger` mark on a player
in the stored round). That's the line between a recorder and anyone holding a copy:

- **Recorded by you:** your character is the logger. You earn from it.
- **Holding someone else's recording** (bought, traded, copied): you can do anything with it, but it
  earns you nothing on MindCollector, whoever uploads it.

**Copies can't be stopped, and don't need to be.** Once raw games leave MindCollector they can be
copied and resold, and nothing (DRM, a token, terms) prevents that. What MindCollector controls is
its own ledger: credits follow the recorder, never the uploader, so reselling a copy here earns the
reseller nothing. What's worth paying for can't be resold anyway: fresh games that keep coming while
the player keeps playing, games verified as genuine, and reads (a tool run on games without handing
the files over).

**When a read pays, and who it pays:**

- A tool reads **the match**, once, however many recordings it has, so nobody pays twice for one game.
  (`GameSet` already counts a match stored twice as one.)
- The credits from that read are **split between everyone who recorded the match**.
- A later recording takes nothing back from an earlier one: credits already earned stay, and future
  reads are shared.
- **A second recording verifies the game.** Two independent logs of one match are very hard to fake,
  so it's worth more, and confirming a game can earn a small reward of its own.

**A way in for new players.** When someone joins, their games may already be there, recorded by people
they played with or against: "38 of your games are already here". They see value before uploading,
and recording their own copies earns them a share from then on.

**Not built yet.** The server stores a round once per uploader (`CoachUploadController`, keyed by
user and match id), so the same match from two players is two rows with nothing joining them. Credits
split by match need a match identity across uploaders first, and that's the first thing to build for
this. Before credits buy anything with real-money value, check Blizzard's terms on selling game data;
credits that stay inside MindCollector are the safer start.

## Adding a tool

- Implement `Tool`. Take `GameSet`s; never query rounds the person didn't pick.
- Return data, not HTML, so a command and a page draw the same result. Give every number its count.
- Say what could skew the read, as `CompareTool::cautions()` does.
- Measure the way the rest of the site does: rates per minute free to act, presses over
  `ClassLibraryService::FASTEST_PRESS` left out (the game cast them, not the player), defensives
  through the three questions.
- Merge talent and proc variants of one button with their spell id as the evidence.
- A feature test that stores rounds through `ArenaRound::create` (the indexer fills
  `arena_round_players`), as `CompareToolTest` does.

## Open questions

- **Credits.** Free on your own games, paid on others', split between a match's recorders (above).
  Not built; `CreditService` exists. How much a read costs, and the share MindCollector keeps, are
  open.
- **What sharing promises.** A player can stop sharing and delete a game; it then leaves every future
  read and the pooled figures are rebuilt without it. A read someone already ran can't be undone, and
  the sharing screen should say so.
- **Tools built by others** need a published format, permissions (a tool reads only the sets it was
  handed) and somewhere safe to run. The first release has MindCollector's own tools only.
- **Filters for each side.** The command applies one set of filters to both players. A page should let
  each side be gathered on its own.
- **Saved sets**, and the page with tools as boxes.
