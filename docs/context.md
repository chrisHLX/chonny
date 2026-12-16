# Context: what was said and done outside the games (2026-12-16)

**Status: Blizzard's posts are built and running, the rest is planned.** Built on 2026-12-16:
- `context:refresh` on Chriso's PC, Mondays and Thursdays (`docs/automation.md`, "The context check");
- the entries in `data/context/` (their shape is in `data/context/README.md`);
- "From Blizzard" on `/wow/updates`.

Still planned:
- event markers on Forever prices;
- context on spell, spec and game pages;
- creators' strategy.

When a part is built, say so here and in `docs/README.md`.

## The idea

MindCollector reads three kinds of knowledge today, and this adds a fourth:

| Kind | What it is | Where it lives |
|---|---|---|
| **Played games** | Players' own arena games, and their Forever Auction House scans | The archive, `wow_rounds`, `forever_prices_daily` |
| **Game data** | Spells, talents and items, straight from the game files | `spells` and the import (`spell-acquisition-model.md`), `spell_changes`, `/wow/updates` |
| **What we know** | The arena model, the Brain, Claude's own knowledge | `arena-structure.md`, `data/brain/brain.md` |
| **Context (new)** | What Blizzard announced and changed, and what good players and teachers say, each **dated** | This doc |

**Each item of context is dated and tagged**, so it can be laid on the same timeline as games, spell changes and
prices. That is what makes it more than a news feed. Some examples:
- A Forever herb's price chart shows the hotfix that changed the elixir recipes that use the herb.
- A game played on build X shows the hotfix that went live the day before.
- A spec's page shows what Blizzard said about its rework.

Context is kept apart from the data on purpose. Data comes from the game or from players' logs. Context is what
people said, so it is shown as what was said, with who said it and when, never blended into a measurement.

## What it holds

One **entry** per post or article:
- source, link, author, and the date it was published;
- the kind of author: Blizzard (blue post, patch notes, hotfixes), a news site, or a player or teacher;
- the game it is about: retail or Forever;
- the patch or build;
- a summary in our own words, plus any short quotes.

Each entry gives some dated **facts** that can be checked, each tagged with what it is about (class, spec, spell,
item, raid, event):
- "Forever, 2026-12-15: health and damage of Barrow Deeps and Hyjal Summit bosses reduced."
- "12.2 PTR: new gathering reagents."
- "Forever, date: Elixir X now needs 1 Herb Y, was 3."

