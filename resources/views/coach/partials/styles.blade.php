<style>
    /* Spotify's library and player (2026-10-11): rows on the left, the page on the right. */
    .coach { display: grid; grid-template-columns: 340px 1fr; gap: 8px; align-items: start; }
    .coach-list { max-height: calc(100vh - 250px); overflow-y: auto; padding: 8px; border-radius: 8px; background: #181818; }
    .coach-frame { width: 100%; height: calc(100vh - 210px); min-height: 520px; border: 0; border-radius: 8px; background: #121212; }
    .coach-item { display: block; width: 100%; text-align: left; padding: 8px 10px; border-radius: 6px; font-size: 14px; font-weight: 600; color: #FFFFFF; }
    .coach-item:hover { background: #232323; }
    .coach-item.on { background: #2A2A2A; box-shadow: inset 3px 0 0 #C8952C; }
    .coach-item .sub { display: block; font-size: 12.5px; font-weight: 400; color: #B3B3B3; margin-top: 2px; }
    .coach-tab { padding: 6px 14px; border-radius: 9999px; font-size: 13px; font-weight: 600; color: #FFFFFF; background: rgba(255,255,255,.07); }
    .coach-tab:hover { background: rgba(255,255,255,.12); }
    .coach-tab.on { color: #000000; background: #FFFFFF; }
    .won { color: #4ade80; } .lost { color: #f87171; }
    @media (max-width: 900px) {
        .coach { grid-template-columns: 1fr; }
        .coach-list { max-height: 260px; }
        .coach-frame { height: 80vh; }
    }
    /* Phones: the list was a 260px scroller stacked on an 80vh frame, which on a 670px screen left
       the page itself a sliver. The picker shrinks to about four rows and the page gets the rest;
       rows also grow to a thumb's height. */
    @media (max-width: 640px) {
        .coach-list { max-height: 34vh; padding: 6px; }
        .coach-frame { height: 72vh; min-height: 440px; }
        .coach-item { padding: 11px 12px; }
        .coach-tab { padding: 8px 14px; }
    }
</style>
