import data from './units.json' with { type: 'json' };
import { text } from './replay.js';
import { match, answers } from './builds.js';
import { ORDERED } from './order.js';

/**
 * What a replay says a player can work on. The unit is a chance and what was done with it (docs/plays.md):
 * a base that could have been making a worker, a fight that could have waited, so each habit is a share of
 * chances and every miss has a time to go and look at.
 *
 * GOALS and the few limits below are starting points set by hand, not measured from stronger players; the page
 * says so. Replace them once there are enough replays from different players (docs/sc2/plan.md).
 */
export const GOALS = { workers: 85, larvae: 80, supply: 95, spend: 75, fights: 70 };
const STEP = 160 / 22.4;     // the game writes each player's numbers every 160 loops, about 7 seconds
const PER_BASE = 22, FULL = 66; // workers a base can use (16 on minerals, 6 on gas), and the most anyone is asked for
const NEAR = 24;             // how close to a base counts as at it
const PAUSE = 12, REACH = 26; // deaths this close in time and place are one fight
const SMALLEST = 250;        // a fight worth less than this altogether is a skirmish, left out

const unit = name => { const k = data.units[name] ? name : data.shapes[name]; return k ? { key: k, ...data.units[k] } : null; };
const sum = (a, f = x => x) => a.reduce((n, x) => n + f(x), 0);
const share = (done, all) => (all > 0 ? Math.round(100 * done / all) : null);

/** Every unit in the game, and each player's numbers every STEP. */
function follow(game) {
    const units = new Map(), stats = {}, upgrades = [], minerals = [], id = (i, r) => i * 262144 + r;
    let left = 1e9, right = 0, top = 0, bottom = 1e9;
    const see = (x, y) => { left = Math.min(left, x); right = Math.max(right, x); top = Math.max(top, y); bottom = Math.min(bottom, y); };
    for (const { id: kind, t, e } of game.events) {
        if (kind === 0) {
            const s = e[1], row = { t, minerals: s[0], gas: s[1], income: s[2], gasIncome: s[3], workers: s[4], used: s[29] / 4096, made: s[30] / 4096, army: s[31] + s[32], worth: s[11] + s[12] + s[13] + s[14] + s[15] + s[16], lost: s[17] + s[20], killed: s[23] + s[26] };
            const list = stats[e[0]] ??= [];
            if (! list.length || t - list[list.length - 1].t > 2) list.push(row);
        } else if (kind === 1 || kind === 6) {
            const name = text(e[2]);
            if (e[3] === 0) { if (/MineralField|Geyser/.test(name) && t === 0) { minerals.push([e[5], e[6], /Geyser/.test(name) ? 1 : 0]); see(e[5], e[6]); } continue; }
            const u = { name, owner: e[3], x: e[5], y: e[6], from: t, done: kind === 1 ? t : null, end: null, maker: kind === 1 && e[7] != null ? id(e[7], e[8]) : null, shapes: [] };
            units.set(id(e[0], e[1]), u);
        } else if (kind === 7) { const u = units.get(id(e[0], e[1])); if (u) u.done = t; }
        else if (kind === 4) { const u = units.get(id(e[0], e[1])); if (u) { u.shapes.push([t, text(e[2])]); } }
        else if (kind === 2) { const u = units.get(id(e[0], e[1])); if (u) Object.assign(u, { end: t, killer: e[2] ?? null, with: e[5] != null ? id(e[5], e[6]) : null, x: e[3], y: e[4] }); }
        else if (kind === 5 && t > 1 && e[2] > 0) { const n = text(e[1]); if (data.upgrades[n]) upgrades.push({ owner: e[0], t, name: n }); }
    }
    return { units, stats, upgrades, minerals, box: { left, right, top, bottom } };
}
const shapeAt = (u, t) => { let n = u.name; for (const [at, name] of u.shapes) if (at <= t) n = name; return n; };

/** Why a replay can't be reviewed, or null. Arcade maps and old formats read fine and mean nothing. Patch 5.0.16 started games with 8 workers. */
export function unfit(game) {
    const people = game.players.filter(p => ! p.observe);
    if (people.length < 2) return 'It has only one player.';
    const starts = game.events.filter(({ id, t, e }) => id === 1 && t === 0 && e[3] > 0);
    for (const p of people) {
        const mine = starts.filter(({ e }) => e[3] === p.id).map(({ e }) => unit(text(e[2]))?.k);
        if (mine.filter(k => k === 'hall').length !== 1 || ! [8, 12].includes(mine.filter(k => k === 'worker').length)) return 'It isn\'t a normal game (custom and arcade maps don\'t count).';
    }
    if (game.seconds < 90) return 'It ended in under a minute and a half.';
    return null;
}

