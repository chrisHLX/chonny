{{-- Plays (PlaysService): the Improve page and a game card's Improve tab, in the Summary's language: spell icons
     with seconds under them, health bars in class colours, dots. Gold is you, white is stronger players. A play
     you made has a gold ring; one you didn't is grey. --}}
<style>
    .pl .card { padding: 16px 18px; }
    .pl .card + .card, .pl .grid2 + .card { margin-top: 14px; }
    .pl .side-stack .card + .card, .pl .grid2 > .card + .card { margin-top: 0; }
    .pl .grid2 { align-items: start; }
    /* A game's plays, packed into two columns whatever their heights. */
    .pl-flow { columns: 2; column-gap: 14px; }
    .pl-flow > .card { break-inside: avoid; margin: 0 0 14px !important; }
    .pl-flow > .card:last-child { margin-bottom: 0 !important; }
    .pl .pl-flow + .card, .pl .card + .pl-flow { margin-top: 14px; }
    @media (max-width: 860px) { .pl-flow { columns: 1; } }
    .pl-name { display: flex; align-items: center; gap: 14px; }
    .pl-name img { width: 52px; height: 52px; border-radius: 10px; flex-shrink: 0; }
    .pl-name h2 { margin: 0; font-size: 30px; line-height: 1.1; font-weight: 800; letter-spacing: -.025em; text-wrap: balance; }
    .pl-how { font-size: 14px; color: #B3B3B3; margin: 4px 0 0; }

    /* When to press it: a bar of seconds, the right part gold, with the buttons standing on it. */
    .pl-pic { position: relative; height: 66px; margin: 20px 16px 4px; }
    .pl-pic .b { position: absolute; left: 0; right: 0; top: 30px; height: 10px; border-radius: 5px; background: #333333; }
    .pl-pic .z { position: absolute; top: 30px; height: 10px; border-radius: 5px; background: #E8B84B; }
    .pl-pic img { position: absolute; top: 20px; width: 30px; height: 30px; margin-left: -15px; border-radius: 6px; box-shadow: 0 0 0 3px #181818; }
    .pl-pic span { position: absolute; top: 50px; font-size: 12px; color: #B3B3B3; white-space: nowrap; }
    .pl-pic span.g { color: #E8B84B; transform: translateX(-50%); }
    .pl-pic.up img { top: 0; }
    .pl-pic.up { height: 58px; }
    .pl-pic.up .b, .pl-pic.up .z { top: 36px; height: 6px; }
    .pl-pic.up span { top: 44px; }
    .pl-keep { display: flex; flex-wrap: wrap; gap: 6px; margin-top: 14px; }
    .pl-keep img { width: 30px; height: 30px; border-radius: 6px; }

    .pl-bar { display: grid; grid-template-columns: 66px minmax(0, 1fr) 52px; gap: 12px; align-items: center; margin-top: 9px; font-size: 13.5px; }
    .pl-bar i { display: block; height: 14px; border-radius: 0 4px 4px 0; background: #FFFFFF; min-width: 3px; }
    .pl-bar.mine i { background: #E8B84B; }
    .pl-bar.weak i { background: #6F6F6F; }
    .pl-bar b { font-size: 18px; font-weight: 800; font-variant-numeric: tabular-nums; }
    .pl-bars { margin-top: 18px; }

    .pl-dots { display: flex; flex-wrap: wrap; gap: 5px; }
    .pl-dots i { width: 13px; height: 13px; border-radius: 50%; border: 2px solid #6F6F6F; }
    .pl-dots i.on { background: #E8B84B; border-color: #E8B84B; }
    .pl-dots.s i { width: 9px; height: 9px; }
    .pl-h .pl-dots { flex: none; max-width: 45%; justify-content: flex-end; }   /* a long title wraps before its dots do */
    .pl-big { font-size: 26px; font-weight: 800; letter-spacing: -.02em; font-variant-numeric: tabular-nums; }
    .pl-ses { display: flex; flex-wrap: wrap; align-items: flex-end; justify-content: space-between; gap: 18px 28px; }
    .pl-ses > div:first-child { flex: 1 1 220px; min-width: 0; }
    /* The last five sessions: a column each, the stronger players' level across them. */
    .pl-cols { position: relative; display: flex; align-items: flex-end; gap: 10px; }
    .pl-cols div { width: 34px; text-align: center; font-size: 11px; color: #B3B3B3; white-space: nowrap; }
    .pl-cols div u { display: flex; align-items: flex-end; height: 56px; background: #232323; border-radius: 4px; overflow: hidden; margin-bottom: 4px; }
    .pl-cols div u i { display: block; width: 100%; background: #E8B84B; }
    .pl-cols em { position: absolute; left: -4px; right: -4px; height: 2px; background: #FFFFFF; }

    /* One chance: when, who and what, your answer, whose health paid, watch it. */
    .pl-r { display: grid; grid-template-columns: 40px minmax(104px, 128px) minmax(44px, 84px) minmax(0, 1fr) 36px; gap: 12px; align-items: center; padding: 9px 0; border-top: 1px solid #2A2A2A; font-size: 13px; }
    .pl-r.heads { padding: 0 0 6px; border-top: 0; font-size: 11.5px; color: #B3B3B3; }
    .pl-r time { color: #B3B3B3; font-variant-numeric: tabular-nums; }
    .pl-r time small { display: block; font-size: 11px; }
    .pl-ic { display: flex; flex-wrap: wrap; gap: 9px; }
    .pl-s { display: inline-flex; flex-direction: column; align-items: center; gap: 3px; }
    .pl-s img, .pl-s > i { display: block; width: 28px; height: 28px; border-radius: 5px; }
    .pl-s > i { background: #2a2214; color: #E8B84B; font-size: 11px; font-style: normal; line-height: 28px; text-align: center; }
    .pl-s b { font-size: 10.5px; font-weight: 600; color: #B3B3B3; font-variant-numeric: tabular-nums; }
    .pl-s.lit img, .pl-s.lit > i { box-shadow: 0 0 0 2px #181818, 0 0 0 4px #E8B84B; }
    .pl-s.off img, .pl-s.off > i { filter: grayscale(1) brightness(1.5); opacity: .55; }
    .pl-s.lit b { margin-top: 3px; }
    .pl-hp { min-width: 0; }
    /* A long name gives way, never the figure. */
    .pl-hp .l { display: flex; gap: 5px; white-space: nowrap; color: #B3B3B3; }
    .pl-hp .l .w { min-width: 0; overflow: hidden; text-overflow: ellipsis; }
    .pl-hp .l .v { flex: none; }
    .pl-hp .ico { width: 14px; height: 14px; color: #C8952C; }
    .pl-hp .h { display: block; position: relative; height: 6px; margin-top: 5px; border-radius: 3px; background: #3E3E3E; overflow: hidden; }
    .pl-hp .h i { position: absolute; top: 0; bottom: 0; }
    .pl-go { display: flex; align-items: center; justify-content: center; width: 36px; height: 36px; border-radius: 18px; background: #2A2A2A; color: #FFFFFF; }
    .pl-go:hover { background: #C8952C; color: #000000; }
    .pl-go .ico { width: 15px; height: 15px; }
    .pl a:focus-visible, .pl summary:focus-visible, .pl-more summary:focus-visible { outline: 2px solid #E8B84B; outline-offset: 2px; }
    .pl-game { display: flex; align-items: center; gap: 6px; margin: 16px 0 8px; font-size: 12.5px; color: #B3B3B3; }
    .kicker + .pl-game { margin-top: 0; }
    .pl-game img { width: 24px; height: 24px; border-radius: 4px; }
    .pl-game span { margin-left: 4px; }

    .pl-o { border-top: 1px solid #2A2A2A; }
    .pl-o > summary { display: grid; grid-template-columns: 32px minmax(0, 1fr) minmax(0, 1.4fr) 84px 12px; gap: 14px; align-items: center; padding: 11px 0; cursor: pointer; list-style: none; font-size: 14.5px; font-weight: 600; }
    .pl-o > summary::-webkit-details-marker { display: none; }
    .pl-o > summary img { width: 32px; height: 32px; border-radius: 6px; }
    .pl-o > summary:after { content: ''; width: 7px; height: 7px; border: solid #B3B3B3; border-width: 0 2px 2px 0; transform: rotate(45deg); }
    .pl-o[open] > summary:after { transform: rotate(-135deg); }
    .pl-o > div { padding: 4px 0 18px; }
    .pl-tr { position: relative; height: 10px; background: #2A2A2A; border-radius: 5px; }
    .pl-tr i { position: absolute; left: 0; top: 0; bottom: 0; background: #E8B84B; border-radius: 5px; }
    .pl-tr em { position: absolute; top: -5px; bottom: -5px; width: 4px; margin-left: -2px; border-radius: 2px; background: #FFFFFF; box-shadow: 0 0 0 2px #181818; }
    .pl-n { text-align: right; font-size: 17px; font-weight: 800; font-variant-numeric: tabular-nums; white-space: nowrap; }
    .pl-n small { font-size: 13px; font-weight: 400; color: #B3B3B3; }
    .pl-key { display: flex; flex-wrap: wrap; gap: 4px 18px; margin: 14px 0 0; font-size: 12px; color: #B3B3B3; }
    .pl-key i { display: inline-block; width: 11px; height: 11px; border-radius: 3px; margin-right: 6px; vertical-align: -1px; }

    /* A game card: a play's score beside its name. */
    .pl-h { display: flex; align-items: center; gap: 10px; margin-bottom: 12px; font-size: 16px; font-weight: 700; }
    .pl-h img { width: 28px; height: 28px; border-radius: 5px; }
    .pl-h .pl-dots { margin-left: auto; justify-content: flex-end; }
    .pl-h b { font-variant-numeric: tabular-nums; }
    .pl-m { display: grid; grid-template-columns: 40px repeat(var(--n), minmax(0, 1fr)) minmax(0, 1.8fr) 36px; gap: 12px; align-items: center; padding: 9px 0; border-top: 1px solid #2A2A2A; font-size: 13px; }
    .pl-m.heads { padding: 0 0 8px; border-top: 0; color: #B3B3B3; font-size: 12px; align-items: end; }
    .pl-m.heads b { display: block; font-size: 17px; color: #FFFFFF; font-variant-numeric: tabular-nums; }
    .pl-m time { color: #B3B3B3; font-variant-numeric: tabular-nums; }
    .pl .tile .k img { width: 20px; height: 20px; border-radius: 4px; vertical-align: -5px; margin-right: 6px; }
    .pl-said { margin: -2px 0 14px; font-size: 15px; font-weight: 600; }
    .pl-s b.no { color: #fcd34d; white-space: nowrap; }
    .pl-not { display: flex; align-items: center; gap: 16px; }
    .pl-not .pl-s img { width: 44px; height: 44px; border-radius: 8px; }
    .pl-not h3 { margin: 0; font-size: 17px; font-weight: 700; } .pl-not p { margin: 2px 0 0; color: #B3B3B3; }
    .pl-d { display: grid; grid-template-columns: 40px auto minmax(0, 1fr) 36px; gap: 16px; align-items: center; padding: 9px 0; border-top: 1px solid #2A2A2A; font-size: 13px; }
    .kicker + .pl-d { border-top: 0; padding-top: 2px; }
    .pl-d time { color: #B3B3B3; font-variant-numeric: tabular-nums; }
    .pl .tile .pl-lost { display: flex; flex-wrap: wrap; gap: 2px 12px; margin-top: 8px; color: #B3B3B3; } .pl-lost b { color: #fcd34d; }
    .pl-all > summary, .pl-more > summary { cursor: pointer; color: #B3B3B3; padding: 10px 0 0; font-size: 13px; }
    .pl-more { margin-top: 28px; }
    .pl-more[open] > summary { margin-bottom: 14px; }
    @media (max-width: 560px) {
        .pl .card { padding: 14px; }
        .pl-name h2 { font-size: 25px; }
        .pl-r { grid-template-columns: 34px auto auto minmax(0, 1fr) 40px; gap: 9px; }
        .pl-r.heads { display: none; }
        .pl-go { width: 40px; height: 40px; border-radius: 20px; }
        .pl-o > summary { grid-template-columns: 32px minmax(0, 1fr) auto 12px; gap: 8px 12px; }
        .pl-o > summary .pl-tr { grid-column: 1 / -1; grid-row: 2; margin: 3px 0; }
        .pl-m { grid-template-columns: 34px repeat(var(--n), minmax(0, 1fr)) 40px; gap: 8px; }
        .pl-m .pl-hp { grid-column: 2 / -1; grid-row: 2; }
        .pl-m.heads .pl-hp { display: none; }
        .pl-m.heads { font-size: 11px; }
    }
</style>
