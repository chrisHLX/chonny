import readReplay from './replay.js';
import review, { unfit, percent, GOALS } from './review.js';
import * as shelf from './shelf.js';
import host from './host.js';
import { RACES, list as popular, against } from './builds.js';
import { BLUE, RED, GREEN, GOLD, GREY, esc, clock, PANEL, icon, tile, emblem, tint, heading, link, button, segments, ring, fold, record } from './ui.js';
import { sources, read as readOrder, write, taken, alongside, choices, raceIn, spare, FLUID } from './order.js';

/**
 * /sc2/review: a player's replays, read and drawn in their own browser. Nothing here talks to the site.
 * /sc2/app: the same page inside the desktop app, which hands over the replays from the folder (host.js).
 * Everything a replay says (names, maps) goes through esc() before it is put on the page.
 */
const long = s => (s < 60 ? `${Math.floor(s)}s` : `${Math.floor(s / 60)}m ${String(Math.floor(s % 60)).padStart(2, '0')}s`);
const many = n => Math.round(n).toLocaleString('en');
const RACE = { Terr: 'Terran', Prot: 'Protoss', Zerg: 'Zerg' };
const WORKER = { Terran: 'SCV', Protoss: 'Probe', Zerg: 'Drone' }, ROOM = { Terran: 'Supply Depot', Protoss: 'Pylon', Zerg: 'Overlord' };

/** The habits, in the order they feed each other: more workers pay for everything after them. */
const HABITS = [
    { id: 'workers', pic: 'pick', name: r => `Keep making ${WORKER[r]}s`, what: 'of the time your bases could make a worker, they were making one', how: r => `Start the next ${WORKER[r]} before the last one finishes. Put every base on one key and tap it on a rhythm, even in a fight.`, miss: m => `base ${m.base} idle`, colour: '#5EC8F2', lane: 'Base idle' },
    { id: 'larvae', pic: 'claws', name: () => 'Use your larvae', what: 'of the time, your larvae were being used', how: () => 'Put every Hatchery on one key. Tap it, select larvae, and spend them all, then go back to what you were doing.', miss: m => `${m.most} you could afford`, colour: '#5EC8F2', lane: 'Larvae waiting' },
    { id: 'supply', pic: 'supply', name: r => `Build the next ${ROOM[r]} sooner`, what: 'of the time, you had room for another unit', how: r => `Start one when you have about 6 supply left early on, and two at a time once you're past 60.${r === 'Terran' ? ' An SCV can build them back to back.' : ''}`, miss: () => 'blocked', colour: GOLD, lane: 'Supply blocked' },
    { id: 'spend', pic: 'crystal', name: () => 'Spend your minerals', what: 'of the time, your bank was under control', how: r => (r === 'Zerg' ? 'If minerals pile up and you have no larvae, add a Hatchery or more Queens.' : 'If minerals pile up while everything is already building, add more production. You can afford it.'), miss: m => `${many(m.most)} banked`, colour: '#A78BFA', lane: 'Money sitting' },
    { id: 'fights', pic: 'blade', name: () => 'Pick your fights', what: 'of the fights away from home, your side wasn\'t outnumbered', how: () => 'Look at both armies before you go in. If theirs is bigger, wait for the rest of yours or for a better spot.', miss: m => `${many(m.army)} into ${many(m.enemy)}`, colour: RED, lane: null, count: true },
];
const ENOUGH = { fights: 4, other: 240 };   // chances before a habit is judged: 4 fights, or four minutes
/** A habit's picture, in a colour that says how it's going. */
const badge = (h, colour, size = 'w-9 h-9') => `<span class="${size} shrink-0 rounded-lg grid place-items-center" style="color:${colour};background:${colour}1f">${icon(h.pic, 'w-[58%] h-[58%]')}</span>`;

