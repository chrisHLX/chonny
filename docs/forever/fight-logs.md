# Forever fight logs from players' apps (2026-12-14)

The desktop app (0.6.47+) sends the combat log lines of each saved WoW Forever game to the website, so
the app's fight rules (`tools/desktop-app/FightFinder.cs`) can be measured on everyone's play, not one
PC's. Chriso's ask: "is there a way we can sync them up every now and then for training purposes".
Research input only: nothing on the site reads these files (rule 14).

## What is sent, and when

- **The piece of the log for one game**, the file `ForeverLogKeeper` writes into each game's clip folder
  (`Forever 2026-11-13 00-34 Arathi Basin\WoWCombatLog-....txt`): from entering the zone (or 15 minutes
  before the first fight) to 5 minutes after the last fight or leaving the zone. Never the whole log,
  never video, never the Auction House addon's data.
- **When:** each time `ForeverLogKeeper` runs, which is at app start and when Forever closes. A first run
  sends every game folder the player still has.
- **In parts** of 2M characters split at line ends, gzipped JSON (`ForeverFightShare.cs`):
  `{game, log, bytes, part, parts, app, text}`. Measured on real pieces: 150-190 KB a part on the wire.
- **Who:** on for anyone with a website key (Chriso's call), off with Settings > "Send my saved Forever
  fights' combat log lines...". The website refuses (`declined`, 403) anyone who turned sharing off on
  Your games (`users.pool_opt_out_at`), the same switch the rounds pool honours.
- The app remembers what went in `%APPDATA%\MindCollector Desktop\forever-fights-sent.json` (folder/name
  and size). Deleting that file sends everything again; the website answers `duplicate` for parts it has.

## On the server

`POST /api/forever/fights` (`ForeverFightLogController`, test `ForeverFightLogTest`), 600 parts an hour a
player, refused with `later` (503) when the disk has under 3 GB free. Each part is kept as sent:

```
storage/app/forever-fights/{user id}/{game folder}/{log name}.{bytes}.partNNNofMMM.txt.gz
```

A piece is whole when parts 1 to MMM are all there; joined in order and gunzipped, they are the player's
file byte for byte (checked 2026-12-14 on two real pieces, 2 and 4 parts).

## Pulling them to read

To `E:\MindCollector\forever-fights` (from git-bash), the whole tree as one archive:

```bash
ssh -i ~/.ssh/mindcollector_deploy -o BatchMode=yes root@45.76.116.44 \
  "cd /var/www/mindcollector/storage/app && nice -n 19 tar -cf - forever-fights" \
  | tar -xf - -C /e/MindCollector/
```

Then replay them through the app's own rules: join each piece's parts into a `WoWCombatLog-*.txt` and run
`MindCollector.exe --check-forever FOLDER` (every log in the folder, with totals). User ids map to
accounts in the users table; Chriso's own are in `E:\MindCollector\forever-logs` already.
