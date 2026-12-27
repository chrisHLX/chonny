# What better players do, whatever they play (28 Dec 2026)

Chriso's question: look at the player, not the matchup. Teams are matched at about the same rating, so win
rates by comp sit near 50%. What does a good player do that a weaker one doesn't, and how does each spec
express it against different comps? (`VISION.md`, "Skill is a habit, expressed through a spec, against a comp".)

## Method

- 4,305 uploaded rounds (the 13 Dec copy): 5,545 players after dropping skirmishes, very short rounds and rounds
  with untranslated spell names. Blizzard histories looked up for all but the Chinese realms.
- **Strong:** a Gladiator season on the account, or a best 3v3 of 2400+ (2,575 players). **Weaker:** best 3v3 under
  1800 and never Gladiator (679). Middle 1,205; unknown 1,086, left out.
- Each player counts once, ranked within their own spec. The enemy team's and teammates' level is held fixed.
  Everything is repeated in two halves of the players.
- "Points" are places out of 100 in the spec's ranking for each 600 of rating.

## 1. Habits that mark better players, in both halves

| Habit | DPS | Healers |
|---|---|---|
| Goes with your control on their healer | +4.5 ±0.6 | +2.9 ±0.9 |
| Damage (healing) a free minute | +4.6 ±0.5 | +2.3 ±0.7 |
| Active time | +3.7 ±0.6 | +3.9 ±0.9 |
| Kicks a minute | +3.6 ±0.5 | not tested |
| Priority casts stopped | +3.4 ±0.6 | not tested |
| Control landed a minute | +3.3 ±0.6 | +2.4 ±0.9 |
| Control not wasted on a target already locked or immune | +1.9 ±0.5 | no difference |
| Enemy goes answered with a defensive | +1.8 ±0.6 | +2.8 ±0.9 |

± is one standard error. In plain numbers, strong against weaker DPS: 0.53 kicks a free minute against 0.34;
control on the enemy healer in 62% of goes against 53%; 2.0 controls landed a minute against 1.5 (higher in all
18 specs with enough players); 4% of controls wasted against 7%. These are the player's own: split a player's games
in two and they repeat (control landed 0.84, active time 0.72, goes with control 0.66, kicks 0.62, for DPS).

The differences are real but small. No single habit sorts players on its own.

## 2. Measures that don't mark better players here

- **Defensives pressed outside enemy goes:** DPS +0.1 ±0.6, healers -1.6 ±0.9 (better healers do it slightly more, if
  anything). Winners don't do it less either. `ImprovementService::PRIORITY` ranks it fourth.
- **Speed of the first defensive in an enemy go,** and **trinket speed:** no difference.
- **Total time locked out:** DPS -0.2 ±0.5, healers +1.0 ±0.9.

## 3. Time locked out decides games, but the enemy sets most of it

The healer who was locked out less won 67% of games (4,055), the strongest link with winning here. But a
better healer isn't locked out measurably less against the same comp, while a **stronger enemy team** locks you out
clearly more: healers -5.7 ±1.3 points, DPS -4.9 ±0.8. So the raw number mostly describes who you played.
What a player controls is one level down.

## 4. The worked example: a Priest avoiding control

Priests with Phase Shift, on control aimed at them while Fade was ready. "In time" is pressed within the last second.

| Fade in time (Discipline and Holy) | Strong | Weaker | By chance |
|---|---|---|---|
| **Cast control** (Polymorph, Fear, Cyclone, Hex, Sleep Walk...) | **25%** (202 players) | **9%** (61) | 0.001 |
| Instant control (stuns, silences...) | 5% (293) | 2% (69) | 0.17 |

- Both halves agree on cast control: 25% against 11%, and 25% against 7%.
- The gap is widest against high-control comps: 27% against 8% (19 weaker players), and 21% against 10% in low-control ones.
- **Phase Shift** is taken by 92% of strong Discs and 72% of weaker ones; against high-control comps 91% and 64%.
- Part of the gap is pressing Fade more: 1.1 a free minute against 0.7. Over all control, strong and weaker Discs both
  Fade in time about twice as often as their own rate gives by chance (11.8% against 5.8%, 5.9% against 3.2%).
- Fade works only in the last second: 11-14% of control lands then; pressed 1-1.6 s early, 89% does.
- **Not settled.** Most players have only a few chances. With 8 or more chances each it is 18% against 15%, on 35 and
  12 players. Strong and middle players are level (25%, 23%), so it looks like something you need, not what lifts a
  strong player further. Games with a timed Fade weren't won more often by the same player (+1.4 points, -4.6 to +7.3).

**Other specs' tools**, found by which press made control fail: Verdant Embrace (33% landed against 91% expected) and
Deep Breath for Preservation, Vengeful Retreat for Demon Hunters, Bladestorm and Spell Reflection for Arms, Nether Ward for Warlocks,
Cloak of Shadows for Rogues. Pooled over every spec, better players do **not** dodge more with them. Weaker
Preservation Evokers dodged more (17% against 10%, 21 weaker players). Each spec has to be read on its own.

**Do priests change talents for the comp?** Not visibly: 38 stronger Discs were seen against both high- and
low-control comps, and almost none changed anything.

