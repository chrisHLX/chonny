# MindCollector Auction House (WoW: Forever), formerly Observer

**Named MindCollector Auction House since 2026-11-22** (Chriso). Only the name shown changed: the
window title, the minimap button, the AddOns list, the app and the site. The folder, the `.toc` file,
`MindCollectorObserverDB`, the SavedVariables file and `/mco` keep "Observer", because renaming the
folder would orphan every player's saved scans, ledger and looks. Code and older docs still say Observer.

Remembers the items you look at, prices your professions' recipes, and tells you later what changed.
Items and professions only since 2026-11-10 (Chriso): talents, spells and players were noise, and
what was saved of them is dropped at the next login.

- **A look** is an item tooltip you hold up for 2.5 seconds or more (`/mco min` changes it), or an
  item you open in the auction house. Each look keeps where you were (auction, vendor, bags,
  profession, chat link...), the auction price last seen, how many you had, and a **guess** at why.
- **The guess** comes from your professions and the Forever recipe data in `Data.lua`: "for levelling
  Alchemy (you're 130)", "maybe selling (you have 40)", "a recipe for later", "planning a craft". It
  is a guess and says so. `/mco why <text>` (or the box in the window) keeps your real reason beside it.
- **Later**, when the auction house shows a new price for something you looked at a day or more
  before, it says so in chat if the price moved 10% or more: "Copper Bar: 12s when you looked on
  09 Nov, 18s now: up 50% in 7 days. You were probably for levelling Blacksmithing."
- **Professions:** for each of your professions, the recipes that give a point at your skill, in the
  game's colours (orange always, yellow and green less often), cheapest per skill point first. Cost
  is each reagent's cheapest auction listing you last saw, or your last full scan, or the vendor's
  price for vials, thread and spices. Click one for its reagents, what you have, the chance of a
  point, and what it makes. "Coming up" lists the next recipes within 30 points.
- **Every recipe, and what your other characters know** (2026-12-01, app 0.6.44; Chriso: "on my bank
  account ... I cant see what I need for a particular low level recipe", and "track what recipes we
  know on each character so that when we are on bank alts we can see what our mains are able to
  craft"). Two sections in Professions, under your own professions:
  - **Your other characters**: each character's professions and skill as last seen on them, and under
    one every recipe that character knows, most profit first, with its reagents. `DB.chars[name] =
    {profs, known = {[pid] = "spell,spell,..."}, at, class}`, a few hundred bytes per profession.
    `saveCharacter` (main.lua) checks Data.lua's recipes for this character's professions at login,
    on a skill change, a recipe learned and a profession window opened (a few hundred lookups, a
    moment after the last ask, never on a timer). A recipe counts as known when
    `C_SpellBook.IsSpellKnown`, `IsPlayerSpell` or `C_TradeSkillUI.GetRecipeInfo(...).learned` says so:
    **which of these works without the profession window open in Forever is not yet seen in game**, so a
    check only adds to the list, and an empty check (before the game has the data) wipes nothing.
    `/mco known` lists every character's counts. Recipe rows anywhere say "you know this", "Crypto
    knows this" or "you and Crypto know this" in green, or "none of yours know it" in grey followed by
    where it's learned; a recipe's page "Known by ...". **Who knows what** (app 0.6.46, Chriso: "how am
    i supposed to know what the thing means"): a row above Your other characters names every character
    seen on the account (Holdings or `DB.chars`) whose recipes aren't recorded yet. Before it, "known
    by" and a recipe's source shared one spot, so a recipe nobody knew looked the same as one whose
    knower hadn't been recorded. Profession headings say "you have it, 245" or "this character doesn't
    have it" (was "not one of yours"). The three helpers sit in one table, `recipeWho`, because the
    list-drawing function is at Lua 5.1's 60-upvalue limit.
  - **Every recipe**: all of Data.lua's recipes (2,145 in nine professions), by profession and then the
    game's brackets (1-74, 75-149, 150-224, 225 and up), each closed until clicked, with the skill it's
    learned at, its reagents, the mats cost and who knows it or where it's got. The search box opens
    whatever matches. Data.lua is in memory anyway, so it costs only the rows drawn.
  Checked by loading the addon's own files in Lua 5.1 (Redis) with stand-ins for the game: login on a
  crafter and then a bank alt, the sections drawn and clicked, the recipe page and a search.
- **Where a recipe comes from** (2026-11-10). Trainer or recipe item is read from the client data
  exactly (the recipe item's "on learn" effect names its recipe; matching names missed "Recipe: Elixir
  of Ogre's Strength", which teaches "Elixir of Ogre Strength"). What a trainer recipe needs, and
  where anything is taught or sold, is only on Blizzard's servers, so the addon writes down what you
  see: opening a profession trainer records every recipe it offers (skill, level, cost, the trainer
  and their spot), and opening a vendor records any recipe items for sale (price, limited supply,
  bought with a currency) and its real prices for vials, thread and spices. A recipe with a known
  place has "Show on map" (Map.lua). ("Ask where to get it" went with /ask on 2026-11-27.)
  Making a reagent yourself is used when it's cheaper than buying it, and the switch at the top of a
  profession's list sorts by what's left after selling the product (less the auction house's 5%).
- **Most profit** (2026-11-10; the same switch, clicked again): every recipe at or under your skill,
  points or not, by what one craft earns: the product's cheapest listing less the 5% cut, less the
  reagents. Each row also shows how many are listed and how that moved between your last two full scans
  ("not much selling" when they rose and the price didn't). Fewer listed at a held price isn't proof of
  selling, because listings also run out (Chriso's Rage Potions, 2026-11-11). So each scan records how
  long every listing has left (`GetReplicateItemTimeLeft`: under 30m, 30m-2h, 2-12h, over 12h), and
  the next scan counts as possibly expired every listing whose band starts inside the gap between them.
  Only a drop bigger than that says "at least N sold"; otherwise "N could have run out: can't tell".
  Scans close together give the sharpest answer. Scans from before this change say "sold or ran out".
  One cheapest listing is not a market: a thin one (2 listed) can't take many.
- **The Gear tab** (2026-11-27, Chriso: in place of Ask; `Gear.lua`'s `ns.gearView`): a column of
  the player's stats in order, most wanted first (arrows move one, x takes it out, the rest are listed
  to add; `DB.gearOrder` per character), and per slot the best item on the auction house this
  character can use (`C_PlayerInfo.CanUseItem`, and its level) against what they wear (the weaker
  ring or trinket), with what it adds and loses. Ranking (`ns.gearAbove`): an item needs the first
  stat; more of the picked stats first; then the higher stats (Int + Spi before Int + Sta); then the
  most of the first stat, then the second. Candidates are the newest prices (your scan, or everyone's
  pooled ones); suffix versions from your own scan come in on their own, their base item not at all.
  Hit and crit count as the tooltip's % (10 and 14 rating to 1%). Items the client hasn't loaded are
  asked for, 150 at a time, and the tab redraws as they arrive. The website's Gear Finder still
  scores by weights, and also has vendors, crafting and every item in the game.
- **/mco items** (2026-11-26, `Gear.lua`): asks the game for every weapon and armour number for the
  website's gear page; vendor lists and suffix versions in a scan are kept for it too. See the
  handoff doc, "Gear".
- **Shared prices** (2026-11-12): each scan records its realm, region and faction, and the
  MindCollector app (0.6.11) sends it to the website and writes everyone's prices for that market
  into `Market.lua` (`MindCollectorObserverMarket`, read into `ns.pool` at load). A pooled reading
  is used when it's newer than yours, the selling read says "(all players)" when it comes from the
  pool, and the footer says how many players' scans the prices are from. `Market.lua` is a new file:
  the first time, the game needs a full restart. **The neutral goblin auction house** (Booty Bay,
  Gadgetzan, Everlook) has its own listings: opening one says so, its prices are not noted, and its
  scan is kept apart (`DB.otherScans.Neutral`) and shared as its own market, so it never mixes
  with your faction's prices here or in the pool.
- **The window** (2026-11-15, from Chriso's screenshots): 1120x640 by default and resizable from its
  corner, the list 56% of the width; size, position and the open tab are kept (`DB.win`). The list's
  note has its own line (the Scan button used to run through it), a long title pushes the body down
  (an /ask question drew under the body), same-day scans are told apart by time, a tracked item's
  row says listed, when, since and looks (the "probably…" guess stays on its page), thousands get
  commas, and Escape clears the search.
- **The X closes the window in combat** (2026-11-22, Cbags: "the X didn't work"; app 0.6.33). The
  close button's template calls `HideUIPanel`, which Forever's `UIParentPanelManager.lua` refuses for
  an addon in combat (`CheckProtectedFunctionsAllowed`: "Interface action failed because of an
  AddOn"). The X now hides the window itself, as Escape and `/mco` always did.
- **Used at 60** (2026-11-15): at the bottom of Professions, every profession's consumables and
  enchants that Data.lua marks as used at max level (field 11; `used_at_60` in `observer_data.py`:
  a consumable needing level 35+, or an enchant yellow at 250+), whatever your skill. The list above
  only reaches your skill, so flasks, major potions and endgame food never showed. Grouped by
  profession, yours first and open; each row has the skill it needs, mats cost now, what it sells for
  and the profit a craft, most profit first. Clicking one opens its recipe page.
- **Where herbs grow** (2026-11-20, Chriso: "what zones and how rare and what level"): `ns.herbs` in
  Data.lua, from Wowhead's Forever herb nodes (`tools/forever-market/wowhead/herbs.json`, the herb
  listing and each node's page, read in Chrome): the Herbalism skill each node needs, its spawn points
  per zone from the page's map, and what a pick gives. An herb's tooltip says "Grows  Herbalism 150 ·
  three zones"; its page in Market or Tracked has "Where it grows" with every zone and its spots, how
  rare it is (herbs ranked by spots: rarest fifth, rarer than most, commoner than most, commonest
  fifth) and the other nodes it comes from as a bonus (Swiftthistle and the like say only that).
  Herbalism's page in Professions lists what you can pick now and the next six by skill. The spots are
  what Wowhead's players have recorded; Forever is new, so a count can be low for a zone few have mapped.
- **Show all in Market** (2026-11-20, Chriso: "if you want to see everything"): Sort > Show all (A to Z)
  lists every item in the newest scan, however few are listed and whether the scan before had it, so it
  works after one scan. Every sort shows 300 rows a page with a pager beside Sort; the rows were cut at
  300 before with no way to the rest.
- **What you paid, for single auctions too** (2026-11-18, Chriso flipping recipes): a buyout of one
  auction (a recipe, gear) was never written to the ledger. The addon waited for `ITEM_PURCHASED`,
  which doesn't come for one; Blizzard's own buyout waits for `AUCTION_HOUSE_PURCHASE_COMPLETED` with
  the auction's id. Of 33 purchases in his ledger, all were stackable (commodities). Now `PlaceBid`
  notes the item from `GetAuctionInfoByID` (the buy frame's item as a fallback) and the completed event
  writes the line; a bid under the buyout isn't a purchase. Purchases before this are lost. Item
  tooltips and the Market and Tracked pages say "You paid X each, date · sold at Y each, date", from
  one index of the ledger rebuilt only when it changes (the tooltip used to walk the whole ledger each
  time it was drawn). Holdings picks the cost up as it does for herbs.
- **How every recipe is got** (2026-11-15, Chriso: "tells you if its like a drop off a mob or if its
  from a vendor"): `ns.recipeFrom` in Data.lua, from Wowhead's recipe listing for each profession
  (`tools/forever-market/wowhead/recipe_sources.txt`, read in Chrome). "drops from Northspring
  Roguefeather, Feralas", "sold by Lokhtos Darkbargainer, Blackrock Depths", "quest: ... (zone)",
  "found in Gordok Tribute", "fished", "made with Engineering", then any other way ("or sold by a
  vendor"). The listing names one place at most, and a vendor's name is often missing: the recipe
  item's own page (`recipeSources`, Alchemy only) has more, and a vendor you open is still recorded.
  1,358 of the 1,606 recipes taught by an item say where; Wowhead lists nothing for the rest. Shown
  on Used at 60 rows, the Professions rows and recipe pages, a recipe item's page and tooltip, and on
  anything crafted ("Made with Alchemy 240, recipe drops from ...", on its page and tooltip).
- **Notes on an item** (2026-11-15): the box under every item's page (Tracked, Market, Holdings,
  Ledger, a recipe's product) keeps a note per item (`DB.notes[id] = {text, t}`), shown on its tooltip
  and marked "note" on its Tracked row. It replaced "Why were you looking?", which wrote onto your
  last look and so did nothing for an item never hovered (anything tracked from Market). Past
  reasons still show on the looks they were given for.
- **Prices on every item tooltip** (2026-11-15): bags, auction house, chat links. Up to three lines:
  the cheapest listing at the last scan with how many were listed; the usual price (median over your
  scans, from three up) with "now N% over/under" past 5%; and what you last sold it for yourself (the
  50-unit depth was dropped on 2026-12-01). `/mco tip` turns it off (`DB.tipOff`). A scan sees listings, not sales, which is why
  the words are "cheapest listed", never "sold for". **A recipe item** (in your bags, at a vendor, on
  the auction house) also says what it teaches, each reagent's price now, the total, what the product
  sells for and the profit a craft after the cut; the same block is on its page in the window
  (`recipeTaughtBy`, `recipeCostLines`, from Data.lua's field 10).
- **Depth and your own sell-through** (2026-11-15): each scan still keeps the price of the 10th, 50th
  and 200th cheapest unit per item (`v.d`, sent with the scan), but nothing in the window shows or
  prices by it since 2026-12-01 (app 0.6.45, Chriso: "get rid of the depth of prices just show the
  cheapest listed"). Holdings had valued a lot at the tier it reached. Expired and cancelled auctions taken from the mail go in the ledger, so an item's page says
  what share of what you post sells and how fast. `docs/forever/observer-handoff-2026-11-10.md`,
  "Depth and sell-through".
- **Holdings** (2026-11-14): what you hold across your characters, what you paid, and where the price
  is now, like a stock app's positions. Bags are read as they change, the bank and mailbox while
  they're open, gold always (`DB.holdings[character]`: bags, bank, mail, mailGold). Paid is the
  ledger's average per unit for what you bought or made since it began; the rest is said to be
  unknown. Worth is the cheapest listing after the 5% cut. Rows: anything with a price, however few;
  without one, five or more held or any with a cost known. A total row on top with gold per character.
  **Mail and the bank (2026-12-01, app 0.6.45; Cbags: it wasn't showing everything).** The mailbox
  wasn't read at all: now every attachment and the gold on each mail count, COD mail left out, and
  the 50-mail inbox limit is said on the total's page. Mail sent to one of your own characters (one
  the addon has seen) counts in theirs the moment it's sent, until they open their mailbox. Counts
  come from `GetItemCount` (with and without the bank); walking bags only finds which items there
  are. Forever's bank bags start at bag 5, which the walk (bags 0 to `NUM_TOTAL_EQUIPPED_BAG_SLOTS`)
  could read as yours while the bank was open, so its items went missing from both once it closed.
  Items under five with a price didn't show either.
  `docs/forever/observer-handoff-2026-11-10.md`, "Holdings", has the rules and the test.
- **Prices by time of day** (2026-11-14): on an item's page, its typical price and listings in each
  four-hour block of your clock; on the Market tab's panel, the whole house per block against each
  item's usual price, from every scan kept.
- **Used in** (2026-11-11): under any item's details (Items, Market, Ledger, and what a recipe
  makes), every Forever recipe that takes it, one section per profession, yours first and open.
  Click a header to open or close it. Each recipe shows how many it takes, the skill it's learned
  at and goes grey at, your colour for it, what the craft sells for, and "used at 60" when what it
  makes is used at max level (`used_at_60` in `observer_data.py`, field 11 of a recipe in
  `Data.lua`). Click a recipe to open it in Professions. The details scroll now, so long lists fit.
  A **Quests** section (2026-11-12) lists the quests that ask for the item, the ones your faction and
  class can take first, in the game's level colour, with level, zone (or class or profession) and
  who it's limited to. From Wowhead's Forever item pages (`tools/forever-market/wowhead/quests.json`),
  for the crafting items Wowhead lists as quest objectives; how many a quest asks for isn't there.
- **`/mco scan`** (auction house open; also the button at the bottom of the window) reads the whole
  auction house with `C_AuctionHouse.ReplicateItems`. It waits until the list stops growing, then
  reads it, and says "scanned N auctions" when done. The server allows one every 15 minutes. One
  scan prices every reagent at once; two on different days fill the Market tab with the biggest moves.
- **Market filter** (2026-11-12): chips over the Market list pick a category (Materials, Consumables,
  Gear, Recipes, Bags, Other; by the item's class in the client data) and then a kind within it as
  the game names it (Herb, Cloth, Metal & Stone, Potion, Elixir, Food & Drink...), each with how
  many moves it holds. The choice is remembered (`DB.marketCat`, `DB.marketSub`). Since the same day the
  kinds and the order are two small menus under the categories: **Sort** by biggest change, rising
  most, falling most, selling (fewer listed at a held price, past what could have expired: "at least
  N sold"), flooding (more listed, price no higher), most listed, or most gold on sale
  (`DB.marketSort`). Each row says how listings moved ("listed 12 > 24").
- **Item names that load** (2026-11-12): a full scan holds thousands of items the game hasn't
  loaded, whose names came back empty ("item 13468"). The window asks the game to load what it
  shows (`C_Item.RequestLoadItemDataByID`) and redraws on `GET_ITEM_INFO_RECEIVED`; the name is
  also kept in the scan.
- **Every profession** (2026-11-12): recipes for Alchemy, Blacksmithing, Cooking, Enchanting,
  Engineering, First Aid, Leatherworking, Tailoring and Mining's smelting, from the client data, with
  how many one craft makes (Fire Oil 2, ammo 200) for all of them. Make-it-yourself looks across all
  your professions, so a Blacksmith who mines smelts their own bars. Wowhead's extras (exact learn
  skill, trainer fee, recipe vendors and drops) are still Alchemy only; elsewhere the learn skill
  says "about" until you open a trainer.
- **The window** (`/mco` or the spyglass on the minimap): Items, Professions, Market and Ask, with a
  search box. `ui.lua` draws it; `main.lua` records.

WoW writes the addon's data to disk only at a `/reload` or logout, so a scan or new looks reach the
desktop app after the next one. Prices come only from what the auction house shows you and from
scans you start; the addon never searches the auction house on its own.

## Data

`MindCollectorObserverDB` (account-wide SavedVariables): `subjects` (every looked-at item, up to 30
looks each), `prices` (a daily price history for those), `lastScan` (one price per item, with its
name, from the last full scan), `prevScan` and `otherScans` (the scan before and the goblin house's,
each packed into one string by `ns.packScan`, read with `ns.scanPrice` or `ns.prevScan`), `history`
(every scan for 30 days, one string each), `profs` (your professions and skill), `chars` (each
character's professions and known recipes, 1 Dec), `items` (the
`/mco items` sweep, reduced to its counts once the app has sent it).

**Memory (2026-11-27).** The game reported 47 MB for the addon. A Lua table costs about five times its
text and a string its length, so the scans kept as tables of tables were the dear part, along with
the Market and Gear tabs' lists, held all session. Now: older scans are packed strings, the sent sweep
goes, and the tabs drop their lists when you leave them or close the window (`forgetTabs` in ui.lua,
`ns.gearForget`). Once suffix versions were kept apart (each its own small table, about 15,000 in a
scan, 2.6 MB), they too became one string per item, `"bonus=min/count|..."` (`ns.packVariants`, read
with `ns.eachVariant`). `/mco mem` measures each part in the game: its tables by copying them, its
text by adding up its strings. Nothing of the price history is dropped: Market.lua's `history` brings day by day
prices from the website, which keeps them for good.

`Data.lua` is generated: `python tools/forever-market/observer_data.py <wago wowf folder> Data.lua`
(see `docs/forever/market-research-2026-11-07.md`, "Re-running the numbers"). It holds which
professions use each reagent, every recipe per profession, item names, and vendor prices. The skill
a recipe becomes learnable at is not in the client data, so it uses the recipe item's required
skill, or yellow minus 25 (shown as "from about").

## Built against

Blizzard's Forever UI source (Gethe/wow-ui-source, branch `forever`, 1.60.1.70862): the
`C_AuctionHouse` API and events and `TooltipDataProcessor.AddTooltipPostCall`. Recording items
worked in game on 2026-11-09 (113 looks in the first day). The full scan and the Professions tab are
untested in game.

## Checking a change

- **It compiles**: there is no Lua on this PC, but Herd's Redis runs Lua 5.1, which is WoW's. Wrap
  the file in `local f = function(...) <file> end return 1` and `redis-cli --eval wrapped.lua`; `1`
  means it compiled, "Error compiling script" gives the line. `docs/forever/observer-handoff-2026-11-10.md`,
  "Traps already hit", has the rest.
- **Numbers**: `%d` throws past 2^31; copper and price percentages use `%.0f`.
- **Drawing**: call `ns.refresh()` and let the window redraw once, later; never draw from an event.
- **Trying it in game**: copy the files into `_forever_\Interface\AddOns\MindCollectorObserver` and
  `/reload`. The app puts its bundled copy back each time it starts, so a change lasts only until then
  without a release.