/* ---- one player ---- */
function halls(world, who) {
    return [...world.units.values()].filter(u => u.owner === who && u.done !== null && unit(shapeAt(u, 1e9))?.k === 'hall');
}

/** Supply blocks: used has caught up with made, below the 200 limit. Read from the samples, so times are close, not exact. */
function supply(rows) {
    const misses = []; let on = null, chances = 0;
    rows.forEach((r, i) => {
        if (r.made >= 200 || r.used >= 199) { on = null; return; }
        chances += STEP;
        const stuck = r.made - r.used < 1 && i > 0;
        if (stuck && on) on.secs += STEP; else if (stuck) misses.push(on = { t: r.t, secs: STEP, at: r.used }); else on = null;
    });
    return { chances, missed: sum(misses, m => m.secs), misses };
}

/** Terran and Protoss: time a finished base spent making no worker, while there weren't enough for the bases. Each worker says which base made it. */
function workers(world, who, rows, blocks, end) {
    const open = t => halls(world, who).filter(h => h.done <= t && (h.end === null || h.end > t)).length;
    const plenty = rows.filter(r => r.workers >= Math.min(FULL, PER_BASE * Math.max(1, open(r.t))) || r.used >= 199).map(r => [r.t - STEP / 2, r.t + STEP / 2]);
    const made = {}, all = [...world.units.entries()], misses = []; let chances = 0, missed = 0;
    for (const [, u] of all) if (u.owner === who && u.maker !== null && unit(u.name)?.k === 'worker') (made[u.maker] ??= []).push(u.from);
    for (const [key, h] of all) {
        if (h.owner !== who || h.done === null || unit(h.name)?.k !== 'hall') continue;
        const till = Math.min(h.end ?? end, end), busy = [], skip = [...plenty];
        for (const t of made[key] ?? []) busy.push([t - 12.1, t]);
        for (const [t, name] of h.shapes) if (unit(name)?.k === 'hall' && ! /Flying/.test(name)) busy.push([t - unit(name).t, t]);   // turning into an Orbital
        for (const b of blocks) skip.push([b.t - STEP / 2, b.t + b.secs - STEP / 2]);     // blocked is counted once, as that
        const idle = gaps([...busy, ...skip], h.done, till);
        missed += sum(idle, ([a, b]) => b - a);
        chances += sum(gaps(skip, h.done, till), ([a, b]) => b - a);
        for (const [a, b] of idle) if (b - a >= 8) misses.push({ t: a, secs: Math.round(b - a), base: h });
    }
    const order = halls(world, who).sort((a, b) => a.done - b.done);
    misses.forEach(m => { m.base = order.indexOf(m.base) + 1; });
    return { chances, missed: Math.min(missed, chances), misses: misses.sort((a, b) => a.t - b.t) };
}

/** What's left of a stretch of time once these spans are taken out of it, slivers of a second aside. */
function gaps(spans, from, till) {
    const out = []; let at = from;
    for (const [a, b] of [...spans].sort((p, q) => p[0] - q[0])) { if (a >= till) break; if (a - at > 1) out.push([at, a]); at = Math.max(at, b); }
    if (till - at > 1) out.push([at, till]);
    return out;
}

/** Zerg: moments with larvae waiting that there was money and room for. One or two a base is only them arriving. */
function larvae(world, who, rows, end) {
    const list = [...world.units.values()].filter(u => u.owner === who && u.name === 'Larva'), bases = halls(world, who);
    const misses = []; let on = null, chances = 0, missed = 0;
    for (const r of rows) {
        if (r.t < 30 || r.t > end || r.used >= 198) { on = null; continue; }
        const waiting = list.filter(l => l.done <= r.t && (l.end === null || l.end > r.t) && ! l.shapes.some(([t]) => t <= r.t)).length;
        const open = bases.filter(b => b.done <= r.t && (b.end === null || b.end > r.t)).length;
        const could = Math.min(waiting, Math.floor(r.minerals / 50), Math.floor(r.made - r.used));
        chances += STEP;
        if (could > 2 * Math.max(1, open)) { missed += STEP; if (on) { on.secs += STEP; on.most = Math.max(on.most, could); } else misses.push(on = { t: r.t, secs: STEP, most: could }); } else on = null;
    }
    return { chances, missed, misses };
}