## Big cooldowns, rotation and sight (later on 28 Dec)

Same levels, same rules. "Equal opponents" holds the enemy's and teammates' level fixed.

**A damage dealer's main cooldown** (one named cooldown per spec, first 8 s after the press; 1,442 strong, 327 weaker players):

| | Strong | Weaker | Equal opponents | Kill within 15 s, same player and stage of game |
|---|---|---|---|---|
| Enemy healer locked 2 s+ | 44% | 32% | +7 points | +4.9 points |
| Target stunned 2 s+ | 29% | 19% | +5 | +0.9 (not clear) |
| Healer's trinket used in last 2 min | 34% | 29% | +4 | +6.4 |
| With the other damage dealer's main cooldown (6 s) | 29% | 26% | +3 (not clear) | +3.7 |
| Into a defensive | 17% | 18% | -2 (not clear) | -1.6 |

Both halves of the players agree on the first two. Nobody holds the cooldown once it is ready. Pressing into an immunity goes with fewer
kills (-8.6), being locked yourself -3.4, trading into theirs -2.3. Kill links are associations.

**Which enemy cooldown a Disc saves for.** Danger = someone on the Disc's team under 35% within 12 s of an enemy's main cooldown. It differs by
spec (p < 0.001; rank correlation 0.6 between two halves of the players): Balance 58%, Survival 47%, Affliction 45%, Windwalker 44%,
Assassination 43%, down to Feral 21%. Strong Discs press Pain Suppression on 32% of the dangerous ones and 23% of the rest; weaker Discs 28%
and 28%. A lead: 44 weaker Discs, and falling health decides both the danger and the press. Otherwise their answers to a burst look alike.

**Disc rotation** (176 strong, 43 weaker). Damage casts a free minute 10.4 against 6.8 (+2.1 against equal opponents), Mind Blast 1.4 against 0.9,
all casts 36 against 27, Atonement healing +41%. The Atonement share of healing is the same (21%, 20%).
**Empowered Penances are not where the levels differ:** on enemy Penances in the raw logs, at least one of Harsh Discipline, Power of the Dark
Side or Archangel was up 61% (71 strong) and 62% (22 weaker). True beginners are missing: 15 Discs have never been above 1400.

**Line of sight can be read from raw logs** (positions over `data/arena-layouts`). Check: 97% of control casts that finished on the Disc
began in sight. Sight broke during about 7% of cast control aimed at strong Discs, 7% weaker (16 players); 8% also broke on casts finished on
someone else, so this is an upper bound. No gap between levels. Unfinished casts carry no target.

## Assassination: Deathmark (later on 28 Dec)

88 strong and 19 weaker Rogues, so weaker figures are rough. "Same player" compares a player's own Deathmarks with and without the play, at
the same stage of the game and starting health of the target.

| | Strong | Weaker | Same player: target's lowest health in 12 s | Kill |
|---|---|---|---|---|
| Healer locked 2 s+ in the first 8 s | 50% | 24% | -10.7 | +6 points |
| Garrote silence on the healer (85% out of Vanish or stealth, about 6 s in) | 22% | 7% | -7.4 | +13 (not clear) |
| Kingsbane within 5 s, when off cooldown | 80% | 77% | -11.5 (all presses) | +6.6 |
| Into a real defensive | 17% | 24% | +6.5 | -7.6 |
| Target stunned at the press | 44% | 19% | +2.6 (not clear) | none |
| Smoke Bomb with it | 20% | 32% | -7.1 | none |

The first two hold in both halves of the players. Rogues' own control is on the healer about as often at any level (32%, 23%, not clear); a partner's is the
bigger gap (46%, 30%). Presses a minute do not differ against equal opponents.

**Who drops lowest to a main cooldown** (all damage specs, same starting health and stage; two halves of players agree, rank correlation 0.71):
Assassination 42%, Fire 41%, Frost Mage, Unholy and Beast Mastery 40% at the top; Feral 18%, Restoration Shaman 21%, Elemental, Enhancement and Demonology 23% at
the bottom. Kill rate by target is too noisy to rank (0.11). Deathmark alone agrees only partly (0.43).

## Limits

- Stored rounds have no cast starts and only new ones have positions, so sight needs the raw logs (see above).
- History is read as it is now, and best 3v3 is per character, so an alt can look weaker than its player.
- Many things were compared. Trust what holds in both halves; treat single-spec, single-comp lines as leads.
- These describe better players. They don't show that copying the habit raises a rating.

## Faults found on the way

1. **Cosmetic Polymorphs and Hexes aren't counted as control.** `crowdControl()` knows only 118 and 51514. In the raw
   logs 1,049 of 3,677 Polymorph aura lines are other versions (161354, 61305, 28271, 28272, 391622, 460392, 277787, 277792,
   161353, 61721), and 99 of 956 Hex lines (210873, 269352, 211015). Time locked out, control on the healer and moments
   all miss them. This study left out casters whose Polymorph or Hex never registered.
2. **864 of 3,596 stored rounds from October and November keep Chinese or Korean spell names** in the research export,
   so counts by spell name left those players out. The local `spell_name_translations` table is empty.

Scripts: `E:/MindCollector/research/players/` (run order in its README). Outputs name no players.
