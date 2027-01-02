{{-- The Basics tab, drawn like Improve (plays-styles): a column a go, gold is you, white is the usual. --}}
<style>
    .ba .card { padding: 16px 18px; }
    .ba .card + .card, .ba .grid2 + .card, .ba .card + .grid2, .ba .grid2 + .grid2 { margin-top: 14px; }
    .ba .grid2 { align-items: start; }
    .ba .grid2 > .card + .card { margin-top: 0; }
    /* One side's goes: a column each, a row a thing worth doing in them. */
    .ba-g { display: grid; grid-template-columns: minmax(96px, 1.1fr) minmax(0, 2fr) 40px; gap: 4px 12px; align-items: center; font-size: 13px; }
    .ba-g + .ba-g { margin-top: 16px; padding-top: 12px; border-top: 1px solid #2A2A2A; }
    .ba-g .c { display: flex; gap: 4px; min-height: 30px; }
    .ba-g .c > * { flex: 1 1 0; max-width: 46px; min-width: 0; display: flex; align-items: center; justify-content: center; }
    .ba-g .c a { color: #B3B3B3; font-size: 11.5px; text-decoration: none; font-variant-numeric: tabular-nums; border-radius: 6px; }
    .ba-g .c a:hover { background: #C8952C; color: #000000; }
    .ba-g .c a:focus-visible { outline: 2px solid #E8B84B; }
    .ba-g .c i { width: 15px; height: 15px; border-radius: 50%; box-sizing: border-box; border: 2px solid #5A5A5A; }
    .ba-g .c i.on { background: #E8B84B; border-color: #E8B84B; }
    .ba-g .c u { min-width: 20px; height: 20px; line-height: 20px; border-radius: 10px; text-align: center; text-decoration: none; font-size: 12px; font-weight: 700; background: #2A2A2A; font-variant-numeric: tabular-nums; }
    .ba-g .c u.hi { background: rgba(245,158,11,.22); color: #fcd34d; }
    .ba-g .c u.no { background: none; color: #6A6A6A; }
    .ba-g .c .ico { color: #FFFFFF; }
    .ba-g .c s { width: 8px; height: 2px; background: #3E3E3E; }
    .ba-n { text-align: right; font-weight: 800; font-variant-numeric: tabular-nums; white-space: nowrap; }
    .ba .t-good { color: #86efac; } .ba .t-warn { color: #fcd34d; }
    .ba-say { margin-top: 12px; padding-top: 10px; border-top: 1px solid #2A2A2A; display: flex; justify-content: space-between; gap: 12px; font-size: 13px; }
    .ba-say + .ba-say { margin-top: 0; }
    .ba-r { padding: 12px 0; border-top: 1px solid #2A2A2A; }
    .ba .kicker + .ba-r { padding-top: 2px; border-top: 0; }
    .ba-r:last-child { padding-bottom: 0; }
    .ba-r .h { display: flex; align-items: center; justify-content: space-between; gap: 12px; font-size: 14.5px; font-weight: 600; }
    .ba-r .h b { font-size: 17px; font-weight: 800; font-variant-numeric: tabular-nums; }
    .ba-r .h .pl-dots { margin-left: auto; }
    .ba-r .pl-ic { margin-top: 9px; }
    .ba-sub { margin-top: 7px; font-size: 12px; color: #B3B3B3; }
    .ba-split { display: flex; gap: 2px; margin-top: 10px; }
    .ba-split span { min-width: 64px; font-size: 12px; color: #B3B3B3; }
    .ba-split span:before { content: ''; display: block; height: 10px; margin-bottom: 5px; border-radius: 2px; background: var(--c); }
    .ba-split b { color: #FFFFFF; font-variant-numeric: tabular-nums; margin-right: 4px; }
    .ba-macro { display: inline-block; margin-top: 9px; padding: 6px 10px; border-radius: 6px; background: #121212; font: 12px Consolas, monospace; color: #E8B84B; user-select: all; }
    .ba .tiles { grid-template-columns: repeat(auto-fill, minmax(230px, 1fr)); }
    .ba .tile .k img { width: 20px; height: 20px; border-radius: 4px; vertical-align: -5px; margin-right: 6px; }
    .ba .tile .s { margin-top: 10px; color: #B3B3B3; }
    .ba .tile .pl-tr { display: block; margin-top: 12px; }
    .ba-why { margin-top: 24px; }
    .ba-why > summary { cursor: pointer; color: #B3B3B3; font-size: 13px; }
    .ba-why dl { margin: 12px 0 0; max-width: 820px; font-size: 12.5px; }
    .ba-why dt { font-weight: 600; margin-top: 10px; } .ba-why dd { margin: 2px 0 0; color: #B3B3B3; }
    @media (max-width: 560px) {
        .ba .card { padding: 14px; }
        .ba-g { grid-template-columns: 92px minmax(0, 1fr) 34px; gap: 4px 8px; font-size: 12px; }
        .ba-g .c { gap: 2px; }
        .ba .tiles { grid-template-columns: repeat(2, minmax(0, 1fr)); }
    }
</style>