/** Money sitting: more than half a minute's income in the bank (and at least 300). */
function spend(rows) {
    const misses = []; let on = null, chances = 0, missed = 0;
    for (const r of rows) {
        if (r.t < 60 || r.used >= 195) { on = null; continue; }
        chances += STEP;
        if (r.minerals > Math.max(300, r.income / 2)) { missed += STEP; if (on) { on.secs += STEP; on.most = Math.max(on.most, r.minerals); } else misses.push(on = { t: r.t, secs: STEP, most: r.minerals }); } else on = null;
    }
    return { chances, missed, misses };
}

/* ---- the fights ---- */
function fights(world, teams) {
    const deaths = [];
    for (const u of world.units.values()) {
        if (u.end === null || ! u.killer) continue;
        const was = unit(shapeAt(u, u.end)), team = teams[u.owner], by = teams[u.killer];
        if (! was || was.k === 'other' || team === undefined || by === undefined || team === by || (u.done === null && was.k !== 'building')) continue;
        deaths.push({ t: u.end, x: u.x, y: u.y, owner: u.owner, killer: u.killer, team, kind: was.k, name: was.l, worth: was.m + was.g });
    }
    deaths.sort((a, b) => a.t - b.t);
    const open = [], all = [];
    for (const d of deaths) {
        const near = open.filter(f => d.t - f.end <= PAUSE && Math.hypot(d.x - f.x, d.y - f.y) <= REACH);
        const f = near.shift() ?? { from: d.t, deaths: [] };
        for (const other of near) { f.deaths.push(...other.deaths); f.from = Math.min(f.from, other.from); other.gone = true; open.splice(open.indexOf(other), 1); }
        if (! f.deaths.length) { open.push(f); all.push(f); }
        f.deaths.push(d); f.end = d.t;
        f.x = sum(f.deaths, q => q.x) / f.deaths.length; f.y = sum(f.deaths, q => q.y) / f.deaths.length;
    }
    return all.filter(f => ! f.gone && sum(f.deaths, d => d.worth) >= SMALLEST);
}

/**
 * What one side had just before a fight and just after it: every army unit of the players who were in it, wherever it
 * stood (a replay doesn't say what was close by). `rows` is [name, before, after, made meanwhile, lost], the most
 * valuable first; `rest` is what else fell: workers and buildings.
 */
function forces(world, owners, f, deaths) {
    const from = f.from - 1, to = f.end + 1, rows = {}, rest = {}; let before = 0, after = 0;
    for (const u of world.units.values()) {
        if (! owners.includes(u.owner) || u.done === null || u.done > to || (u.end !== null && u.end <= from)) continue;
        const was = unit(shapeAt(u, from)), now = unit(shapeAt(u, to)), had = was?.k === 'army' && u.done <= from, has = now?.k === 'army' && (u.end === null || u.end > to);
        const row = q => rows[q.l] ??= { name: q.l, before: 0, after: 0, worth: q.m + q.g };
        if (had) { row(was).before++; before += was.m + was.g; }
        if (has) { row(now).after++; after += now.m + now.g; }
    }
    for (const d of deaths) if (d.kind === 'army') { (rows[d.name] ??= { name: d.name, before: 0, after: 0, worth: d.worth }).lost = (rows[d.name].lost ?? 0) + 1; } else rest[d.name] = (rest[d.name] ?? 0) + 1;
    return { before, after, rows: Object.values(rows).map(r => ({ ...r, lost: r.lost ?? 0 })).sort((a, b) => Math.max(b.before, b.after) * b.worth - Math.max(a.before, a.after) * a.worth), rest: Object.entries(rest).sort((a, b) => b[1] - a[1]) };
}