Tags use our own ids (Blizzard's spell id, item id), so a fact joins the spell's page, the item's price
history and the games on that build.

## Sources found (checked 2026-12-16)

| Source | Readable by a machine? | Holds |
|---|---|---|
| Wowhead blue tracker (`wowhead.com/blue-tracker?rss`) | Yes, RSS | Every Blizzard forum and news post, retail and Forever: hotfixes, PTR notes, known issues |
| Wowhead news (`wowhead.com/news/rss/all`) | Yes, RSS | News with dates, including Forever (raid nerfs, the consumable issue, item buffs) |
| MMO-Champion (`mmo-champion.com/external.php?do=rss&type=newcontent&sectionid=1`) | Yes, RSS | Blizzard's posts reposted with their formatting: "Forever Class Tuning and Hotfixes", "Forever Raid Items Update Incoming" |
| Blizzard news (`worldofwarcraft.blizzard.com/en-us/news`) | HTML only | The original posts; the feeds above link to them |
| Blizzard forums blue tracker | Not found in a form we could read yet | |
| Creators: streams, Skill Capped, YouTube | By hand at first | Strategy: "Kalvish plays this comp this way". They follow `docs/arena/synthesis-process.md` |

**Blizzard's wording is the source.** A news site's title is a pointer to the Blizzard post, and the facts are
taken from the Blizzard post.

## How we show it

- **Our own words and a link, not copies.** This is the same rule as `synthesis-process.md` step 1:
  - no other site's article or post is copied onto ours;
  - Blizzard's change lists become our own structured list. Each line links to our spell or item page and gives
    the numbers from our data where we have them (`/wow/updates` already shows a spell's old and new tooltip
    numbers). That says more than a repost.
- **Context sits next to a measurement, and never claims to explain it.** A price marker reads "Elixir recipes
  changed (Blizzard, 12 Dec)", never "this is why herbs fell". Whether an event moved a price is a question to
  test, with numbers (rule 33 in spirit, and "Validation is part of the product" in `VISION.md`). Chriso's friend's
  idea makes a good first test case: "the elixir recipe change halved some herb prices when the raid came out".
  Several things happened that week:
  - the raids opened (9 Dec);
  - the bosses were nerfed;
  - Blizzard acknowledged the consumables problem.

  The test is whether the herbs used in the changed recipes fell further than the herbs that weren't.

## Where it would show

1. **The news page.** `/wow/updates` today lists our own spell data changes. Blizzard's posts would go beside
   them:
   - each Blizzard post as a dated entry, with our summary and its facts;
   - retail and Forever kept apart.
2. **Forever prices.** Event markers on an item's day-by-day chart, from facts tagged with that item, or with a
   recipe or raid that uses it.
3. **Spells and specs.** "What Blizzard said" on a spell or spec page, from its tagged facts.
4. **Games.** A game's build, and the hotfixes and changes since the build before.
5. **Later, the Brain and guides.** Creator strategy goes through `synthesis-process.md` and keeps its own rules.

## How it runs

- **Every 3 or 4 days** (Monday and Thursday). It runs from Task Scheduler on Chriso's PC, like
  the weekly spell check (`docs/automation.md`).
- **Each run:**
  1. reads the feeds;
  2. keeps the posts it hasn't seen;
  3. reads each new Blizzard post;
  4. writes the entry and its facts;
  5. sends them to the site.

  Step 3 is the part that needs judgement: Claude Code (`claude -p`) on the PC reads each post (see "Decided"
  below).
- **It emails what it added**, as the spell check does, and the daily check warns if it hasn't run for a week.

## Decided (2026-12-16, Chriso)

- **Claude Code reads the posts** (`claude -p`, Sonnet, no tools, a JSON schema), on the PC, as part of the run.
  - It is the best at keeping numbers exact and naming the abilities, so facts can link to our spells.
  - It runs on Chriso's plan, so the PC must be on.
- **The library is a folder in this repo**, `data/context/`: one JSON file per entry, committed and deployed like
  the spell data, and read by the site with no table. It can move to its own repo later without changing its
  shape.
- **The news page came first.** Next: markers on Forever prices, starting with the herb test above.

## How it was built, and why

- **Blizzard's words are read from Blizzard.**
  - The feeds only find posts. MMO-Champion's articles link the originals and are where Forever's posts show
    up; Wowhead's tracker is mostly retail.
  - Only the US forums are read, since the EU forums repeat the same posts under other ids.
  - A forum topic whose first post isn't by staff (a player's thread with a blue reply) is passed over.
- **Blizzard edits posts.** One Forever hotfix article ran from 11 to 15 December under one id, retitled each
  day, and "Known Issues - Updated" topics grow the same way.
  - Each post's text is hashed. A changed post is read again, and only its new lines go to the reader, as an
    entry of their own (`update: true`).
  - The last text read is kept in `storage/app/context-snapshots/` on the PC, not in git.
- **Some posts are up twice**, as a news article and as a forum topic, sometimes with the article as a short
  teaser. A post is dropped as a copy when its title matches within three days, or when most of the shorter
  post's lines are in the other. The longer copy is kept.
- **The title filter is cheap and loose.** A post that passes it but holds nothing for retail or Forever
  players is read once, judged "not relevant" by the reader, and remembered in `seen.json`.
- **The first read** (2026-12-16) checked against MMO-Champion's copy of Forever Class Tuning: every number
  matched (Oath of Light 600, was 345; Illumination 70%, was 50%; Soul Warding 60%, was 15%).

- **Running lists are read whole.** The first read of Forever's hotfix article (back to 5 November) kept only
  11–15 December. The reader is now told to cover every day, and each fact carries its own `date` when the post
  dates it.

## What the first read found (2026-12-16)

- **The recipe change is real.** Blizzard's Forever hotfixes of 11 December cut the herbs in flasks, elixirs and
  potions. For example:
  - Flask of the Titans: 20 Gromsblood, was 30;
  - Flask of Distilled Wisdom and Flask of Supreme Power: 20 Dreamfoil, was 30;
  - Major Mana Potion: 2 Dreamfoil, was 3.

  Elixirs that lasted 30 minutes were also lengthened to an hour. Whether this moved herb prices is the first
  marker test.
- **The raids opened on 11 December** (Chriso, who played it). Blizzard's forum topic "World of Warcraft: Forever
  Raids Now Live!" is dated 3 December (edited on 9 December), but nothing opened then. Its two facts carry
  `date: 2026-12-11` and a `note` saying they were dated by hand.
  - **A post's date is not always the event's date.** Where someone who was there says otherwise, they win; the
    entry keeps the post's date and the facts get the real one.

## The first test: the herbs (2026-12-16, US Horde)

The idea being tested was that "herb prices fell by half when the raid came out, and the elixir recipe change is a
reason". On our scans it holds for several herbs. There are no scans on the 11th itself, so the comparison is the
10th against the 12th, from the day-by-day history:

