# The website's pictures of the app

The slider on the front page and on `/wow/app` (`resources/views/components/app-showcase.blade.php`)
shows real pages the app drew from real games. A real game's page names real players, so every
name is swapped for a label before a picture is taken: "You", "Your Rogue", "Enemy Evoker" (by spec,
"Enemy Mistweaver", when a side has two of a class), or the class alone in a Solo Shuffle.

Everything is written to `storage/app/app-pictures/` (gitignored), which holds real names until it is
deleted. Only the finished WebP files in `public/images/app/` are committed.

## Taking them again (after a redesign of the app's pages)

One 3v3, one Solo Shuffle, the Improve page and a comp page make both the slider's pictures and the
sample at `/wow/sample`. From the repo root, in PowerShell (`<card>` and `<shuffle>` are game ids):

```powershell
# 1. Draw every card into the private folder, with the saved lookups so nobody reads "not looked up yet"
#    (copy index.json and the pages already in storage/app/coach/<user id> there first: far quicker)
php -d memory_limit=3G artisan wow:game-cards --user=<id> --dir="storage/app/app-pictures/pages" --web
php -d memory_limit=3G tools/app-pictures/allnames.php       # names.txt: every name in the database
# 2. Swap the names, then put the sample in place, with the timeline of the same 3v3
python tools/app-pictures/anon.py storage/app/app-pictures/pages storage/app/app-pictures/anon <card>.html <shuffle>.html improve-<id>.html comp-<id>.html
python tools/app-pictures/sample.py <card>.html <shuffle>.html improve-<id>.html comp-<id>.html
php -d memory_limit=3G tools/app-pictures/watchsample.php "<played at, to the minute>"
# 3. Take the pictures (serve.php in the background), look at them, crop them
php -S 127.0.0.1:8377 tools/app-pictures/serve.php
tools/app-pictures/snap.ps1 -File <card>.html -Name card -Tab summary -H 6000   # a card opens on Improve
tools/app-pictures/snap.ps1 -File <card>.html -Name basics -Tab basics
tools/app-pictures/snap.ps1 -File <card>.html -Name damage -Tab damage -Open "Your Hunter"
tools/app-pictures/snap.ps1 -File <card>.html -Name plays -Tab moments   # the Improve tab; pick a game with many chances
tools/app-pictures/snap.ps1 -File improve-<id>.html -Name improve
tools/app-pictures/snap.ps1 -File comp-<id>.html -Name comp
tools/app-pictures/snap.ps1 -File <shuffle>.html -Name shuffle -Tab summary
php tools/app-pictures/crop.php       # the crops' top edges follow the layout: check them
Remove-Item -Recurse storage/app/app-pictures
```

A change to a card's layout alone (its tab order, 2026-12-29) needs no new games: make the same change in
`resources/sample/wow/game.html` and `shuffle.html`, copy those two into `storage/app/app-pictures/anon`, and
take and crop only their pictures (`crop.php card death basics damage plays shuffle`).

**Before committing, two checks, both needed:**

1. `anon.py` prints, per page, every name from `names.txt` still in it. Every list must be empty.
   `names.txt` comes from the database, not the pages, so it catches a name the page's own rosters
   missed (the first version read only the "Them" / "Your team" rosters and let a whole Solo Shuffle
   lobby through; this check found it).
2. Look at every picture, and every tab of the sample. A word in `names.txt` can be a real word (Beast,
   Freedom, Combustion, a pet called Boar): add it to `STOP` in `anon.py` rather than let it become
   "Player Mastery Hunter".

A page that has not been through `anon.py` never goes in `resources/sample/wow/` or on the site.

## What each set came from

| Taken | 3v3 | Solo Shuffle | Improve | Comp |
|---|---|---|---|---|
| 2027-01-02 (plainer play names, Basics drawn) | the same four as below | the same | the same | the same |
| 2026-12-29 (0.7 design) | `39fb62554c2f7ef6fe6880ea416d7adb` (29 Oct 13:48) | `8cbf035fbbfd1008106dcc135273dca1` | `improve-2140eee348` | `comp-85e8e98b65` |
| 2026-10-12, sample again 2026-11-03 | `670ab495f9a3b601a5e0c13e8757e17f` | the same | the same | `comp-1990193cc4` |

## Learned

- **A name can hide in a script** (2026-12-29). The Map tab keeps its players as JSON, where an accented
  letter is written `\u00e8`, so a real player's name got past both the swap and the check, and only
  looking at the picture caught it. `anon.py` now reads those escapes and checks scripts too.
- Cards link each player's name to their page (`/wow/player/us/realm/name`), which puts the name lower
  case in a URL and a title. `anon.py` turns those links back into plain names, and its check reads
  every `href`, `src`, `title`, `alt` and `data-` attribute, in any case (2026-11-03).
- `anon.py` learns each player's class from every card in the pages folder: have all the cards in it,
  not only the four, or the comp page reads "Player 42".
- Experience lookups expire. If a page says "not looked up yet", look its players up again
  (`PlayerExperienceService::lookup`), put the answer in the folder's `index.json` and redraw.
- Headless Chrome will not render narrower than about 490px, so check the slider at phone width in a
  390px iframe served from the same site.
