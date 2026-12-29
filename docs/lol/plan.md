# League of Legends on MindCollector: the plan

Status: **coming soon, website only (2026-12-29, Chriso).** `/lol` is on the home and in the game tabs, with
its playstyle questions open at `/lol/diagnostic` (the Ranked Playstyle Assessment, `app.screener_lol_module_id`)
and "tell me when it's ready". Nothing reads a League game yet and nothing about League is in the desktop app.

## What Riot asks for

Read on 2026-12-29 at developer.riotgames.com (`/policies/general`, `/docs/portal`, `/docs/lol`, `/docs/faqs`) and
riotgames.com/en/legal. Read them again before building: they change.

- **Register the product** in the Developer Portal if it serves players, whether or not it uses Riot's data.
- **Keys.** A development key lasts 24 hours and a personal key (100 requests per 2 minutes) is for a prototype or
  your own stats. Neither may run a public site, an open beta included. A **production key** needs a website on our
  own domain with terms and a privacy policy, and a prototype or mockup Riot can look at. Review takes up to three weeks.
- **Riot Sign On**, a player proving an account is theirs, comes only after a production key.
- **The notice** on `/lol` is Riot's own wording and has to stay where players can see it (`notice` in
  `config/platform.php`).
- **Pictures:** champion and item art from Data Dragon only, and no Riot logos. Our badge is our own drawing.
  The page's art is `public/images/lol/`, made by `tools/lol-art.php`; the notice is on the home too, beside the card.

**What it must never do**, by Riot's rules:

- tell a player what to do during a game, or show anything in a game that the client doesn't;
- give its own MMR, Elo or rank estimate;
- name or analyse a player the game hides;
- show custom games publicly without the player opting in;
- show win rates for Arena augments or items.

A paid tier is allowed once the product is approved, with a free tier beside it.

## Steps

1. **Chriso registers MindCollector** in the Developer Portal. It means accepting Riot's terms, so it is his to do.
2. **A prototype on his own games** with a personal key, on this PC: one ranked game read end to end. This answers
   the open questions below before anything is designed.
3. **The game review page**, from that game: what decided it, and the player against their lane opponent.
4. **Apply for the production key** with the page to show.
5. **Riot Sign On and reviews for everyone**, then the session-by-session comparison.

The website can fetch games itself, so League may never need the desktop app. Whether it does is a later decision.

## Open questions

- What Riot's match data holds, how often its timeline is sampled, and how far back it goes. The pages read above
  don't say. From memory the timeline is a snapshot a minute plus events, which would be far coarser than WoW's
  combat log: check it on a real game.
- What "better players do" can be measured from that, by role and champion, before promising it.