- **Herbs climbed all week before the raids.** From 1 to 10 December:
  - Sungrass 0.17 to 0.58g;
  - Golden Sansam 0.19 to 0.50g;
  - Arthas' Tears 0.25 to 0.70g;
  - Gromsblood 0.43 to 0.93g.
- **The day the raids opened, the herbs whose recipes were cut fell by about half.**
  - From the 10th to the 12th: Sungrass −69%, Death Lotus −63%, Golden Sansam −56%, Arthas' Tears −51%,
    Icecap −46%.
  - Listings roughly doubled (Sungrass 4,773 to 9,220; Arthas' Tears 2,514 to 5,436).
- **The raid herbs with no cut went the other way.** Demonsage went from 0.60 to 2.19g and Marefoil from 0.70 to
  1.88g by the 15th. That is the closest thing to a control: the same raid opening, no recipe cut, and the price
  rose.
- **The flask herbs fell less and came back.** Gromsblood fell 25% and Dreamfoil 12%, and by the 15th both were
  near their pre-raid highs. Flasks were cut from 30 to 20 of each, but raiders drink them every week.
- **Three things happened on one day:**
  - the raids opened;
  - the recipes were cut;
  - the supply crates gave more raiding herbs.

  Sellers also unloaded what they had stockpiled for the raids. One market's prices can't fully separate these.
  The uncut raid herbs rising while the cut ones fell is the best sign that the recipe change mattered.
- `forever:event-prices 2026-12-11` compares the named reagents against all the other Alchemy reagents. That
  mixes raid herbs with vendor goods, so its group medians (−9% named, −17% not named, 4 days each side) say less
  than the herb-by-herb list above.

## On Forever prices (built 2026-12-16)

- **In the app, not the addon (Chriso, 2026-12-16).** "They dont need to be in the addon ... not loaded into
  wow memory." A first build put them in Market.lua for the addon's Day by day list; it was taken back the same
  day, before any app version carried it. The addon and Market.lua carry none of this.
  - `GET /api/forever/context` (`ForeverContextController`, public, an ETag so an unchanged copy answers 304)
    gives the Forever posts, newest first, from `ContextLibrary::forApp`: each with only its Forever facts, and
    each fact with its day `d` (its own date, else the post's), `keys` (the names it mentions, lowercased, curly
    apostrophes straightened) and `every` (a raid opening announced: about raid, change new, in an
    `announcement` post. A hotfix to a raid quest is not one).
  - The app (`ForeverContext`) fetches it at most once an hour while a page that shows it is open, and keeps a
    copy in `context.json` beside its settings, so it shows offline.
  - **From Blizzard**, a tab on the Forever side: the posts, each one's changes by day (a running hotfix list)
    or by what they're about. A change naming an item you've looked at links to that item's page.
  - **An item's page in Looked at**: a blue dashed line on the price chart on each day Blizzard changed
    something about it, and "What Blizzard changed" under the chart: the facts naming it, and the raid opening
    (one line a post a day), newest first, each linking its post.
  - Check it without the window: `MindCollector.exe --context-pages SAVEDVARIABLES OUTDIR [SERVER]` writes the
    overview, the longest post and the item Blizzard said most about as HTML, with `MINDCOLLECTOR_DATA` set.
    On Chriso's data (2026-12-16): 5 posts, 328 facts; Dreamfoil 9 facts, Gromsblood 6, Crystal Vial 5.
- **On the website: Crafting Profits (2026-12-16, Chriso picked it over a menu page or item price pages).**
  A craft whose product or recipe a Forever fact names shows a blue "Blizzard changed it <day>" tag, and
  opened, what changed with a link to the post (`ContextLibrary::foreverByName`, matched by `nameKey`). A
  filter shows only those crafts. Raid openings are not added to every craft there. On Chriso's local data
  (Horde, to 20 Nov): 53 crafts.
- **The test, `forever:event-prices <date>`** (reads only). It splits the items one day's facts name (a
  recipe's reagents) from the other reagents of the same profession (Alchemy by default), and compares each
  item's usual price and listings over the days before and after. The day itself is left out.
  - If the named items moved and the others didn't, the change is the likelier cause. If both moved, something
    else moved them too.
  - It is a comparison, not a verdict.

## Not built yet

- **Context on spell, spec and game pages**: a spell's "what Blizzard said", and a game's build with the hotfixes
  since.
- **Creators' strategy** (Kalvish, Skill Capped), through `docs/arena/synthesis-process.md`.
- **Older posts**, from before the feeds' window: read them one at a time with `--url`.