/* ---- the whole game, as one player sees it ---- */
export default function review(game, me) {
    const world = follow(game), end = game.seconds, players = game.players.filter(p => ! p.observe);
    const teams = Object.fromEntries(players.map(p => [p.id, p.team])), mine = teams[me];
    const at = (who, t) => { let r = world.stats[who]?.[0]; for (const x of world.stats[who] ?? []) if (x.t <= t) r = x; else break; return r; };
    const total = (team, t, f) => sum(players.filter(p => (p.team === mine) === team), p => f(at(p.id, t) ?? {}) || 0);

    const habits = {};
    for (const p of players) {
        const rows = world.stats[p.id] ?? [], zerg = halls(world, p.id).some(h => h.name === 'Hatchery'), h = {};
        h.supply = supply(rows);
        if (zerg) h.larvae = larvae(world, p.id, rows, end); else h.workers = workers(world, p.id, rows, h.supply.misses, end);
        h.spend = spend(rows);
        habits[p.id] = h;
    }

    const homes = halls(world, me).concat(...players.filter(p => p.team === mine && p.id !== me).map(p => halls(world, p.id)));
    const battles = fights(world, teams).map(f => {
        const home = homes.some(h => h.done <= f.from && (h.end === null || h.end >= f.from) && Math.hypot(h.x - f.x, h.y - f.y) <= NEAR);
        const ours = f.deaths.filter(d => d.team === mine), theirs = f.deaths.filter(d => d.team !== mine), owners = [...new Set(f.deaths.flatMap(d => [d.owner, d.killer]))];
        const [us, them] = [true, false].map(side => forces(world, owners.filter(o => (teams[o] === mine) === side), f, f.deaths.filter(d => (d.team === mine) === side)));
        return {
            t: f.from, end: f.end, x: f.x, y: f.y, home, lost: sum(ours, d => d.worth), killed: sum(theirs, d => d.worth), owners,
            in: owners.includes(me), army: us.before, enemy: them.before, us, them,
        };
    });
    // A fight you had a choice about: you were in it, it wasn't at your own base, and both sides had an army.
    const chosen = battles.filter(b => b.in && ! b.home && b.enemy > 0);
    const bad = chosen.filter(b => b.army < b.enemy * 0.85);
    habits[me].fights = { chances: chosen.length, missed: bad.length, misses: bad };

    const rows = (world.stats[me] ?? []).filter(r => r.t <= end), lead = rows.map(r => ({ t: r.t, all: total(true, r.t, s => s.worth) - total(false, r.t, s => s.worth), army: total(true, r.t, s => s.army) - total(false, r.t, s => s.army) }));
    // Build orders: the popular one each is nearest to, and what each had to answer. Our builds are for a 12-worker start.
    const builds = Object.fromEntries(players.map(p => [p.id, build(world, p.id)])), races = Object.fromEntries(players.map(p => [p.id, raceOf(world, p.id)])), foes = p => players.filter(q => q.team !== p.team).map(q => q.id);
    const twelve = game.events.filter(({ id, t, e }) => id === 1 && t === 0 && e[3] === me && unit(text(e[2]))?.k === 'worker').length === 12;
    const matches = Object.fromEntries(players.map(p => [p.id, twelve ? match(races[p.id], builds[p.id], end, foes(p).map(f => races[f]?.[0]).join('')) : null]));
    const flat = [...world.units.values()].map(u => { const w = unit(shapeAt(u, u.end ?? 1e9)), k = u.with != null ? world.units.get(u.with) : null; return { owner: u.owner, label: w?.l, from: u.from, done: turned(u) ?? u.done, end: u.end, worth: w ? w.m + w.g : 0, by: k && { owner: k.owner, label: unit(shapeAt(k, u.end))?.l } }; });
    // Home is each player's own side of it, so the fights are looked at again from theirs.
    const reply = p => answers(p.id, races[p.id], foes(p), flat, builds, matches, battles.map(f => (p.team === mine ? f : { ...f, lost: f.killed, killed: f.lost, home: players.some(q => q.team === p.team && halls(world, q.id).some(h => h.done <= f.t && Math.hypot(h.x - f.x, h.y - f.y) <= NEAR)) })), end);

    return {
        races, habits, fights: battles, lead, turn: turning(lead, players.find(p => p.id === me).result, battles, t => [total(true, t, s => s.worth), total(false, t, s => s.worth)]), rows: Object.fromEntries(players.map(p => [p.id, (world.stats[p.id] ?? []).filter(r => r.t <= end)])),
        builds, made: Object.fromEntries(players.map(p => [p.id, made(world, p.id, end)])), matches, answers: Object.fromEntries(players.map(p => [p.id, reply(p)])), minerals: world.minerals, box: world.box,
        bases: Object.fromEntries(players.map(p => [p.id, halls(world, p.id).map(h => ({ x: h.x, y: h.y, from: h.done, end: h.end }))])),
    };
}

