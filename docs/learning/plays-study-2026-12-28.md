# The plays study: every spec (28 Dec 2026)

What stronger players do more often than weaker ones when the same chance comes up, for every spec. It sets the numbers in
`data/plays/{spec}.json`, which the Improve page and the game card's Improve tab read (`docs/plays.md`).

## Method

- The 13 Dec copy of uploaded rounds: 4,305 measured, of which **731 are the same round uploaded by a second player**. Those are dropped here.
  The player study earlier the same day (`population-findings-2026-12-28-players.md`) still counted them twice; the Discipline and
  Assassination figures move by 1 to 2 points without them.
- **Everyone in a round is measured, through the app's own code** (`PlaysService::measured()`), so app and study can't differ.
- Stronger = a Gladiator season, or 2400 in 3v3. Weaker = never 1800. A player counts once; one with many games is capped at 8 chances' weight.
- **General habit first, spec second.** For each kind of play the gap is averaged over all specs, then each spec's own gap is pulled towards that
  average by how little data it has. So a spec with few weaker players can still have a play, on the strength of the habit.
- **A play is kept** when: 8 or more stronger players and 55 or more chances (40 for dodging a cast); stronger players do it at least 12% of the time;
  the pulled gap is 4 points or more and at least 90% likely to be real; and the spec's own figures don't contradict it. Plays that are
  not a general habit (pairing a cooldown, going together, answering a go) need the spec's own numbers: 95%, and the same sign in both halves
  of the players. At most five a spec, plus casts a minute.
- The weaker figure is shown only with 8 or more weaker players and 20 or more chances.

## The general habits

Gap in points, stronger minus weaker. "Like for like" holds the bracket and the enemy team's rating fixed.

| Play | Raw | Like for like |
|---|---|---|
| Dispel the control off a partner | 26 | 17 ±5 |
| Drop Grounding Totem into the cast | 12 | 12 ±6 |
| Your own control on their healer in your cooldown | 12 | 10 ±2 |
| Your control on their healer in your team's goes | 8 | 9 ±1 |
| Dodge the cast (Fade, Reflect, Nether Ward, Retreat) | 9 | 9 ±3 |
| Their healer locked 2 s or more in your cooldown | 11 | 7 ±2 |
| Kick Polymorph, Fear, Cyclone, Hex | 9 | 6 ±1 |
| Save the external for the big cooldowns | 5 | 6 ±2 |
| Cooldown pressed into a stun | 7 | 5 ±1 |
| Healer's control in a partner's cooldown | 4 | 4 ±2 |
| Casts on enemies a minute (% of the stronger rate) | 22 | 11 ±2 |

**Not general habits:** pressing a second cooldown with the first (3 ±2), pressing together with a partner (3 ±2), a defensive when they go on you (2 ±2).
A few specs stand out alone: Havoc adding Essence Break to Metamorphosis (68% against 26%) and answering a go with Blur (62%, 29%), Fury going with a
partner (56%, 27%). **How often one spell is pressed** mostly fades like for like (15 to 4), so no new spec has such a play.

## Checked

- Dispels, by control: Holy Word: Chastise, Sigil of Misery and Blinding Sleet are never removed (about 740 of them, 2% at most), so they are not chances. Controls
  of 3 seconds or less (Mortal Coil, Binding Shot, Chaos Nova) are left out: removed a quarter of the time at any level.
- The log never shows a Seduction kicked or grounded (0 of 1,061), so it is not a chance for either.
- A cast Grounding Totem takes has no target in the log: 308 of 365 such casts had a totem down.

## Not covered, and weak spots

- **No plays:** Outlaw (3 stronger players), Augmentation (6), Blood, both Protections, and the specs never seen (Brewmaster, Vengeance, Guardian).
- **On the general habit alone** (under 5 weaker players): Demonology, Destruction, Devastation, Elemental, Enhancement and Survival. Frost Death Knight has 5.
- Doing it more is not proof that it wins. Stronger players leave most of these chances too.
- Range and line of sight are unknown, so some chances could not have been taken. That is true of both levels.

Scripts: `E:/MindCollector/research/players/plays/` (its README has the order).
