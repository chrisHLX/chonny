# data/context: what was said outside the games

Blizzard's posts, read into dated entries by `php artisan context:refresh` on Chriso's PC every 3–4 days, then
committed and deployed. The site reads these files directly (`ContextLibrary`); there is no table. The plan and
the rules are in `docs/context.md`.

- `entries/<date>-<title>.json`: one file per Blizzard post, or per batch of new lines in a post Blizzard edited
  (hotfix posts grow for days under one id; `update: true`).
- `seen.json`: every post read, at the text it had then (a hash), and what came of it:
  - an entry;
  - "title passed over";
  - "not a Blizzard post";
  - "same post as";
  - "read: not relevant".

  A post comes back when its text changes.

## An entry

```json
{
  "id": "2026-12-12-wow-forever-class-tuning-incoming-december-15",
  "published": "2026-12-12T05:55:21Z",
  "update": false,
  "game": "forever",
  "kind": "class-tuning",
  "title": "WoW Forever Class Tuning Incoming - December 15",
  "source": { "key": "forum-us-2447984", "name": "Blizzard", "author": "Kaivax",
              "url": "https://us.forums.blizzard.com/en/wow/t/2447984", "via": "<the tracker page it was found on>", "hash": "..." },
  "summary": "Two or three sentences, in the reader's own words.",
  "facts": [
    { "text": "Penance base healing increased by 100%", "game": "forever", "about": "class", "change": "buff",
      "class": "Priest", "spec": null, "names": ["Penance"] }
  ],
  "read": { "by": "claude -p", "model": "sonnet", "at": "..." }
}
```

**Field values:**
- `game`: `retail`, `forever` or `both`; a fact is `retail` or `forever`.
- `kind`: `hotfixes`, `class-tuning`, `patch-notes`, `ptr-notes`, `known-issues`, `announcement`, `event`, `other`.
- `about`: `class`, `pvp`, `item`, `profession`, `raid`, `dungeon`, `economy`, `event`, `system`.
- `change`: `buff`, `nerf`, `change`, `fix`, `new`, `removed`.
- `names`: abilities, talents or items as Blizzard spells them. The site links retail ones to the spell of that
  name in that class.

**Rules:**
- **Nothing of Blizzard's text is stored here.** Entries hold a summary and facts in our own words, plus the
  link. The last text read of each post is kept on the PC in `storage/app/context-snapshots/` (not in git), only
  to find the lines added since.
- **Facts are the post's claims, not ours.** A number is as Blizzard gave it. Where a fact is wrong, correct the
  entry by hand and say so in the commit; the next run won't overwrite it unless Blizzard edits the post again.
  Give a corrected fact a `note` saying who corrected it and why. For example, the raids opened on 11 December,
  not on the 3 December date of Blizzard's "Raids Now Live!" post.
- **To read an older post** (a backfill), use `php artisan context:refresh --url=<forum or news link> --no-deploy`,
  then commit.