/**
 * When the game was decided: the last time the losing side was level (within a tenth) or ahead, and the fight
 * from then on that moved the most. `t` is null when the winner led from the start.
 */
function turning(lead, result, battles, worth) {
    if (result !== 1 && result !== 2) return null;
    const way = result === 1 ? 1 : -1, last = lead.findLast(l => l.all * way <= Math.max(...worth(l.t)) / 10);
    const t = last && last.t > 120 ? last.t : null, after = battles.filter(f => f.t >= (t ?? 0) - 45 && (f.killed - f.lost) * way > 0);
    const fight = after.sort((a, b) => (b.killed - b.lost) * way - (a.killed - a.lost) * way)[0];
    return { t, fight: fight ? battles.indexOf(fight) : null, by: fight ? Math.abs(fight.killed - fight.lost) : 0 };
}

const raceOf = (world, who) => { const h = halls(world, who)[0]?.name; return h === 'Nexus' ? 'Protoss' : h === 'Hatchery' ? 'Zerg' : h ? 'Terran' : null; };
/** When a unit became what it ended up as (an Overlord into an Overseer, a Hydralisk into a Lurker), or null if it always was. */
const turned = u => { const last = unit(shapeAt(u, 1e9))?.l; if (unit(u.name)?.l === last) return null; return u.shapes.find(([, n]) => unit(n)?.l === last)?.[0] ?? null; };

/** What was started and when: buildings, bases and upgrades, and the first of each kind of unit. */
function build(world, who) {
    const steps = [], seen = {};
    for (const u of world.units.values()) {
        if (u.owner !== who) continue;
        const was = unit(u.name);
        if (was && was.k !== 'worker' && was.k !== 'other' && u.from > 0) {
            if (was.k === 'army') { if (! seen[was.key]) { seen[was.key] = 1; steps.push({ t: Math.max(0, u.from - (u.maker !== null ? was.t : 0)), name: was.l, kind: 'army' }); } }
            else steps.push({ t: u.from, name: was.l, kind: was.k });
        }
        for (const [t, name] of u.shapes) if (['OrbitalCommand', 'PlanetaryFortress', 'Lair', 'Hive', 'GreaterSpire'].includes(name)) steps.push({ t: t - data.units[name].t, name: data.units[name].l, kind: 'tech' });
    }
    for (const g of world.upgrades) if (g.owner === who) steps.push({ t: Math.max(0, g.t - data.upgrades[g.name].t), name: data.upgrades[g.name].l, kind: 'upgrade' });
    return steps.sort((a, b) => a.t - b.t);
}

/** Everything a player started in the first eight minutes, workers aside: what a build order is held against, step by step. */
function made(world, who, end) {
    const out = [], until = Math.min(ORDERED, end); let lings = 0;
    const add = (t, name) => { if (t <= until) out.push({ t: Math.max(0, t), name }); };
    for (const u of world.units.values()) {
        if (u.owner !== who) continue;
        const was = unit(u.name);
        // Zerglings hatch in pairs: two of them are one thing started.
        if (was && u.from > 0 && (['hall', 'building', 'tech', 'army'].includes(was.k) || was.l === 'Overlord') && ! (was.l === 'Zergling' && lings++ % 2)) add(was.k === 'army' || was.l === 'Overlord' ? u.from - (u.maker !== null || ['Zerg', 'Overlord'].includes(was.l) || u.done === u.from ? was.t : 0) : u.from, was.l);
        for (const [t, name] of u.shapes) { const to = data.units[name]; if (to && ['Orbital Command', 'Planetary Fortress', 'Lair', 'Hive', 'Greater Spire', 'Baneling', 'Ravager', 'Lurker', 'Overseer'].includes(to.l) && to.l !== was?.l && ! /Burrowed|Flying|Siege/.test(name)) add(t - to.t, to.l); }
    }
    for (const g of world.upgrades) if (g.owner === who) add(g.t - data.upgrades[g.name].t, data.upgrades[g.name].l);
    return out.sort((a, b) => a.t - b.t);
}

export const percent = h => share(h.chances - h.missed, h.chances);