export default function mount(root, { sample, inApp = false }) {
    const app = inApp ? host(m => fromApp(m)) : null;
    if (inApp && ! app) { location.replace('/sc2/review'); return; }   // opened in a browser
    const s = { games: [], open: null, mode: 'all', busy: 0, skipped: [], fight: null, chart: 'army', who: null, view: null, library: null, own: [], targets: {}, aims: {}, trail: [], shown: null, source: 0, look: 'steps', group: 'Buildings', draft: null, demo: false, folder: null, watching: false, toons: [], note: '' };
    const race = p => RACE[p.race.slice(0, 4)] ?? p.race;
    let draw;

    /* ---- the builds: ours, and the ones a player writes. Those stay in this browser with the games ---- */
    function find(id) {
        const own = s.own.find(b => b.id === id); if (own) return { ...own, own: true, versions: [{ steps: readOrder(own.text, own.race).steps }] };
        for (const r of RACES) { const b = popular(r).find(q => q.id === id); if (b) return { ...b, race: r, versions: sources(id).length ? sources(id).map(v => ({ ...v, steps: readOrder(v.steps, r).steps })) : [{ outline: true, steps: b.steps.map(([t, name]) => ({ supply: null, t, name, count: 1 })) }] }; }
        return null;
    }
    /** What this player is held against: the build picked for this game, or the one you're practising, or null for the nearest. */
    const picked = (g, p) => { const b = find(s.aims[`${g.key}|${p.id}`] ?? (p.id === g.me ? s.targets[race(p)] : null)); return b && b.race === race(p) ? b : null; };
    const visit = (view, more = {}) => { s.trail.push([s.view, s.shown, s.source]); Object.assign(s, { view, source: 0 }, more); draw(); root.scrollIntoView({ block: 'start' }); };
    const draft = d => visit('edit', { draft: { id: null, name: '', race: mainRace(s.games.filter(g => g.me)) ?? 'Terran', text: '', ...d } });

    /* ---- getting games in ---- */
    async function add(bytes, { toon = null, save = true, name = '' } = {}) {
        const game = await readReplay(bytes), why = unfit(game);
        if (why) { s.skipped.push([name, why]); return null; }
        return take(game, { toon, save: save && bytes });
    }
    function take(game, { toon = null, save = false } = {}) {
        const key = `${game.at}|${game.map}|${Math.round(game.seconds)}`;
        if (s.games.some(g => g.key === key)) return null;
        const g = { key, game, me: null };
        if (toon && ! s.toons.includes(toon)) { s.toons.push(toon); if (save) shelf.remember('toons', s.toons); }
        s.games.push(g);
        s.games.sort((a, b) => b.game.at - a.game.at);
        if (save) shelf.put({ key, at: game.at, bytes: save, me: null });
        return g;
    }
    /** Who "you" are: a name you picked, an account from your folder, or whoever is in most of these games. */
    function settle() {
        const people = {};
        for (const { game } of s.games) for (const p of game.players) if (p.control === 2) people[p.toon] = (people[p.toon] ?? 0) + 1;
        const most = Object.entries(people).sort((a, b) => b[1] - a[1])[0];
        const usual = most && (s.games.length === 1 ? null : most[1] > s.games.length / 2 && most[1] > 1 ? most[0] : null);
        for (const g of s.games) {
            const ps = g.game.players.filter(p => ! p.observe), humans = ps.filter(p => p.control === 2);
            const me = ps.find(p => p.id === g.picked) ?? ps.find(p => s.toons.includes(p.toon)) ?? ps.find(p => p.toon === usual) ?? (humans.length === 1 ? humans[0] : null);
            if (me && g.me !== me.id) { g.me = me.id; g.r = review(g.game, me.id); }
            g.ai = ! ps.some(p => p.control === 2 && me && p.team !== me.team);
        }
    }
    async function files(list) {
        list = list.sort((a, b) => b.file.lastModified - a.file.lastModified).slice(0, shelf.KEEP);
        s.busy = list.length; if (! app) s.skipped = []; draw();
        const fresh = [];
        for (const { file, toon } of list) {
            try { const g = file.size < 20e6 ? await add(await file.arrayBuffer(), { toon, name: file.name, save: ! app }) : null; if (g) fresh.push(g); }
            catch (e) { s.skipped.push([file.name, e.message === 'too old' ? 'It\'s from before 2013, when replays held much less.' : 'We couldn\'t read it.']); }
            if (--s.busy % 5 === 0) { if (app) settle(); draw(); }
        }
        for (const old of s.games.splice(shelf.KEEP)) shelf.drop(old.key);
        settle(); draw();
        return fresh;
    }

    /* ---- the folder: connect it once, and new games come in while the page is open ---- */
    const seen = new Set();
    async function scan(all) {
        const list = [];
        for await (const f of shelf.folder(s.folder)) { const id = f.file.name + f.file.lastModified; if (! seen.has(id)) { seen.add(id); list.push(f); } }
        if (! list.length) return;
        const fresh = await files(list);
        if (! all && fresh.length === 1 && fresh[0].me) { s.open = fresh[0].key; s.note = 'Your last game is in.'; draw(); }
    }
    async function connect(ask) {
        try {
            if (ask) { s.folder = await window.showDirectoryPicker({ id: 'sc2', mode: 'read' }); shelf.remember('folder', s.folder); }
            else if (await s.folder.requestPermission({ mode: 'read' }) !== 'granted') return;
            s.watching = true; leaveDemo();
            await scan(true);
            draw();
            clearInterval(timer); timer = setInterval(() => { if (! root.isConnected) { clearInterval(timer); return; } if (! s.busy) scan(false).catch(() => { s.watching = false; clearInterval(timer); draw(); }); }, 15000);
        } catch (e) { if (e.name !== 'AbortError') { s.note = 'The browser wouldn\'t open that folder. Drop your replays in instead.'; draw(); } }
    }
    let timer;

    /* ---- in the desktop app: it says which replays there are and what was clicked in its menu and list ---- */
    let reading = Promise.resolve();
    function fromApp(m) {
        if (m.type === 'sc2-files') { s.missing = ! m.found; reading = reading.then(() => incoming(m)).catch(() => {}); }
        else if (m.type === 'sc2-show') show(m.tab, m.key || null);
    }
    async function incoming({ files: all, open }) {
        const list = all.filter(f => ! seen.has(`${f.name}${f.at}`)).map(f => { seen.add(`${f.name}${f.at}`); return app.replay(f); }), first = ! s.games.length;
        if (! list.length) return draw();
        leaveDemo();
        // The newest is read and shown before the rest are fetched.
        const [newest] = await files(list.splice(0, 1));
        if (newest && (first ? s.tab === 'Replays' && ! s.open && ! s.view : open && s.view !== 'edit')) { Object.assign(s, { view: null, trail: [] }); go(newest.key); }
        if (list.length) await files(list);
    }
    function show(tab, key) {
        s.tab = tab;
        if (tab === 'Builds') Object.assign(s, { view: key ? 'build' : 'builds', shown: key, source: 0, trail: key ? [['builds', null, 0]] : [] });
        else Object.assign(s, { view: null, trail: [], open: tab === 'Replays' ? key ?? s.games[0]?.key ?? null : null, fight: null, who: null, source: 0, note: '' });
        draw(); scrollTo(0, 0);
    }
    /** The app's list: every game, or every build. Which tab is open follows the page, so a link in it moves the menu too. */
    function tell() {
        if (! app || s.demo) return;
        const cut = (t, n = 90) => String(t).slice(0, n), when = g => (g.game.at ? new Date(g.game.at * 1000).toLocaleString('en-GB', { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' }) : '');
        app.list({
            tab: s.view ? 'Builds' : s.open ? 'Replays' : s.games.length ? 'Practise' : s.tab,
            open: s.view === 'build' ? s.shown : s.view ? null : s.open,
            busy: s.busy,
            games: s.games.map(g => {
                const m = me(g), ps = g.game.players.filter(p => ! p.observe), them = m ? ps.filter(p => p.team !== m.team) : [], us = m ? ps.filter(p => p.team === m.team) : [];
                const sizes = m && us.length === 1 && them.length === 1 ? `${race(m)[0]}v${race(them[0])[0]}` : `${us.length || Math.ceil(ps.length / 2)}v${them.length || Math.floor(ps.length / 2)}`;
                return { key: g.key, title: cut(`${sizes} \u00b7 ${g.game.map}`), sub: cut([when(g), them.length === 1 ? `vs ${them[0].control === 2 ? them[0].name : 'the computer'}` : clock(g.game.seconds)].filter(Boolean).join(' \u00b7 ')), won: m?.result === 1 ? 1 : m?.result === 2 ? -1 : 0 };
            }),
            builds: [...s.own.map(b => ({ key: b.id, title: cut(b.name), sub: `${b.race} \u00b7 yours` })), ...RACES.flatMap(r => popular(r).map(b => ({ key: b.id, title: cut(b.name), sub: r })))],
        });
    }
    function leaveDemo() { if (s.demo) Object.assign(s, { demo: false, games: [], open: null, toons: [], aims: {} }); }

    /* ---- small pieces ---- */
    const bar = (you, others, goal) => `<div class="relative h-3 rounded-full bg-white/[.08]">
        <div class="absolute inset-y-0 left-0 rounded-full" style="width:${you}%;background:${you >= goal ? GREEN : GOLD}"></div>
        ${others === null ? '' : `<span class="absolute -top-1 w-[3px] h-5 rounded bg-white" style="left:${others}%" title="Others ${others}%"></span>`}
        <span class="absolute -top-1 h-5 border-l-2 border-dashed border-white/50" style="left:${goal}%" title="Goal ${goal}%"></span></div>`;
    const word = p => (p.result === 1 ? ['Win', GREEN] : p.result === 2 ? ['Loss', RED] : ['No result', GREY]);
    const me = g => g.game.players.find(p => p.id === g.me);
    /** Who played whom, as race emblems, your side first. */
    const sides = g => { const ps = g.game.players.filter(p => ! p.observe), m = me(g); return m ? `<span class="inline-flex flex-wrap items-center gap-1">${[ps.filter(p => p.team === m.team), ps.filter(p => p.team !== m.team)].map(t => t.map(p => emblem(race(p), 'w-[18px] h-[18px]')).join('')).join('<span class="text-[11px] text-white/50 px-0.5">v</span>')}</span>` : ''; };
    const day = g => (s.demo || ! g.game.at ? '' : new Date(g.game.at * 1000).toLocaleDateString('en-GB', { day: 'numeric', month: 'short' }));

    /** One habit over several games: you, and the other people who were in them. */
    function tally(habit, games) {
        const sum = { chances: 0, missed: 0 }, other = { chances: 0, missed: 0 }, misses = [];
        for (const g of games) {
            const h = g.r.habits[g.me][habit.id];
            if (h) { sum.chances += h.chances; sum.missed += h.missed; for (const m of h.misses) misses.push({ g, m }); }
            for (const p of g.game.players) { const o = p.id !== g.me && p.control === 2 && g.r.habits[p.id]?.[habit.id]; if (o) { other.chances += o.chances; other.missed += o.missed; } }
        }
        const need = ENOUGH[habit.id] ?? ENOUGH.other;
        return { habit, you: sum.chances >= need ? percent(sum) : null, others: other.chances >= need * 2 ? percent(other) : null, misses, ...sum };
    }
    const mainRace = games => { const n = {}; for (const g of games) { const r = race(me(g)); n[r] = (n[r] ?? 0) + 1; } return Object.entries(n).sort((a, b) => b[1] - a[1])[0]?.[0]; };

    /* ---- the first page: what to practise, then the games ---- */
    function improve(list) {
        const r = mainRace(list), games = list.filter(g => race(me(g)) === r).slice(0, 10);
        const all = HABITS.map(h => tally(h, games)).filter(t => t.chances > 0 && ! (r === 'Zerg' ? t.habit.id === 'workers' : t.habit.id === 'larvae'));
        const judged = all.filter(t => t.you !== null), now = judged.find(t => t.you < GOALS[t.habit.id]);
        // Worth a look: long, and early, when it costs the most. Two from a game, and no two at the same time.
        const score = m => (m.secs ?? (m.enemy - m.army) / 50) / (1 + m.t / 240), picked = t => {
            const out = [];
            for (const q of [...t.misses].sort((a, b) => score(b.m) - score(a.m))) {
                const same = out.filter(o => o.g === q.g);
                if (same.length < 2 && ! same.some(o => q.m.t < o.m.t + (o.m.secs ?? 0) && o.m.t < q.m.t + (q.m.secs ?? 0))) out.push(q);
                if (out.length === 6) break;
            }
            return out;
        };
        const moments = t => picked(t).map(({ g, m }) => `<button data-open="${esc(g.key)}" class="group flex items-center gap-3 text-left rounded-lg bg-black/25 ring-1 ring-inset ring-white/[.07] hover:ring-white/25 px-3 py-2.5 transition">
                <span class="min-w-0 flex-1"><span class="flex items-baseline gap-2"><b class="text-[16px] text-ink tabular-nums">${clock(m.t)}</b><span class="text-[12.5px] text-ink">${m.secs ? `${long(m.secs)}, ` : ''}${t.habit.miss(m)}</span></span>
                <span class="block text-[12px] text-ink-muted truncate">${esc(g.game.map)}</span></span>${icon('next', 'w-4 h-4', 'text-white/40 group-hover:text-ink')}</button>`).join('');
        const row = t => { const c = t.you === null ? GREY : t.you >= GOALS[t.habit.id] ? GREEN : GOLD; return `<div class="grid grid-cols-[36px_minmax(0,1fr)_44px] sm:grid-cols-[36px_200px_minmax(0,1fr)_48px] gap-x-3.5 gap-y-2.5 items-center px-5 py-3.5 ${t === now ? 'bg-white/[.03]' : ''}">
                ${badge(t.habit, c)}<span class="text-[14px] font-semibold text-ink leading-snug">${t.habit.name(r)}</span>
                <span class="order-4 sm:order-none col-span-3 sm:col-span-1">${t.you === null ? '<span class="text-[12.5px] text-ink-muted">Not enough yet to say</span>' : bar(t.you, t.others, GOALS[t.habit.id])}</span>
                <span class="text-right text-[15px] font-bold text-ink tabular-nums">${t.you === null ? '' : `${t.you}%`}</span></div>`; };
        const key = others => `<p class="flex flex-wrap gap-x-5 gap-y-1 text-[12px] text-ink-muted mt-3">${others === null ? '' : `<span><b class="inline-block w-[3px] h-3 bg-white rounded mr-1.5 align-[-1px]"></b>Others in your games${typeof others === 'number' ? ` ${others}%` : ''}</span>`}<span><b class="inline-block h-3 border-l-2 border-dashed border-white/60 mr-1.5 align-[-1px]"></b>Goal${typeof others === 'number' || others === null ? ` ${GOALS[now.habit.id]}%` : ''}</span></p>`;
        return `${now ? `<section class="relative overflow-hidden rounded-xl ring-1 ring-inset ring-white/[.08] p-5 sm:p-7" style="background:radial-gradient(circle at 100% 0%, ${BLUE}38, transparent 55%), linear-gradient(170deg, #1f2730, #181818 70%)">
                <span class="absolute -right-6 -top-8 opacity-[.07] text-ink pointer-events-none">${icon(now.habit.pic, 'w-56 h-56')}</span>
                <p class="relative flex items-center gap-2 text-[13px] font-semibold text-ink">${emblem(r)}Practise this next</p>
                <h2 class="relative font-display text-[28px] sm:text-4xl text-ink mt-2.5 leading-tight">${now.habit.name(r)}</h2>
                <p class="relative mt-4 mb-3.5 text-[14px] text-ink-muted"><span class="text-[28px] font-extrabold text-ink tabular-nums align-[-2px] mr-2">${now.you}%</span>${now.habit.what}.</p>
                <div class="relative">${bar(now.you, now.others, GOALS[now.habit.id])}${key(now.others)}</div>
                <p class="relative flex gap-3 text-[14.5px] leading-relaxed text-ink mt-5 rounded-lg bg-black/25 px-4 py-3">${icon('aim', 'w-5 h-5', 'text-gold-light mt-0.5')}<span>${now.habit.how(r)}</span></p>
                <p class="relative text-[13px] font-semibold text-ink mt-6 mb-2.5">Go and look at these</p>
                <div class="relative grid sm:grid-cols-2 lg:grid-cols-3 gap-2">${moments(now)}</div></section>`
            : judged.length ? `<section class="${PANEL} p-6 flex items-center gap-4">${badge({ pic: 'check' }, GREEN, 'w-12 h-12')}<div><h2 class="font-display text-2xl text-ink">You're at the goal on everything we can judge</h2><p class="text-[14px] text-ink-muted mt-1">Add more games, especially close ones.</p></div></section>` : ''}
            ${heading('All your habits', `Your last ${games.length === 1 ? 'game' : `${games.length} games`} as ${esc(r)}. They're in order: each one helps the ones below it.`)}
            <div class="${PANEL} divide-y divide-white/[.06] overflow-hidden">${all.map(row).join('')}</div>`;
    }
    /** The build you're practising: how much of its opening was on time each game, and the steps that usually come late. */
    function practising(list) {
        const r = mainRace(list), b = find(s.targets[r]); if (! b) return `<div class="${PANEL} px-5 py-4 mt-10 flex flex-wrap items-center gap-x-4 gap-y-3">${badge({ pic: 'steps' }, GOLD, 'w-11 h-11')}<p class="text-[14px] text-ink flex-1 min-w-[200px]"><b class="block text-[15.5px]">Practise one build</b><span class="text-ink-muted">Pick one and every game shows how close your opening was.</span></p>${button(`data-view="${r}"`, 'Pick a build', null, 'primary')}${button('data-new', 'Make your own', 'plus', 'ghost')}</div>`;
        const games = list.filter(g => race(me(g)) === r && g.r.matches[g.me]).slice(0, 10).map(g => ({ g, q: alongside(b.versions[0].steps, g.r.made[g.me], g.game.seconds) })), step = {};
        for (const { q } of games) for (const x of q.rows) if (x.late !== null && ! MINOR.test(x.name)) (step[`${x.name}|${x.n}`] ??= { x, all: [] }).all.push(x.late);
        const late = Object.values(step).filter(q => q.all.length >= Math.max(1, games.length / 2)).slice(0, 10).map(q => ({ ...q, by: q.all.reduce((a, v) => a + v, 0) / q.all.length })), top = Math.max(60, ...late.map(q => q.by));
        return `${heading('The build you\'re practising', '', link(`data-view="${r}"`, 'Change it'))}
            <div class="${PANEL} overflow-hidden"><button data-build="${esc(b.id)}" class="w-full flex items-center gap-3 px-5 py-4 text-left hover:bg-white/[.04] border-b border-white/[.06]">${emblem(b.race, 'w-9 h-9')}<span class="min-w-0 flex-1"><span class="block text-[16px] font-bold text-ink truncate">${esc(b.name)}</span><span class="block text-[12.5px] text-ink-muted">Full build order</span></span>${icon('next', 'w-4 h-4', 'text-white/40')}</button>
            <div class="grid sm:grid-cols-2 gap-x-8 gap-y-6 p-5"><div><p class="text-[13px] font-semibold text-ink mb-3">Opening steps on time <span class="font-normal text-ink-muted">newest first</span></p><div class="space-y-1">${games.map(({ g, q }) => `<button data-open="${esc(g.key)}" class="w-full grid grid-cols-[minmax(0,1.1fr)_minmax(0,1fr)_50px] items-center gap-3 text-[13px] text-left hover:bg-white/[.05] rounded-md px-1.5 -mx-1.5 py-1"><span class="truncate text-ink-muted">${esc(g.game.map)}</span><span class="h-2 rounded-full bg-white/[.08] overflow-hidden"><i class="block h-full rounded-full" style="width:${q.ok / Math.max(1, q.judged) * 100}%;background:${GREEN}"></i></span><span class="text-right text-ink tabular-nums">${q.ok} of ${q.judged}</span></button>`).join('')}</div></div>
            <div><p class="text-[13px] font-semibold text-ink mb-3">How late each step usually is</p><div class="space-y-1.5">${late.map(({ x, by }) => `<div class="grid grid-cols-[24px_112px_minmax(0,1fr)_50px] items-center gap-2.5 text-[13px]">${tile(x.name, 'w-6 h-6')}<span class="truncate text-ink">${esc(nth(x.name, x.n))}</span><span class="h-2 rounded-full bg-white/[.08] overflow-hidden"><i class="block h-full rounded-full" style="width:${Math.max(3, Math.max(0, by) / top * 100)}%;background:${shade(by, x.t)}"></i></span><span class="text-right text-ink tabular-nums">${gap(by)}</span></div>`).join('') || '<p class="text-[13px] text-ink-muted">Its steps have no times, so there\'s nothing to be late for.</p>'}</div></div></div></div>`;
    }
    /** Which popular builds you play, and how they go. */
    function yours(list) {
        const n = {}; for (const g of list) { const x = g.r.matches[g.me]; if (! x) continue; const k = x.level === 'none' ? 'Your own' : x.name, q = n[k] ??= { race: race(me(g)), id: x.level === 'none' ? null : x.id, all: 0, won: 0 }; q.all++; if (me(g).result === 1) q.won++; }
        const rows = Object.entries(n).sort((a, b) => b[1].all - a[1].all), top = rows[0]?.[1].all;
        return rows.length ? `${heading('What you\'ve been playing', '', link('data-view=""', 'All builds'))}
            <div class="${PANEL} divide-y divide-white/[.06] overflow-hidden">${rows.slice(0, 7).map(([k, q]) => { const inside = `${emblem(q.race, 'w-7 h-7')}<span class="text-[14px] text-ink truncate">${k}</span><span class="order-4 sm:order-none col-span-3 sm:col-span-1"><span class="block" style="width:${Math.max(12, q.all / top * 100)}%">${record(q.won, q.all)}</span></span><span class="text-right text-[13px] text-ink-muted tabular-nums">${q.won} won of ${q.all}</span>`, cls = 'w-full grid grid-cols-[28px_minmax(0,1fr)_84px] sm:grid-cols-[28px_minmax(0,1.3fr)_minmax(0,1fr)_84px] items-center gap-x-3 gap-y-2 px-5 py-3 text-left'; return q.id ? `<button data-build="${q.id}" class="${cls} hover:bg-white/[.04]">${inside}</button>` : `<div class="${cls}">${inside}</div>`; }).join('')}</div>
            <p class="text-[12px] text-white/50 mt-2">A few games can't tell you which build is best.</p>` : '';
    }
    const gameRow = g => {
        const m = me(g), [w, c] = m ? word(m) : ['', '#555'], x = m && g.r.matches[g.me], date = day(g);
        const dots = m ? HABITS.map(h => { const t = g.r.habits[g.me][h.id], p = t && t.chances >= (h.count ? 1 : 120) ? percent(t) : null, colour = p === null ? '#666666' : p >= GOALS[h.id] ? GREEN : GOLD; return t ? `<span title="${h.name(race(m))}: ${p === null ? 'too little to say' : `${p}%`}">${badge(h, colour, 'w-6 h-6')}</span>` : ''; }).join('') : '';
        return `<button data-open="${esc(g.key)}" class="group relative w-full grid grid-cols-[minmax(0,1fr)_auto] sm:grid-cols-[62px_minmax(0,1fr)_150px_104px_16px] items-center gap-x-4 gap-y-2 text-left pl-6 pr-4 py-3 hover:bg-white/[.04]">
            <i class="absolute left-0 inset-y-0 w-[3px]" style="background:${c}"></i>
            <span class="hidden sm:block text-[13.5px] font-bold leading-tight" style="color:${c === RED ? '#FF8F88' : c}">${w}</span>
            <span class="min-w-0"><span class="block text-[14.5px] font-semibold text-ink truncate"><b class="sm:hidden" style="color:${c === RED ? '#FF8F88' : c}">${w} </b>${esc(g.game.map)}</span><span class="block text-[12.5px] text-ink-muted truncate">${[clock(g.game.seconds), date, g.ai ? 'vs computer' : '', x && x.level !== 'none' ? x.name : ''].filter(Boolean).join(' \u00b7 ')}</span></span>
            <span class="text-[13px] text-ink-muted justify-self-end sm:justify-self-start">${m ? sides(g) : 'Which one is you?'}</span>
            <span class="flex gap-1 col-span-2 sm:col-span-1">${dots}</span>${icon('next', 'w-4 h-4', 'hidden sm:block text-white/30 group-hover:text-ink')}</button>`;
    };

    /* ---- one game ---- */
    let W = 1000;   // drawn at the size it's shown, so the words on it stay readable on a phone
    /** The line and the note that follow a finger or a pointer over a chart. */
    const cross = '<i data-cross class="hidden absolute top-0 bottom-0 w-px bg-white/50 pointer-events-none"></i><span data-tip class="hidden absolute top-0 z-10 rounded-lg bg-[#0d0d0d] ring-1 ring-white/20 px-3 py-2 text-[12.5px] text-ink whitespace-nowrap pointer-events-none shadow-lg"></span>';
    function line(g) {
        const { r, game } = g, x = t => t / game.seconds * W, top = Math.max(500, ...r.lead.map(l => Math.abs(l.all))), y = v => 90 - v / top * 80;
        const pts = r.lead.map(l => `${x(l.t).toFixed(1)},${y(l.all).toFixed(1)}`).join(' '), end = x(r.lead.at(-1)?.t ?? 0);
        const lanes = HABITS.filter(h => h.lane && r.habits[g.me][h.id]);
        const size = f => 7 + Math.min(17, Math.sqrt(f.lost + f.killed) / 6);
        const mark = [1, 2, 3, 5, 10].find(m => game.seconds / 60 / m <= (W < 600 ? 5 : 8)) * 60, ticks = [];
        for (let t = mark; t < game.seconds; t += mark) ticks.push(t);
        const H = 236 + lanes.length * 26;
        return `<div data-plot="lead" class="relative" style="touch-action:pan-y"><svg viewBox="0 0 ${W} ${H}" class="w-full block" role="img" aria-label="Who was ahead through the game">
            <defs>${[['gu', BLUE, .75, .12], ['gd', RED, .12, .75]].map(([id, c, a, b]) => `<linearGradient id="${id}" x1="0" x2="0" y1="0" y2="1"><stop offset="0" stop-color="${c}" stop-opacity="${a}"/><stop offset="1" stop-color="${c}" stop-opacity="${b}"/></linearGradient>`).join('')}<clipPath id="up"><rect width="${W}" height="90"/></clipPath><clipPath id="down"><rect y="90" width="${W}" height="90"/></clipPath></defs>
            ${ticks.map(t => `<line x1="${x(t)}" x2="${x(t)}" y1="0" y2="${H - 22}" stroke="#fff" stroke-opacity=".06"/><text x="${x(t)}" y="${H - 6}" fill="#8a8a8a" font-size="13" text-anchor="middle">${clock(t)}</text>`).join('')}
            ${r.turn?.t ? `<line x1="${x(r.turn.t)}" x2="${x(r.turn.t)}" y1="0" y2="180" stroke="${GOLD}" stroke-width="2" stroke-dasharray="5 4"/>` : ''}
            <polygon points="0,90 ${pts} ${end},90" fill="url(#gu)" clip-path="url(#up)"/><polygon points="0,90 ${pts} ${end},90" fill="url(#gd)" clip-path="url(#down)"/><polyline points="${pts}" fill="none" stroke="${BLUE}" stroke-width="2" stroke-linejoin="round" clip-path="url(#up)"/><polyline points="${pts}" fill="none" stroke="${RED}" stroke-width="2" stroke-linejoin="round" clip-path="url(#down)"/>
            <line x1="0" x2="${W}" y1="90" y2="90" stroke="#fff" stroke-opacity=".35"/>
            <text x="4" y="15" fill="${BLUE}" font-size="13" font-weight="600">You're ahead</text><text x="4" y="176" fill="#FF8F88" font-size="13" font-weight="600">They're ahead</text>
            ${r.fights.map((f, i) => `<g data-fight="${i}" class="cursor-pointer" role="button" tabindex="0" aria-label="Fight at ${clock(f.t)}"><rect x="${x(f.t) - 16}" y="186" width="32" height="38" fill="transparent"/><circle cx="${x(f.t)}" cy="205" r="${size(f) * .75}" fill="${f.killed >= f.lost ? GREEN : RED}" fill-opacity="${f.in ? 1 : .35}" stroke="#fff" stroke-width="${s.fight === i ? 3 : 0}"/></g>`).join('')}
            ${lanes.map((h, n) => { const top = 230 + n * 26; return `<rect x="0" y="${top}" width="${W}" height="12" rx="6" fill="#fff" fill-opacity=".05"/>${r.habits[g.me][h.id].misses.map(m => `<rect x="${x(m.t)}" y="${top}" width="${Math.max(4, x(m.secs))}" height="12" rx="3" fill="${h.colour}"><title>${clock(m.t)}, ${long(m.secs)}, ${h.miss(m)}</title></rect>`).join('')}`; }).join('')}
        </svg>${cross}</div>
        <div class="flex flex-wrap gap-x-5 gap-y-1.5 mt-3 text-[12px] text-ink-muted"><span><i class="inline-block w-2.5 h-2.5 rounded-full mr-1.5" style="background:${GREEN}"></i>Fight you won</span><span><i class="inline-block w-2.5 h-2.5 rounded-full mr-1.5" style="background:${RED}"></i>Fight you lost</span>${lanes.map(h => `<span><i class="inline-block w-3.5 h-2 rounded-sm mr-1.5" style="background:${h.colour}"></i>${h.lane}</span>`).join('')}</div>`;
    }
    function battle(g) {
        const { r } = g; if (! r.fights.length) return '';
        const pad = 8, b = r.box, w = b.right - b.left + pad * 2, h = b.top - b.bottom + pad * 2, X = v => v - b.left + pad, Y = v => b.top - v + pad;
        const i = Math.min(s.fight ?? worst(g), r.fights.length - 1), f = r.fights[i], most = Math.max(f.us.before, f.us.after, f.them.before, f.them.after, 1), m = me(g), alone = f.owners.filter(o => g.game.players.find(p => p.id === o)?.team === m.team).length < 2;
        // Before is the whole bar, what was left is the solid part, and what was made while they fought is on the end.
        const left = (before, after, lost, top, colour) => { const kept = Math.min(after, Math.max(0, before - lost)), made = Math.max(0, after - kept); return `<span class="flex h-3 w-full rounded-full overflow-hidden bg-white/[.05]"><i style="width:${kept / top * 100}%;background:${colour}"></i><i style="width:${Math.max(0, before - kept) / top * 100}%;background:repeating-linear-gradient(135deg, ${colour}77 0 3px, transparent 3px 6px)"></i><i style="width:${made / top * 100}%;background:${colour};box-shadow:inset 2px 0 #1b1b1b;opacity:.55"></i></span>`; };
        const side = (q, name, colour) => {
            const top = Math.max(1, ...[f.us, f.them].flatMap(z => z.rows.map(u => Math.max(u.before, u.after, u.before - u.lost + u.after)))), rows = q.rows.slice(0, 8);
            return `<div class="min-w-0"><p class="flex items-baseline justify-between gap-3 mb-1.5"><span class="text-[13.5px] font-semibold" style="color:${colour === RED ? '#FF8F88' : colour}">${name}</span><span class="text-[13px] text-ink-muted tabular-nums"><b class="text-[17px] text-ink">${many(q.before)}</b> &rarr; <b class="text-[17px] text-ink">${many(q.after)}</b></span></p>
                ${left(q.before, q.after, Math.max(0, q.before - q.after), most, colour)}
                <p class="flex justify-between text-[11.5px] text-white/50 mt-1"><span>Army, in resources</span><span>before &rarr; after</span></p>
                <div class="mt-3 space-y-1.5">${rows.map(u => `<div class="grid grid-cols-[24px_84px_minmax(0,1fr)_62px] items-center gap-2.5 text-[13px]">${tile(u.name, 'w-6 h-6')}<span class="text-ink truncate">${esc(u.name)}</span>${left(u.before, u.after, u.lost, top, colour)}<span class="text-right text-ink tabular-nums">${u.before} &rarr; ${u.after}</span></div>`).join('') || '<p class="text-[13px] text-white/50">No army</p>'}
                ${q.rows.length > 8 ? `<p class="text-[12px] text-white/50">and ${q.rows.length - 8} more kinds</p>` : ''}</div>
                ${q.rest.length ? `<p class="text-[12.5px] text-ink-muted mt-3">Also lost ${q.rest.slice(0, 4).map(([n, c]) => `${c} ${esc(c < 2 || /s$/.test(n) ? n : /[^aeiou]y$/.test(n) ? n.replace(/y$/, 'ies') : `${n}s`)}`).join(', ')}</p>` : ''}</div>`;
        };
        return `${heading('Fights', `${r.fights.length === 1 ? 'One fight' : `${r.fights.length} fights`} worth looking at. Pick one on the map.`)}<div class="${PANEL} p-5 grid sm:grid-cols-[220px_minmax(0,1fr)] gap-6">
            <svg viewBox="0 0 ${w} ${h}" class="w-full max-w-[240px] mx-auto rounded-lg bg-[#101318] ring-1 ring-white/[.08]" role="img" aria-label="Where the fights were">
                ${r.minerals.map(([x, y, gas]) => `<circle cx="${X(x)}" cy="${Y(y)}" r="${w / 130}" fill="${gas ? '#3DBB78' : '#5EC8F2'}" fill-opacity=".45"/>`).join('')}
                ${g.game.players.map(p => (r.bases[p.id] ?? []).filter(q => q.from <= f.t && (q.end === null || q.end >= f.t)).map(q => `<rect x="${X(q.x) - w / 48}" y="${Y(q.y) - w / 48}" width="${w / 24}" height="${w / 24}" rx="${w / 160}" fill="${p.team === m.team ? BLUE : RED}" fill-opacity="${p.id === g.me ? 1 : .5}"/>`).join('')).join('')}
                ${r.fights.map((q, n) => `<g data-fight="${n}" class="cursor-pointer" opacity="${n === i ? 1 : .55}"><circle cx="${X(q.x)}" cy="${Y(q.y)}" r="${w / 30}" fill="${q.killed >= q.lost ? GREEN : RED}" stroke="#fff" stroke-width="${n === i ? w / 100 : 0}"/><text x="${X(q.x)}" y="${Y(q.y) + w / 75}" font-size="${w / 26}" font-weight="700" fill="#000" text-anchor="middle">${n + 1}</text></g>`).join('')}</svg>
            <div><div class="flex flex-wrap items-center gap-x-3 gap-y-1"><p class="text-[24px] font-extrabold text-ink tabular-nums">${clock(f.t)}</p><p class="text-[12px] font-semibold rounded-full px-2.5 py-1" style="color:${f.killed >= f.lost ? GREEN : '#FF8F88'};background:${f.killed >= f.lost ? GREEN : RED}22">${f.killed >= f.lost ? 'Won' : 'Lost'}</p><p class="text-[13px] text-ink-muted">${f.home ? 'At your side\'s base' : 'Away from home'}${f.in ? '' : ', without you'}</p>
                <span class="ml-auto flex gap-1"><button data-fight="${Math.max(0, i - 1)}" ${i ? '' : 'disabled'} class="w-8 h-8 grid place-items-center rounded-full bg-white/[.08] hover:bg-white/[.16] disabled:opacity-30 text-ink" aria-label="Fight before">${icon('back')}</button><button data-fight="${Math.min(r.fights.length - 1, i + 1)}" ${i < r.fights.length - 1 ? '' : 'disabled'} class="w-8 h-8 grid place-items-center rounded-full bg-white/[.08] hover:bg-white/[.16] disabled:opacity-30 text-ink" aria-label="Next fight">${icon('next')}</button></span></div>
                <div class="grid lg:grid-cols-2 gap-x-7 gap-y-6 mt-4">${side(f.us, alone ? 'You' : 'Your side', BLUE)}${side(f.them, 'Them', RED)}</div>
                <p class="flex flex-wrap gap-x-4 gap-y-1 mt-5 text-[12px] text-white/50"><span><i class="inline-block w-4 h-2 rounded-sm mr-1.5 bg-white/70"></i>Left after</span><span><i class="inline-block w-4 h-2 rounded-sm mr-1.5" style="background:repeating-linear-gradient(135deg, #fff9 0 3px, transparent 3px 6px)"></i>Lost</span><span><i class="inline-block w-4 h-2 rounded-sm mr-1.5 bg-white/40"></i>Made meanwhile</span><span>The whole army of everyone who was in it, before and after.</span></p></div></div>`;
    }
    function decided(g, m) {
        const { t, fight, by } = g.r.turn, won = m.result === 1, f = fight === null ? null : g.r.fights[fight], us = g.game.players.length > 2 ? 'Your side' : 'You';
        const first = t === null ? (won ? `${us} led from the start.` : 'They led from the start.') : `<span style="color:${GOLD}">${clock(t)}</span> was the last time it was close.`;
        return `${first}${f ? ` The fight at <button data-fight="${fight}" class="font-bold underline decoration-white/40 tabular-nums">${clock(f.t)}</button> ${won ? 'did the most for you' : 'cost the most'}, <b class="tabular-nums">${many(by)}</b> resources ${won ? 'up' : 'down'}.` : ''}`;
    }
    const worst = g => { if (g.r.turn?.fight != null) return g.r.turn.fight; let k = 0; g.r.fights.forEach((f, i) => { const v = q => (q.in ? 1 : .2) * Math.abs(q.lost - q.killed); if (v(f) > v(g.r.fights[k])) k = i; }); return k; };

    const CHARTS = { army: ['Army', r => r.army], workers: ['Workers', r => r.workers], income: ['Income', r => r.income + r.gasIncome], minerals: ['Bank', r => r.minerals] };
    function chart(g) {
        const [, f] = CHARTS[s.chart], m = me(g), ps = g.game.players.filter(p => ! p.observe), top = Math.max(1, ...ps.flatMap(p => g.r.rows[p.id].map(f))), end = g.game.seconds;
        const path = p => g.r.rows[p.id].map((r, i) => `${i ? 'L' : 'M'}${(r.t / end * W).toFixed(1)} ${(205 - f(r) / top * 190).toFixed(1)}`).join('');
        const step = [1, 2, 3, 5, 10].find(q => end / 60 / q <= (W < 600 ? 5 : 8)) * 60, ticks = []; for (let t = step; t < end; t += step) ticks.push(t);
        const mineLine = path(m), last = g.r.rows[m.id].at(-1)?.t ?? 0;
        return `${heading('You against them')}<div class="${PANEL} p-5">${segments('chart', Object.entries(CHARTS).map(([k, [n]]) => [k, n]), s.chart)}
            <div data-plot="chart" class="relative mt-5" style="touch-action:pan-y"><svg viewBox="0 0 ${W} 232" class="w-full block" role="img" aria-label="${CHARTS[s.chart][0]} for each player"><defs><linearGradient id="gm" x1="0" x2="0" y1="0" y2="1"><stop offset="0" stop-color="${BLUE}" stop-opacity=".35"/><stop offset="1" stop-color="${BLUE}" stop-opacity="0"/></linearGradient></defs>
                ${[0, .5, 1].map(q => `<line x1="0" x2="${W}" y1="${205 - q * 190}" y2="${205 - q * 190}" stroke="#fff" stroke-opacity="${q ? .07 : .2}"/>${q ? `<text x="0" y="${200 - q * 190 + (q === 1 ? 19 : 0)}" font-size="12.5" fill="#9a9a9a">${many(top * q)}</text>` : ''}`).join('')}
                ${ticks.map(t => `<text x="${t / end * W}" y="225" font-size="12.5" fill="#9a9a9a" text-anchor="middle">${clock(t)}</text>`).join('')}
                <path d="${mineLine}L${(last / end * W).toFixed(1)} 205L0 205Z" fill="url(#gm)"/>
                ${[...ps].sort((a, b) => (a.id === g.me) - (b.id === g.me)).map(p => `<path d="${path(p)}" fill="none" stroke="${p.team === m.team ? BLUE : RED}" stroke-opacity="${p.id === g.me ? 1 : .6}" stroke-width="${p.id === g.me ? 3 : 2}" ${p.id !== g.me && p.team === m.team ? 'stroke-dasharray="7 6"' : ''} stroke-linejoin="round"/>`).join('')}</svg>${cross}</div>
            <div class="flex flex-wrap gap-x-5 gap-y-1 mt-3 text-[12px] text-ink-muted"><span><i class="inline-block w-4 h-1 rounded align-middle mr-1.5" style="background:${BLUE}"></i>You</span>${ps.length > 2 ? `<span><i class="inline-block w-4 border-t-2 border-dashed align-middle mr-1.5" style="border-color:${BLUE}"></i>Your side</span>` : ''}<span><i class="inline-block w-4 h-0.5 rounded align-middle mr-1.5" style="background:${RED}"></i>Them</span></div></div>`;
    }
    /** What a chart says at one moment, for the note beside the pointer. */
    function moment(g, which, t) {
        const m = me(g), near = rows => rows.reduce((a, q) => (Math.abs(q.t - t) < Math.abs(a.t - t) ? q : a), rows[0]);
        if (which === 'lead') { const q = near(g.r.lead); return q && `<b class="tabular-nums">${clock(q.t)}</b><br><span style="color:${q.all >= 0 ? BLUE : '#FF8F88'}">${Math.abs(q.all) < 50 ? 'Level' : `${many(Math.abs(q.all))} ${q.all > 0 ? 'ahead' : 'behind'}`}</span>`; }
        const f = CHARTS[s.chart][1], ps = g.game.players.filter(p => ! p.observe && g.r.rows[p.id].length).map(p => ({ p, v: f(near(g.r.rows[p.id])) })).sort((a, b) => b.v - a.v);
        return `<b class="tabular-nums">${clock(t)}</b>${ps.map(({ p, v }) => `<span class="flex justify-between gap-4"><span style="color:${p.team === m.team ? BLUE : '#FF8F88'}">${p === m ? '<b>You</b>' : esc(p.name)}</span><span class="tabular-nums">${many(v)}</span></span>`).join('')}`;
    }
    const MINOR = /^(Supply Depot|Pylon|Overlord|Marine|Zergling|Hellion|Stalker|Adept|Sentry|Reactor|Tech Lab|Bunker|Spore Crawler)$/;
    const shade = (late, t) => (late <= spare(t) ? GREEN : late <= 3 * spare(t) ? GOLD : RED), gap = late => (Math.abs(late) < 5 ? 'on time' : `${late > 0 ? '+' : '-'}${clock(Math.abs(late))}`);
    /** Who a build order came from, with a switch where there are two. */
    const credit = b => { const v = b.versions[s.source] ?? b.versions[0]; if (b.own) return `<p class="flex items-center gap-2 text-[13px] text-ink-muted">${icon('keep')}Your own build, kept in this browser.</p>`;
        const site = u => new URL(u).hostname.replace(/^lotv\./, ''), pic = () => icon('person', 'w-3.5 h-3.5');
        if (v.outline) return `<p class="text-[13px] text-ink-muted leading-relaxed">We haven't found a full guide for this one, so these are the steps that make it.${b.opening ? ` The opening times are from <a href="${esc(b.src[0])}" target="_blank" rel="noopener" class="text-ink hover:underline">${esc(b.opening[0])} on ${site(b.src[0])}</a>, patch ${b.opening[1]}.` : ''} If you have an order you like, paste it in with Copy and change it.</p>`;
        return `<div class="flex flex-wrap items-center gap-x-4 gap-y-2.5">${b.versions.length > 1 ? segments('source', b.versions.map((q, i) => [String(i), esc(q.by), pic()]), String(b.versions.indexOf(v))) : `<span class="inline-flex items-center gap-1.5 text-[13px] font-semibold text-ink">${pic()}By ${esc(v.by)}</span>`}<a href="${esc(v.src)}" target="_blank" rel="noopener" class="inline-flex items-center gap-1.5 text-[12.5px] text-ink-muted hover:text-ink hover:underline">${site(v.src)}, patch ${v.patch}${icon('out', 'w-3.5 h-3.5')}</a></div>${v.patch.startsWith('5.0') ? '' : '<p class="text-[12.5px] mt-2 text-gold-light">This one is from an old patch, so some times may have changed.</p>'}`; };
    /** The whole order, step by step, on its own or beside what a player did. */
    function order(b, made = null, seconds = 0, who = 'You') {
        const { steps } = b.versions[s.source] ?? b.versions[0], q = made && alongside(steps, made, seconds), rows = q ? q.rows : steps, cut = rows.findIndex(x => x.t !== null && x.t > FLUID), last = steps.at(-1)?.t;
        const cols = made ? 'grid-cols-[22px_33px_22px_minmax(0,1fr)_33px_52px] sm:grid-cols-[30px_42px_28px_minmax(0,1fr)_130px_44px_64px]' : 'grid-cols-[30px_44px_28px_minmax(0,1fr)]', narrow = made ? '' : 'max-w-xl';
        const row = (x, i) => { const c = { ok: GREEN, behind: '#E0AE4A', late: '#FF8F88' }[x.state] ?? GREY, off = made && x.at === null, says = ! made ? '' : { missed: 'not built', done: 'built', open: '', over: '', skip: '' }[x.state] ?? gap(x.late), here = q?.slip && x.name === q.slip.name && x.n === q.slip.n, minute = i && x.t !== null && rows[i - 1].t !== null && Math.floor(x.t / 60) > Math.floor(rows[i - 1].t / 60) && i !== cut;
            return `<li class="grid ${cols} items-center gap-x-1.5 sm:gap-x-2.5 px-2 py-1 text-[13px] sm:text-[13.5px] ${here ? 'rounded-lg bg-gold/15 ring-1 ring-inset ring-gold/60' : minute ? 'border-t border-white/[.08]' : ''}"><span class="text-white/50 tabular-nums">${x.supply ?? ''}</span><span class="text-ink-muted tabular-nums">${x.t === null ? '' : clock(x.t)}</span>${tile(x.name, 'w-[22px] h-[22px] sm:w-[26px] sm:h-[26px]', off ? 'opacity-40' : '')}<span class="truncate ${off ? 'text-ink-muted' : 'text-ink'}">${esc(x.name)}${x.count > 1 ? ` <span class="text-ink-muted">x${x.count}</span>` : ''}</span>${made ? `<span class="hidden sm:block h-1.5 rounded-full overflow-hidden ${x.late === null ? '' : 'bg-white/[.07]'}">${x.late > 0 ? `<i class="block h-full rounded-full" style="width:${Math.max(4, Math.min(100, x.late / 90 * 100))}%;background:${c}"></i>` : ''}</span><span class="text-right text-ink tabular-nums">${x.at === null ? '' : clock(x.at)}</span><span class="text-right text-[12px] sm:text-[12.5px] font-semibold tabular-nums whitespace-nowrap" style="color:${c}">${says}</span>` : ''}</li>`; };
        const divide = '<li class="flex items-center gap-3 px-2 pt-5 pb-2 text-[12.5px] text-ink-muted"><i class="h-px w-6 bg-white/20"></i>After 5:00 a build depends on the game, so these are only checked for being built.</li>';
        return `${q?.slip ? `<p class="flex gap-3 text-[14px] text-ink mt-5 rounded-lg bg-gold/10 ring-1 ring-inset ring-gold/30 px-4 py-3">${icon('clockface', 'w-5 h-5', 'text-gold-light')}<span>${who} first fell behind at the ${esc(said(q.slip.name, q.slip.n))}: <b>${clock(q.slip.at)}</b>, and the build has it at <b>${clock(q.slip.t)}</b>.</span></p>` : ''}
            <ol class="mt-4 -mx-2 ${narrow}"><li class="grid ${cols} gap-x-1.5 sm:gap-x-2.5 px-2 pb-2 mb-1 text-[12px] font-semibold text-ink-muted border-b border-white/[.08]"><span class="col-span-2 whitespace-nowrap"><span class="hidden sm:inline">Supply, time</span><span class="sm:hidden">Time</span></span><span class="col-span-2">Step</span>${made ? `<span class="hidden sm:block">How late</span><span class="text-right">${who === 'You' ? 'You' : 'Them'}</span><span></span>` : ''}</li>${rows.map((x, i) => (i === cut ? divide : '') + row(x, i)).join('')}</ol>
            <div class="mt-4 pt-3 border-t border-white/[.08] text-[12px] leading-relaxed text-white/50">${last && last < 200 && ! b.own ? 'This is as far as the source goes. ' : ''}Times are when each step starts. Workers are left out: keep making them the whole way.${made ? ' Not built means not in the first eight minutes.' : ''}</div>`;
    }
    const LEVEL = { follows: ['Following it', GREEN], close: ['Close to it', GOLD], none: ['None of the popular ones', '#8a8a8a'] };
    const STATE = { ok: GREEN, early: GREEN, behind: GOLD, late: RED };
    /** What people call it: a second Nexus is the third base, and the second Barracks is just that. */
    const nth = (name, n) => (/^(Command Center|Nexus|Hatchery)$/.test(name) ? ['', 'Second base', 'Third base', 'Fourth base'][n] ?? `${n + 1}th base` : n > 1 ? `${n}${['', '', 'nd', 'rd'][n] ?? 'th'} ${name}` : name);
    const said = (name, n) => { const w = nth(name, n); return / base$/.test(w) ? w.toLowerCase() : w; };
    /** One player's build order beside the popular build it is nearest to. */
    function builds(g) {
        const { r, game } = g, m = me(g), all = [m, ...game.players.filter(p => ! p.observe && p.id !== g.me)], p = all.find(q => q.id === s.who) ?? m, near = r.matches[p.id], mine = p === m, whose = mine ? 'You' : esc(p.name);
        const until = Math.min(480, game.seconds);
        const head = heading('Build orders', 'Pick a player to see what they built.', link(`data-view="${race(p)}"`, 'All builds'));
        const cards = `<div class="grid grid-cols-2 ${all.length === 4 ? 'lg:grid-cols-4' : 'lg:grid-cols-3'} gap-2 mb-3">${all.map(q => { const y = r.matches[q.id], ours = q.team === m.team, c = ours ? BLUE : '#FF8F88'; return `<button data-who="${q.id}" aria-pressed="${q === p}" class="flex items-center gap-2.5 min-w-0 text-left rounded-xl px-3 py-2.5 transition ring-inset ${q === p ? 'bg-white/[.1] ring-2' : 'bg-surface-1 ring-1 hover:bg-white/[.07]'}" style="--tw-ring-color:${q === p ? c : 'rgba(255,255,255,.07)'}">${emblem(race(q), 'w-8 h-8')}<span class="min-w-0"><span class="block text-[12.5px] font-semibold truncate" style="color:${c}">${q === m ? 'You' : esc(q.name)}</span><span class="block text-[13px] leading-snug ${y && y.level !== 'none' ? 'text-ink' : 'text-ink-muted'}">${! y ? 'Not compared' : y.level === 'none' ? `${q === m ? 'Your' : 'Their'} own build` : y.name}</span></span></button>`; }).join('')}</div>`;
        const list = id => { const seen = {}; return r.builds[id].filter(b => b.t <= until && ! (/^(Supply Depot|Pylon|Refinery|Assimilator|Extractor)$/.test(b.name) && (seen[b.name] = (seen[b.name] ?? 0) + 1) > 1)).slice(0, 30).map(b => `<li class="grid grid-cols-[38px_22px_minmax(0,1fr)] items-center gap-2.5 text-[13px]"><span class="text-ink-muted tabular-nums">${clock(b.t)}</span>${tile(b.name, 'w-[22px] h-[22px]')}<span class="text-ink truncate">${esc(b.name)}</span></li>`).join(''); };
        const everything = fold(`Everything ${mine ? 'you' : whose} started, up to ${clock(until)}`, `<ol class="grid sm:grid-cols-2 gap-x-8 gap-y-1.5">${list(p.id)}</ol>`, 'mt-3');
        if (! near) return `${head}${cards}<p class="${PANEL} p-5 text-[13.5px] text-ink-muted">Our builds are for games that start with 12 workers, so this one isn't compared.</p>${everything}`;

        const b = picked(g, p) ?? find(near.id), chosen = b.id !== near.id, x = b.own ? null : b.id === near.id ? near : { ...against(b, r.builds[p.id], game.seconds), from: null, level: 'chosen' };
        const like = b.id === near.id ? near.score : near.others.find(q => q.id === b.id)?.score, held = alongside((b.versions[s.source] ?? b.versions[0]).steps, r.made[p.id], game.seconds);
        const [word, colour] = b.id === near.id ? LEVEL[near.level] : ['The build you picked', BLUE];
        const choose = `<div class="flex flex-wrap items-center gap-x-5 gap-y-4"><button data-pick="${p.id}" aria-haspopup="dialog" class="group flex items-center gap-3 min-w-0 flex-1 basis-[260px] text-left rounded-xl bg-black/25 ring-1 ring-inset ring-white/15 hover:ring-gold/60 px-3.5 py-3 transition">${emblem(b.race, 'w-10 h-10')}<span class="min-w-0 flex-1"><span class="block text-[12.5px] font-semibold" style="color:${colour}">${word}</span><span class="block text-[17px] font-bold text-ink leading-snug">${esc(b.name)}</span></span><span class="shrink-0 grid place-items-center w-8 h-8 rounded-full bg-white/[.08] group-hover:bg-white/[.16] text-ink" title="Compare with another build">${icon('down')}</span></button>
                <div class="flex gap-3">${like === undefined ? '' : ring(like / 100, like >= 75 ? GREEN : like >= 55 ? GOLD : GREY, `${like}%`, 'match')}${held.judged ? ring(held.ok / held.judged, GREEN, `${held.ok}/${held.judged}`, 'on time') : ''}</div></div>${b.plan ? `<p class="text-[13.5px] text-ink-muted mt-4">${b.plan}</p>` : ''}`;
        const tools = `<div class="flex flex-wrap gap-2 mt-5">${mine && s.targets[race(p)] !== b.id ? button(`data-practise="${esc(b.id)}"`, 'Practise this build', 'aim') : ''}${button(`data-take="${p.id}"`, `Save ${mine ? 'your' : 'their'} opening as a build`, 'keep', 'ghost')}</div>`;
        const steps = `${credit(b)}${order(b, r.made[p.id], game.seconds, mine ? 'You' : 'They')}`;
        const frame = (top, body) => `${head}${cards}<div class="${PANEL} p-4 sm:p-5">${choose}<div class="mt-5">${top}</div>${body}${tools}</div>${respond(g, p)}${everything}`;
        if (! x) return frame('', steps);
        const far = Math.max(...x.rows.map(q => Math.max(q.t ?? 0, q.at ?? 0)).filter(t => t < 600), 300), pos = t => Math.min(100, t / far * 100);
        const spot = q => x.from ? q.name === x.from.step && q.at === x.from.t : x.left && q.name === x.left.name && (x.left.why === 'extra' ? q.extra : (q.n ?? 1) === x.left.n && ! q.extra);
        const rows = [...x.rows, ...x.extra.map(q => ({ ...q, extra: true, n: 1 }))].sort((a, b) => (a.t ?? a.at ?? 999) - (b.t ?? b.at ?? 999));
        const row = q => {
            const c = q.extra ? '#A78BFA' : STATE[q.state], gap = q.t != null && q.at !== null && ! q.extra;
            const note = q.extra ? 'not in it' : q.state === 'missed' ? 'not built' : q.state === 'over' ? '' : q.late === null ? '' : q.late > 5 ? `+${clock(q.late)}` : q.late < -5 ? `-${clock(-q.late)}` : 'on time';
            return `<li class="grid grid-cols-[24px_96px_minmax(0,1fr)_80px] sm:grid-cols-[26px_150px_minmax(0,1fr)_104px] items-center gap-2.5 rounded-md px-2 py-1 ${spot(q) ? 'bg-gold/15 ring-1 ring-gold/60' : ''}">
                ${tile(q.name, 'w-6 h-6', q.at === null ? 'opacity-40' : '')}<span class="text-[13px] truncate ${q.at === null ? 'text-white/50' : 'text-ink'} ${q.mark ? 'font-bold' : ''}">${esc(nth(q.name, q.n))}</span>
                <span class="relative block h-4"><i class="absolute inset-x-0 top-[7px] h-[2px] bg-white/[.07]"></i>${gap ? `<i class="absolute top-[7px] h-[2px]" style="left:${pos(Math.min(q.t, q.at))}%;width:${pos(Math.max(q.t, q.at)) - pos(Math.min(q.t, q.at))}%;background:${c}"></i>` : ''}${q.t != null && ! q.extra ? `<i class="absolute top-[3px] w-2.5 h-2.5 -ml-[5px] rounded-full border-2 border-white/60 bg-[#1b1b1b]" style="left:${pos(q.t)}%" title="Usually ${clock(q.t)}"></i>` : ''}${q.at !== null ? `<i class="absolute top-[3px] w-2.5 h-2.5 -ml-[5px] rounded-full" style="left:${pos(q.at)}%;background:${c}" title="${clock(q.at)}"></i>` : ''}</span>
                <span class="text-right text-[12.5px] tabular-nums"><b class="text-ink font-semibold">${q.at === null ? '' : clock(q.at)}</b> <span class="text-ink-muted">${note}</span></span></li>`;
        };
        const have = mine ? 'You' : 'They';
        const slow = x.rows.filter(q => q.state === 'late' || q.state === 'behind').sort((a, b) => b.late - a.late)[0];
        const pivot = x.from ? `${have} changed at <b>${clock(x.from.t)}</b>. It looked like <b>${x.from.name}</b> until the ${esc(x.from.step)} went up.`
            : ! x.left ? (slow ? `${have} kept to the plan, slowly. The biggest gap was the ${esc(said(slow.name, slow.n))}, <b>${long(slow.late)}</b> late.` : `${have} kept to it all the way.`)
            : x.left.why === 'extra' ? `${have} left it at <b>${clock(x.left.t)}</b>, with ${/^(A|E|I|O|U)/.test(x.left.name) ? 'an' : 'a'} ${esc(x.left.name)} that isn't in this build.`
            : x.left.why === 'late' ? `${have} drifted from it at the ${esc(said(x.left.name, x.left.n))}: usually <b>${clock(x.left.t)}</b>, here <b>${clock(x.left.at)}</b>.`
            : `${have} left it when the ${esc(said(x.left.name, x.left.n))} never came${x.left.t ? `. It's usually started at <b>${clock(x.left.t)}</b>` : ''}.`;
        return frame(`<div class="mb-4">${segments('look', [['steps', 'Step by step', icon('steps', 'w-3.5 h-3.5')], ['glance', 'At a glance', icon('bars', 'w-3.5 h-3.5')]], s.look)}</div>`, s.look === 'steps' ? steps : `${x.level === 'none' ? '' : `<p class="flex gap-3 text-[14px] text-ink rounded-lg bg-gold/10 ring-1 ring-inset ring-gold/30 px-4 py-3">${icon('clockface', 'w-5 h-5', 'text-gold-light')}<span>${pivot}</span></p>`}
                <ol class="mt-4 -mx-2 space-y-0.5">${rows.map(row).join('')}</ol>
                <p class="flex flex-wrap gap-x-4 gap-y-1 mt-4 text-[12px] text-white/50"><span><i class="inline-block w-2.5 h-2.5 rounded-full border-2 border-white/60 mr-1.5 align-[-1px]"></i>Usual time</span><span><i class="inline-block w-2.5 h-2.5 rounded-full mr-1.5 align-[-1px]" style="background:${GREEN}"></i>On time</span><span><i class="inline-block w-2.5 h-2.5 rounded-full mr-1.5 align-[-1px]" style="background:${GOLD}"></i>A bit late</span><span><i class="inline-block w-2.5 h-2.5 rounded-full mr-1.5 align-[-1px]" style="background:${RED}"></i>Very late</span><span><b class="text-ink-muted">Bold</b> is what makes it this build</span></p>`);
    }
    /** What the other side did that needed an answer, and whether it came in time. */
    const THREAT = { 'Dark Templar': 'Dark Templar', 'Cloaked Banshees': 'Banshee', Lurkers: 'Lurker', Battlecruisers: 'Battlecruiser', Carriers: 'Carrier', 'Void Rays': 'Void Ray', Mutalisks: 'Mutalisk' };
    function respond(g, p) {
        const m = me(g), mine = p === m, list = g.r.answers[p.id], have = mine ? 'Your' : 'Their', told = list.filter(a => a.late || a.all >= 1000), fine = list.filter(a => ! told.includes(a));
        if (! list.length) return '';
        const or = a => a.answers.map((n, i) => (i ? ` or ${n}` : `${/^[AEIOU]/.test(n) ? 'an' : 'a'} ${n}`)).join('');
        const card = a => {
            const pts = a.base ? [['Theirs', a.start, RED], ['Yours', a.reply?.t, BLUE]] : [[a.rush ? 'Started' : 'Tech started', a.start, '#8a8a8a'], [a.rush ? 'At the base' : 'First one out', a.out, RED], [a.reply ? a.reply.name : null, a.reply?.t, BLUE]];
            const shown = pts.filter(q => q[0] && q[1] != null), end = Math.max(...shown.map(q => q[1])) * 1.12;
            const say = a.base ? (a.reply ? `${have} second base came <b>${long(a.reply.t - a.start)}</b> after ${mine ? 'theirs' : 'the other side\'s'}. Without an early attack, take it sooner.` : `${mine ? 'They took a second base and you' : 'The other side took a second base and this player'} never did. Without an early attack, take one too.`)
                : a.late ? `${a.what} killed <b>${many(a.lost)}</b> worth before ${mine ? 'you' : 'they'} had ${a.need}${a.reply ? '' : ', which never came'}. Have ${or(a)} ready by <b>${clock(a.out)}</b>.`
                : `${have} ${a.need} was there, but it wasn't enough: ${a.what} still killed <b>${many(a.all)}</b> worth.`;
            return `<div class="px-5 py-4"><p class="flex items-center gap-3">${tile(a.base ? 'Nexus' : THREAT[a.what] ?? 'Zealot', 'w-9 h-9')}<span class="text-[15px] font-bold text-ink flex-1">${a.what}</span><span class="text-[12px] font-semibold shrink-0 rounded-full px-2.5 py-1" style="color:${a.late ? '#FF8F88' : '#E0AE4A'};background:${a.late ? RED : GOLD}22">${a.late ? (a.base ? 'Late' : a.reply ? 'Answered late' : 'Never answered') : 'Not enough'}</span></p>
                <div class="relative h-[3px] rounded bg-white/10 mt-4 mx-1">${shown.map(([, t, c]) => `<i class="absolute -top-[5px] w-3 h-3 -ml-1.5 rounded-full" style="left:${t / end * 100}%;background:${c}"></i>`).join('')}</div>
                <p class="flex flex-wrap gap-x-4 gap-y-1 mt-3 text-[12.5px] text-ink-muted">${shown.map(([n, t, c]) => `<span><i class="inline-block w-2.5 h-2.5 rounded-full mr-1.5 align-[-1px]" style="background:${c}"></i>${n} <b class="text-ink tabular-nums">${clock(t)}</b></span>`).join('')}</p>
                <p class="text-[13.5px] text-ink mt-2.5">${say}</p></div>`;
        };
        return `${heading(mine ? 'When you should have changed' : 'When they should have changed', told.length ? 'A replay doesn\'t show what was scouted, only what was there.' : '')}<div class="${PANEL} divide-y divide-white/[.06]">${told.map(card).join('') || `<p class="px-5 py-4 text-[13.5px] text-ink-muted">Nothing they did caught ${mine ? 'you' : 'this player'} without an answer.</p>`}
            ${fine.length ? `<p class="px-5 py-3 text-[12.5px] text-ink-muted"><i class="inline-block w-2.5 h-2.5 rounded-full mr-1.5 align-[-1px]" style="background:${GREEN}"></i>No real harm from ${fine.map(a => `${a.what} (${clock(a.out)})`).join(', ')}</p>` : ''}</div>`;
    }
    const back = words => `<button data-back class="inline-flex items-center gap-1.5 text-[13px] font-semibold text-ink-muted hover:text-ink py-1.5 -ml-1">${icon('back')}${words}</button>`;
    /** Every popular build, by race, with how your own games with it went. */
    function library() {
        const r = s.library ?? mainRace(s.games.filter(g => g.me)) ?? 'Terran', played = {};
        for (const g of s.games) { const x = g.me && g.r.matches[g.me]; if (x && x.level !== 'none') { const q = played[x.id] ??= { n: 0, won: 0 }; q.n++; if (me(g).result === 1) q.won++; } }
        const own = s.own.filter(b => b.race === r), aim = s.targets[r], full = { T: 'Terran', Z: 'Zerg', P: 'Protoss' }, tag = b => (aim === b.id ? `<span class="inline-flex items-center gap-1 text-[12px] font-semibold rounded-full px-2 py-0.5" style="color:${GREEN};background:${GREEN}1f">${icon('aim', 'w-3.5 h-3.5')}Practising</span>` : '');
        const card = (b, body) => `<button data-build="${esc(b.id)}" class="group flex flex-col ${PANEL} p-5 text-left hover:bg-surface-2 hover:ring-white/20 transition"><span class="flex items-start gap-3 w-full"><span class="flex-1 text-[16.5px] font-bold text-ink leading-snug">${esc(b.name)}</span>${tag(b)}${icon('next', 'w-4 h-4', 'mt-1 text-white/30 group-hover:text-ink')}</span>${body}</button>`;
        return `${back('Back')}<h1 class="font-display text-3xl sm:text-4xl text-ink mt-2">Builds</h1><p class="text-[14px] text-ink-muted mt-2">Open one for the full order. Your games are compared with whichever is nearest, or with the one you pick.</p>
            <div class="mt-5">${segments('library', RACES.map(n => [n, n, emblem(n, 'w-4 h-4')]), r)}</div>
            ${heading('Your builds', '', button(`data-new="${r}"`, 'Make a build', 'plus'))}
            ${own.length ? `<div class="grid sm:grid-cols-2 gap-3">${own.map(b => { const { steps } = readOrder(b.text, b.race); return card(b, `<span class="flex items-center gap-1.5 mt-3">${[...new Set(steps.map(q => q.name))].slice(0, 7).map(n => tile(n)).join('')}</span><span class="block text-[12.5px] text-ink-muted mt-2.5">${steps.length} steps</span>`); }).join('')}</div>` : `<div class="rounded-xl border border-dashed border-white/20 px-5 py-6 flex items-center gap-4">${badge({ pic: 'pencil' }, GOLD, 'w-11 h-11')}<p class="text-[13.5px] text-ink-muted">None yet. Write one, paste one from a guide, or save an opening from any game.</p></div>`}
            ${heading('Popular builds', 'Common ones on the ladder, each from a published guide where we found one.')}
            <div class="grid sm:grid-cols-2 gap-3">${popular(r).map(b => card(b, `<span class="block text-[13.5px] text-ink-muted mt-1">${b.plan}</span>
                <span class="block w-full mt-4 space-y-1.5">${b.steps.filter(q => q[3]).map(([t, n, k = 1]) => `<span class="flex items-center gap-2.5 text-[13.5px] text-ink">${tile(n)}<span class="flex-1 truncate">${nth(n, k)}</span><span class="text-ink-muted tabular-nums">${t === null ? '' : clock(t)}</span></span>`).join('')}</span>
                <span class="flex items-center gap-1.5 w-full mt-auto pt-4 text-[12.5px] text-ink-muted">Against ${[...b.vs].map(k => emblem(full[k], 'w-[18px] h-[18px]')).join('')}${played[b.id] ? `<span class="ml-auto flex items-center gap-2 tabular-nums"><span class="w-14">${record(played[b.id].won, played[b.id].n)}</span>${played[b.id].won} won of ${played[b.id].n}</span>` : ''}</span>`)).join('')}</div>
            <p class="text-[12px] text-white/50 mt-4">Each card shows what sets the build apart, and when a published guide starts it. Every guide is named and linked on its build's page. A step with no time is one we have no guide for.</p>`;
    }
    /** One build's page: the whole order, who wrote it, and what to do with it. */
    function page() {
        const b = find(s.shown); if (! b) return library();
        const on = s.targets[b.race] === b.id;
        return `${back('Back')}<div class="flex items-center gap-4 mt-3">${emblem(b.race, 'w-14 h-14')}<div class="min-w-0"><p class="text-[13px] font-semibold" style="color:${tint(b.race)}">${b.race}</p><h1 class="font-display text-[26px] sm:text-4xl text-ink leading-tight">${esc(b.name)}</h1></div></div>${b.plan ? `<p class="text-[14.5px] text-ink-muted mt-4">${b.plan}</p>` : ''}
            <div class="flex flex-wrap gap-2 my-5">${on ? button(`data-practise="" data-of="${b.race}"`, 'Stop practising this', 'check') : button(`data-practise="${esc(b.id)}"`, 'Practise this build', 'aim', 'primary')}${button(`data-edit="${esc(b.id)}"`, b.own ? 'Change it' : 'Copy and change it', 'pencil')}${b.own ? button(`data-remove="${esc(b.id)}"`, 'Delete', 'bin', 'ghost') : ''}</div>
            <div class="${PANEL} p-5">${credit(b)}${order(b)}</div>`;
    }
    /** Writing a build. The text is the build, so one pasted from a guide works the same as one typed here. */
    function editor() {
        const d = s.draft, field = 'rounded-lg bg-black/30 border border-white/15 text-ink text-[14px] px-3 py-2 placeholder-white/35 focus:outline-none focus:ring-1 focus:ring-gold focus:border-gold transition-colors', groups = choices(d.race);
        return `${back('Back without saving')}<h1 class="font-display text-3xl sm:text-4xl text-ink mt-2">${d.id ? 'Change your build' : 'Make a build'}</h1>
            <div class="flex flex-wrap items-end gap-4 mt-5"><label class="block text-[13px] font-semibold text-ink flex-1 min-w-[220px]">Name<input data-name maxlength="60" value="${esc(d.name)}" placeholder="My opener" class="block w-full mt-1.5 font-normal ${field}"></label>${segments('race', RACES.map(n => [n, n, emblem(n, 'w-4 h-4')]), d.race)}</div>
            <div class="${PANEL} p-5 mt-5"><div class="flex flex-wrap items-end gap-3"><p class="text-[13px] text-ink-muted w-full sm:w-auto sm:flex-1"><b class="block text-[15px] text-ink">Add steps</b>Set the supply and time, then press what gets built.</p><label class="text-[12.5px] text-ink-muted">Supply<input data-add="supply" inputmode="numeric" maxlength="3" placeholder="14" class="block w-20 mt-1 ${field}"></label><label class="text-[12.5px] text-ink-muted">Time<input data-add="time" maxlength="5" placeholder="0:18" class="block w-20 mt-1 ${field}"></label></div>
                <div class="mt-4">${segments('group', Object.keys(groups).map(k => [k, k]), s.group)}</div>
                <div class="flex flex-wrap gap-1.5 mt-3">${groups[s.group].map(n => `<button data-add-step="${esc(n)}" class="inline-flex items-center gap-2 rounded-lg bg-white/[.05] hover:bg-white/[.12] pl-1 pr-2.5 py-1 text-[13px] text-ink transition-colors">${tile(n, 'w-6 h-6')}${esc(n)}</button>`).join('')}</div></div>
            <div class="grid lg:grid-cols-2 gap-3 mt-3"><div class="${PANEL} p-5" data-preview>${preview()}</div>
                <div class="${PANEL} p-5"><label class="block text-[15px] font-bold text-ink">Or write or paste it<textarea data-text rows="16" maxlength="8000" spellcheck="false" placeholder="14 0:18 Supply Depot&#10;16 0:41 Barracks&#10;16 0:45 Refinery&#10;19 1:28 Orbital Command" class="block w-full mt-3 font-mono font-normal !text-[13px] leading-relaxed ${field}">${esc(d.text)}</textarea></label>
                <p class="text-[12.5px] text-ink-muted mt-2.5">One step on each line: supply, time, what. Supply and time can be left out, but a step needs a time to be judged late.</p></div></div>
            <div class="flex flex-wrap items-center gap-3 mt-6">${button('data-save', 'Save build', 'check', 'primary')}<span data-says class="text-[13px]" style="color:#FF8F88" role="status"></span></div>`;
    }
    function preview() {
        const { steps, lost } = readOrder(s.draft.text, s.draft.race), other = raceIn(s.draft.text), warn = words => `<p class="text-[13px] mb-3 rounded-lg px-3 py-2 bg-gold/10 ring-1 ring-inset ring-gold/30 text-ink">${words}</p>`;
        return `<p class="text-[15px] font-bold text-ink mb-3">Your build <span class="font-normal text-[13px] text-ink-muted">${steps.length} ${steps.length === 1 ? 'step' : 'steps'}</span></p>${lost.length ? warn(`We don't know these, so they're left out: ${lost.slice(0, 8).map(esc).join(', ')}${lost.length > 8 ? ` and ${lost.length - 8} more` : ''}`) : ''}${other && other !== s.draft.race ? warn(`This looks like a ${other} build.`) : ''}
            ${steps.length ? `<ol class="space-y-0.5">${steps.map((x, i) => `<li class="group grid grid-cols-[26px_40px_26px_minmax(0,1fr)_28px] items-center gap-x-2.5 py-0.5 text-[13.5px]"><span class="text-white/50 tabular-nums">${x.supply ?? ''}</span><span class="text-ink-muted tabular-nums">${x.t === null ? '' : clock(x.t)}</span>${tile(x.name, 'w-[26px] h-[26px]')}<span class="text-ink truncate">${esc(x.name)}${x.count > 1 ? ` <span class="text-ink-muted">x${x.count}</span>` : ''}</span><button data-drop-step="${i}" aria-label="Take out ${esc(x.name)}" class="w-7 h-7 grid place-items-center rounded-full text-white/40 hover:text-ink hover:bg-white/10">${icon('close', 'w-3.5 h-3.5')}</button></li>`).join('')}</ol>` : '<p class="text-[13.5px] text-ink-muted">Nothing yet. Your steps show up here as you add them.</p>'}`;
    }
    /** Choosing the build to compare with: every one for that race, nearest first, in a panel like the site's other pickers. */
    function picker(g, p) {
        const near = g.r.matches[p.id], now = (picked(g, p) ?? find(near.id)).id, score = id => near.others.find(q => q.id === id)?.score, full = { T: 'Terran', Z: 'Zerg', P: 'Protoss' };
        const own = s.own.filter(b => b.race === race(p)), rest = popular(race(p)).filter(b => b.id !== near.id).sort((a, b) => score(b.id) - score(a.id)), first = popular(race(p)).find(b => b.id === near.id);
        const row = b => { const v = score(b.id), marks = b.text ? [...new Set(readOrder(b.text, b.race).steps.map(q => q.name))].slice(0, 4) : b.steps.filter(q => q[3]).map(q => q[1]), on = b.id === now;
            return `<button data-aim="${esc(b.id)}" data-find="${esc(`${b.name} ${b.plan ?? ''}`.toLowerCase())}" aria-pressed="${on}" class="w-full flex items-center gap-3 rounded-lg px-3 py-2.5 text-left transition-colors ${on ? 'bg-gold-subtle ring-1 ring-inset ring-gold/70' : 'hover:bg-white/[.06]'}"><span class="min-w-0 flex-1"><span class="block text-[14.5px] font-semibold leading-snug ${on ? 'text-gold-light' : 'text-ink'}">${esc(b.name)}</span><span class="flex items-center gap-1.5 mt-1.5">${marks.map(n => tile(n, 'w-6 h-6')).join('')}${b.vs ? `<span class="flex items-center gap-1 ml-1.5 text-[12px] text-ink-muted">vs ${[...b.vs].map(k => emblem(full[k], 'w-4 h-4')).join('')}</span>` : ''}</span></span>
                ${v === undefined ? '' : `<span class="w-[72px] shrink-0"><span class="block text-right text-[12.5px] text-ink tabular-nums">${v}% match</span><span class="block h-1.5 mt-1.5 rounded-full bg-white/[.1] overflow-hidden"><i class="block h-full rounded-full" style="width:${v}%;background:${v >= 75 ? GREEN : v >= 55 ? GOLD : '#777'}"></i></span></span>`}</button>`; };
        const part = (words, list) => (list.length ? `<div data-part><p class="text-[12.5px] font-semibold text-ink-muted px-3 mt-4 mb-1.5">${words}</p>${list.map(row).join('')}</div>` : '');
        const box = document.createElement('dialog');
        box.className = 'm-auto w-[min(560px,calc(100vw-24px))] max-h-[85vh] rounded-xl bg-surface-1 text-ink ring-1 ring-white/15 p-0 shadow-2xl backdrop:bg-black/70 backdrop:backdrop-blur-sm'; box.dataset.for = p.id; box.setAttribute('aria-label', 'Compare with');
        box.innerHTML = `<div class="sticky top-0 z-10 bg-surface-1 px-4 pt-4 pb-3 border-b border-white/[.08]"><div class="flex items-center gap-3 mb-3">${emblem(race(p), 'w-8 h-8')}<p class="text-[17px] font-bold flex-1">Compare with</p><button data-shut class="w-8 h-8 grid place-items-center rounded-full text-ink-muted hover:text-ink hover:bg-white/10" aria-label="Close">${icon('close')}</button></div>
                <label class="relative block"><span class="absolute left-3 top-1/2 -translate-y-1/2 text-ink-muted">${icon('find')}</span><input data-search type="text" placeholder="Find a build" aria-label="Find a build" class="w-full rounded-lg bg-black/30 border border-white/15 text-ink text-[14px] pl-9 pr-3 py-2 placeholder-white/40 focus:outline-none focus:ring-1 focus:ring-gold focus:border-gold"></label></div>
            <div class="p-2 pb-3">${part('Nearest to this game', [first])}${part('Your builds', own)}${part('Popular builds', rest)}<p data-none class="hidden px-3 py-6 text-[13.5px] text-ink-muted">No build by that name.</p><div class="px-3 pt-4">${button(`data-new="${race(p)}"`, 'Make a build', 'plus')}</div></div>`;
        box.addEventListener('click', e => { if (e.target === box || e.target.closest('[data-shut],[data-new]')) box.close(); });
        box.addEventListener('close', () => box.remove());
        // Straight to the search with a keyboard; on a phone that would bring the keyboard up over the list.
        root.append(box); box.tabIndex = -1; box.style.outline = 'none'; box.showModal(); (matchMedia('(hover: hover)').matches ? box.querySelector('[data-search]') : box).focus();
    }
    const keep = () => { shelf.remember('builds', s.own); shelf.remember('targets', s.targets); };
    function one(g) {
        const ps = g.game.players.filter(p => ! p.observe), m = me(g);
        const head = app ? '' : back('All games');
        const pick = p => `<button data-me="${p.id}" class="inline-flex items-center gap-2.5 rounded-xl bg-surface-1 ring-1 ring-inset ring-white/10 hover:bg-white/[.1] px-4 py-3 text-[14px] font-semibold text-ink">${emblem(race(p), 'w-7 h-7')}${esc(p.name)}</button>`;
        if (! m) return `${head}<h1 class="font-display text-3xl text-ink mt-3">Which one is you?</h1><div class="flex flex-wrap gap-2 mt-5">${ps.filter(p => p.control === 2).map(pick).join('')}</div>`;
        const [w, c] = word(m), rows = HABITS.map(h => ({ h, t: g.r.habits[g.me][h.id] })).filter(({ h, t }) => t && t.chances >= (h.count ? 1 : 120));
        const team = t => `<div class="flex flex-wrap gap-x-4 gap-y-1.5">${ps.filter(p => p.team === t).map(p => `<span class="inline-flex items-center gap-1.5 text-[13.5px]" style="color:${t === m.team ? BLUE : '#FF8F88'}">${emblem(race(p))}${p.id === g.me ? '<b>You</b>' : esc(p.name)}</span>`).join('')}</div>`;
        return `${head}<section class="relative overflow-hidden rounded-xl ring-1 ring-inset ring-white/[.08] px-5 py-5 mt-2" style="background:linear-gradient(100deg, ${c}2b, #181818 55%)"><i class="absolute left-0 inset-y-0 w-1" style="background:${c}"></i><div class="flex flex-wrap items-center gap-x-4 gap-y-1"><h1 class="font-display text-3xl sm:text-4xl" style="color:${c === RED ? '#FF8F88' : c}">${w}</h1><p class="text-[15px] text-ink"><b>${esc(g.game.map)}</b> <span class="text-ink-muted">${[clock(g.game.seconds), day(g)].filter(Boolean).join(' \u00b7 ')}</span></p>${s.demo ? '' : '<button data-not-me class="ml-auto text-[12.5px] text-ink-muted hover:text-ink underline">Not you?</button>'}</div>
            <div class="flex flex-wrap items-center gap-x-4 gap-y-2 mt-3">${[m.team, ...new Set(ps.map(p => p.team).filter(t => t !== m.team))].map(team).join('<span class="text-[12.5px] text-ink-muted">against</span>')}</div></section>
            <div class="${PANEL} p-5 mt-3">${line(g)}${g.r.turn ? `<p class="flex gap-3 text-[14px] text-ink mt-5 pt-4 border-t border-white/[.08]">${icon('clockface', 'w-5 h-5', 'text-gold-light')}<span>${decided(g, m)}</span></p>` : ''}</div>
            ${heading('Improve')}<div class="${PANEL} divide-y divide-white/[.06]">${rows.map(({ h, t }) => { const others = ps.filter(p => p.id !== g.me && p.control === 2).map(p => g.r.habits[p.id][h.id]).filter(Boolean).reduce((a, o) => ({ chances: a.chances + o.chances, missed: a.missed + o.missed }), { chances: 0, missed: 0 }); return `<div class="px-5 py-4"><div class="flex items-center gap-3 mb-3">${badge(h, percent(t) >= GOALS[h.id] ? GREEN : GOLD)}<span class="flex-1 text-[14.5px] font-semibold text-ink">${h.name(race(m))}</span><span class="text-[15px] font-bold text-ink tabular-nums">${h.count ? `${t.chances - t.missed} of ${t.chances}` : `${percent(t)}%`}</span></div>${bar(percent(t), others.chances >= 240 ? percent(others) : null, GOALS[h.id])}
                ${t.misses.length ? `<div class="flex flex-wrap gap-1.5 mt-3.5">${[...t.misses].sort((a, b) => (b.secs ?? 0) - (a.secs ?? 0)).slice(0, 6).sort((a, b) => a.t - b.t).map(q => `<span class="rounded-md bg-white/[.06] px-2 py-1 text-[12px] text-ink-muted"><b class="text-ink tabular-nums">${clock(q.t)}</b> ${q.secs ? `${long(q.secs)}, ` : ''}${h.miss(q)}</span>`).join('')}</div>` : ''}</div>`; }).join('')}</div>
            ${battle(g)}${chart(g)}${builds(g)}`;
    }

    /* ---- the page ---- */
    const canWatch = 'showDirectoryPicker' in window;
    const box = small => { const words = s.folder ? 'Check for new games' : 'Connect your replay folder', files = `<label class="btn-secondary !text-[13px] !py-2 !px-4 cursor-pointer focus-within:ring-2 focus-within:ring-gold">${icon('file')}Choose files<input type="file" multiple accept=".SC2Replay" class="sr-only"></label>`;
        const watch = ! canWatch ? '' : s.watching ? `<span class="inline-flex items-center gap-2 text-[13px] text-ink"><i class="w-2 h-2 rounded-full animate-pulse" style="background:${GREEN}"></i>Watching your folder. New games show up here.</span>` : button('data-connect', words, 'folder', 'primary');
        return small ? `<div data-drop class="rounded-xl border border-dashed border-white/20 px-4 py-3 flex flex-wrap items-center gap-x-4 gap-y-3"><p class="text-[13.5px] text-ink-muted flex-1 min-w-[160px]"><b class="text-ink">Add more games.</b> Drop replays here.</p>${watch}${files}</div>`
            : `<div data-drop class="rounded-2xl border-2 border-dashed border-white/20 px-6 py-12 text-center" style="background:radial-gradient(circle at 50% 0%, ${BLUE}1f, transparent 60%)"><span class="inline-grid place-items-center w-14 h-14 rounded-2xl mb-4" style="color:${BLUE};background:${BLUE}22">${icon('file', 'w-7 h-7')}</span><p class="text-[19px] font-bold text-ink">Drop your replays here</p><p class="text-[14px] text-ink-muted mt-1.5 mb-6">They're read in your browser and never sent to us.</p>
                <div class="flex flex-wrap items-center justify-center gap-2.5">${watch}${files}${s.demo ? '' : button('data-sample', 'See an example', 'eye', 'ghost')}</div>
                <p class="text-[12.5px] text-ink-muted mt-7">On Windows they're in <b class="text-ink font-semibold">Documents, StarCraft II, Accounts</b>. Pick the Accounts folder and we'll find them all.</p></div>`; };
    /** In the app there is nothing to connect or drop: the folder is already watched. */
    const nothing = () => `<div class="${PANEL} px-6 py-12 text-center"><span class="inline-grid place-items-center w-14 h-14 rounded-2xl mb-4" style="color:${BLUE};background:${BLUE}22">${icon(s.missing ? 'folder' : 'file', 'w-7 h-7')}</span>
        <p class="text-[19px] font-bold text-ink">${s.missing ? 'We can\'t find your StarCraft II folder' : 'No games yet'}</p><p class="text-[14px] text-ink-muted mt-1.5 mb-6">${s.missing ? 'It\'s usually Documents, StarCraft II, Accounts.' : 'Play one, and its review opens here when it ends. Your replays stay on this PC.'}</p>
        <div class="flex flex-wrap items-center justify-center gap-2.5">${s.missing ? '<a href="mc-app://settings" class="btn-primary !text-[13px] !py-2 !px-4">Choose the folder</a>' : ''}${button('data-sample', 'See an example', 'eye', 'ghost')}</div></div>`;
    draw = () => {
        if (! root.isConnected) return;
        tell();
        W = Math.round(Math.min(1000, Math.max(280, root.clientWidth - 40)));
        const known = s.games.filter(g => g.me), shown = known.filter(g => s.mode === 'all' || (s.mode === 'ai') === g.ai), g = s.games.find(q => q.key === s.open);
        const both = known.some(q => q.ai) && known.some(q => ! q.ai);
        root.innerHTML = `${s.busy ? `<p class="flex items-center gap-2.5 text-[13.5px] text-ink-muted mb-4" role="status"><i class="w-3.5 h-3.5 rounded-full border-2 border-white/25 border-t-white animate-spin"></i>Reading your games, ${s.busy} to go</p>` : ''}
            ${s.note ? `<p class="text-[13.5px] text-ink mb-4" role="status">${esc(s.note)}</p>` : ''}
            ${s.demo ? `<div class="rounded-xl bg-white/[.05] ring-1 ring-inset ring-white/[.08] px-4 py-3 mb-5 flex items-start sm:items-center gap-3 text-[13.5px] text-ink">${icon('eye', 'w-4 h-4', 'text-ink-muted mt-0.5 sm:mt-0')}<div class="flex-1 flex flex-wrap items-center gap-x-3 gap-y-1.5"><span>These are example games, with the names taken out.</span><button data-own class="text-gold-light hover:underline font-semibold sm:ml-auto">${app ? 'Close the example' : 'Use your own'}</button></div></div>` : ''}
            ${s.view ? { builds: library, build: page, edit: editor }[s.view]() : g ? one(g) : ! s.games.length ? app ? (s.busy ? '' : nothing()) : `${box(false)}<p class="text-center mt-5">${link('data-view=""', 'See the popular builds')}</p>` : `
                ${s.demo || app ? '' : `<div class="mb-6">${box(true)}</div>`}
                ${both ? `<div class="mb-5">${segments('mode', [['all', 'All games'], ['people', 'Against people'], ['ai', 'Against the computer']], s.mode)}</div>` : ''}
                ${shown.length ? improve(shown) + practising(shown) + yours(shown) : ''}
                ${heading('Your games', 'The pictures are your habits: green is at the goal, gold is under it.')}<div class="${PANEL} divide-y divide-white/[.06] overflow-hidden">${(s.mode === 'all' ? s.games : shown).map(gameRow).join('')}</div>
                ${s.demo || app ? '' : '<button data-forget class="text-[12.5px] text-white/50 hover:text-ink underline mt-4">Remove all my games from this browser</button>'}`}
            ${s.skipped.length && ! g && ! s.view ? fold(`${s.skipped.length} ${s.skipped.length === 1 ? 'replay' : 'replays'} left out`, `<ul class="space-y-1.5 text-[13px] text-ink-muted">${s.skipped.slice(0, 20).map(([n, w]) => `<li><span class="text-ink break-all">${esc(n)}</span> ${esc(w)}</li>`).join('')}</ul>`, 'mt-5') : ''}
            ${s.games.length && ! s.view ? '<p class="text-[12px] text-white/50 mt-8">The goals are our starting point, not measured from stronger players yet. Supply, money and larvae are read every 7 seconds, so those times can be a few seconds out.</p>' : ''}`;
    };
    const go = key => { Object.assign(s, { open: key, fight: null, who: null, source: 0, note: '' }); draw(); if (app) scrollTo(0, 0); else root.scrollIntoView({ block: 'start' }); };

    const adding = () => ['supply', 'time'].map(k => root.querySelector(`[data-add=${k}]`));
    const rewrite = text => { s.draft.text = text; root.querySelector('[data-text]').value = text; root.querySelector('[data-preview]').innerHTML = preview(); };
    root.addEventListener('click', async e => {
        const el = e.target.closest('[data-open],[data-back],[data-fight],[data-chart],[data-who],[data-view],[data-library],[data-build],[data-practise],[data-edit],[data-new],[data-take],[data-remove],[data-save],[data-add-step],[data-race],[data-group],[data-pick],[data-aim],[data-drop-step],[data-source],[data-look],[data-mode],[data-me],[data-not-me],[data-connect],[data-sample],[data-own],[data-forget]'); if (! el) return;
        const d = el.dataset, g = s.games.find(q => q.key === s.open);
        if ('open' in d) go(d.open);
        else if ('back' in d) { if (s.view) { [s.view, s.shown, s.source] = s.trail.pop() ?? [null, null, 0]; draw(); root.scrollIntoView({ block: 'start' }); } else go(null); }
        else if ('view' in d) visit('builds', { library: d.view || null });
        else if ('build' in d) visit('build', { shown: d.build });
        else if ('source' in d) { s.source = +d.source; draw(); }
        else if ('look' in d) { s.look = d.look; draw(); }
        else if ('new' in d) draft(d.new ? { race: d.new } : {});
        else if ('edit' in d) { const b = find(d.edit); draft(b.own ? { id: b.id, name: b.name, race: b.race, text: b.text } : { name: `My ${b.name}`.slice(0, 60), race: b.race, text: write((b.versions[s.source] ?? b.versions[0]).steps) }); }
        else if ('take' in d) { const p = g.game.players.find(q => q.id === +d.take), rows = g.r.rows[p.id]; draft({ name: `${race(p)} opening, ${g.game.map}`.slice(0, 60), race: race(p), text: write(taken(g.r.made[p.id], t => Math.round(rows.findLast(q => q.t <= t)?.used ?? 12))) }); }
        else if ('pick' in d) picker(g, g.game.players.find(q => q.id === +d.pick));
        else if ('aim' in d) { const box = el.closest('dialog'), who = box.dataset.for; s.aims[`${g.key}|${who}`] = d.aim; s.source = 0; box.close(); draw(); root.querySelector('[data-pick]')?.focus({ preventScroll: true }); }
        else if ('group' in d) { s.group = d.group; const [a, b] = adding(); draw(); const [x, y] = adding(); x.value = a.value; y.value = b.value; }
        else if ('dropStep' in d) { const { steps } = readOrder(s.draft.text, s.draft.race); steps.splice(+d.dropStep, 1); rewrite(write(steps)); }
        else if ('race' in d) { s.draft.race = d.race; draw(); }
        else if ('addStep' in d) {
            const [supply, time] = adding(), t = time.value.trim().match(/^(\d{1,2})[:.]?([0-5]\d)$/);
            rewrite(`${s.draft.text.trimEnd()}${s.draft.text.trim() ? '\n' : ''}${/^\d+$/.test(supply.value.trim()) ? supply.value.trim() : '-'} ${t ? `${t[1]}:${t[2]} ` : ''}${d.addStep}`); time.value = '';
        }
        else if ('save' in d) {
            const { id, name, race: r, text } = s.draft, { steps } = readOrder(text, r), says = m => { root.querySelector('[data-says]').textContent = m; };
            if (! name.trim()) return says('Give it a name first.');
            if (steps.length < 3) return says('It needs at least three steps we can read.');
            if (! id && s.own.length >= 40) return says('You have 40 builds, which is the most we keep. Delete one first.');
            const b = { id: id ?? `own-${Date.now()}`, name: name.trim().slice(0, 60), race: r, text: write(steps) };
            s.own = id ? s.own.map(q => (q.id === id ? b : q)) : [...s.own, b];
            if (id) for (const k of RACES) if (k !== r && s.targets[k] === id) delete s.targets[k];
            keep(); Object.assign(s, { view: 'build', shown: b.id, source: 0, draft: null }); draw(); root.scrollIntoView({ block: 'start' });
        }
        else if ('remove' in d) { if (el.dataset.sure) { s.own = s.own.filter(b => b.id !== d.remove); for (const k of RACES) if (s.targets[k] === d.remove) delete s.targets[k]; keep(); [s.view, s.shown, s.source] = s.trail.pop() ?? [null, null, 0]; if (s.view === 'build') s.view = 'builds'; draw(); } else { el.dataset.sure = 1; el.textContent = 'Press again to delete it'; } }
        else if ('practise' in d) { if (d.practise) { const b = find(d.practise); s.targets[b.race] = b.id; } else delete s.targets[d.of]; keep(); draw(); }
        else if ('library' in d) { s.library = d.library; draw(); }
        else if ('fight' in d) { s.fight = +d.fight; draw(); }
        else if ('chart' in d) { s.chart = d.chart; draw(); }
        else if ('who' in d) { s.who = +d.who; draw(); }
        else if ('mode' in d) { s.mode = d.mode; draw(); }
        else if ('notMe' in d) { g.me = null; draw(); }
        else if ('me' in d) { const p = g.game.players.find(q => q.id === +d.me); s.toons = [p.toon, ...s.toons.filter(t => ! g.game.players.some(q => q.toon === t))]; shelf.remember('toons', s.toons); settle(); go(g.key); }
        else if ('connect' in d) connect(! s.folder);
        else if ('own' in d) { leaveDemo(); draw(); }
        else if ('forget' in d) { if (el.dataset.sure) { await shelf.forget(); clearInterval(timer); seen.clear(); Object.assign(s, { games: [], toons: [], folder: null, watching: false, skipped: [] }); draw(); } else { el.dataset.sure = 1; el.textContent = 'Press again to remove them. Your replay files stay where they are.'; } }
        else if ('sample' in d) {
            el.disabled = true;
            try { s.demo = true; const games = await (await fetch(sample)).json(); s.games = []; for (const q of games) take(q); s.toons = ['you']; settle(); draw(); }
            catch { s.demo = false; s.note = 'The example didn\'t load. Try again.'; draw(); }
        }
    });
    root.addEventListener('keydown', e => { if ((e.key === 'Enter' || e.key === ' ') && e.target.matches('g[data-fight]')) { e.preventDefault(); s.fight = +e.target.dataset.fight; draw(); } });
    const drop = list => { const ok = [...list].filter(f => /\.SC2Replay$/i.test(f.name)); s.note = ok.length ? '' : 'Those aren\'t StarCraft II replays. They end in .SC2Replay.'; if (! ok.length) { draw(); return; } leaveDemo(); return files(ok.map(file => ({ file, toon: null }))).then(fresh => { if (s.games.length === 1 && fresh.length) go(fresh[0].key); }); };
    root.addEventListener('change', e => {
        if (e.target.type === 'file') drop(e.target.files);
    });
    root.addEventListener('input', e => { const d = e.target.dataset; if ('search' in d) { const box = e.target.closest('dialog'), q = e.target.value.trim().toLowerCase(); let any = false; for (const part of box.querySelectorAll('[data-part]')) { let here = false; for (const b of part.querySelectorAll('[data-find]')) { const on = b.dataset.find.includes(q); b.classList.toggle('!hidden', ! on); here ||= on; } part.classList.toggle('hidden', ! here); any ||= here; } box.querySelector('[data-none]').classList.toggle('hidden', any); } else if ('name' in d) s.draft.name = e.target.value; else if ('text' in d) { s.draft.text = e.target.value; root.querySelector('[data-preview]').innerHTML = preview(); } });
    for (const [type, on] of [['dragover', true], ['dragleave', false], ['drop', false]]) root.addEventListener(type, e => { e.preventDefault(); root.querySelector('[data-drop]')?.classList.toggle('!border-gold', on); if (type === 'drop') drop(e.dataTransfer.files); });

    /* ---- the note on a chart, under the pointer or a finger ---- */
    const quiet = plot => { for (const el of (plot ?? root).querySelectorAll('[data-cross],[data-tip]')) el.classList.add('hidden'); };
    const over = e => {
        const plot = e.target.closest?.('[data-plot]'), g = s.games.find(q => q.key === s.open); if (! plot || ! g) return quiet();
        const { left, width } = plot.getBoundingClientRect(), at = Math.max(0, Math.min(1, (e.clientX - left) / width)), line = plot.querySelector('[data-cross]'), tip = plot.querySelector('[data-tip]'), says = moment(g, plot.dataset.plot, at * g.game.seconds);
        if (! says) return;
        tip.innerHTML = says; line.classList.remove('hidden'); tip.classList.remove('hidden'); line.style.left = `${at * width}px`;
        tip.style.left = `${at * width + 12 + tip.offsetWidth > width ? Math.max(0, at * width - 12 - tip.offsetWidth) : at * width + 12}px`;
    };
    root.addEventListener('pointermove', over); root.addEventListener('pointerdown', over); root.addEventListener('pointerleave', () => quiet());

    let wide = root.clientWidth;
    new ResizeObserver(() => { if (Math.abs(root.clientWidth - wide) > 20) { wide = root.clientWidth; draw(); } }).observe(root);
    draw();
    (async () => {
        const [toons, folder, own, targets, kept] = await Promise.all([shelf.recall('toons'), shelf.recall('folder'), shelf.recall('builds'), shelf.recall('targets'), shelf.games()]);
        s.own = [...(own ?? []), ...s.own]; s.targets = { ...(targets ?? {}), ...s.targets };
        if (s.view === 'edit') { /* they started writing before this came back: leave it be */ } else draw();
        if (s.demo) return;   // they opened the example before this came back
        if (app) { s.toons = toons ?? []; app.ready(); return; }
        s.toons = toons ?? []; s.folder = folder ?? null; s.busy = kept.length;
        for (const k of kept) { try { await add(k.bytes, { save: false }); } catch { shelf.drop(k.key); } s.busy--; }
        settle();
        if (s.folder && await s.folder.queryPermission?.({ mode: 'read' }) === 'granted') await connect(false); else draw();
    })();
}
