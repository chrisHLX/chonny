import data from './builds.json' with { type: 'json' };
import { FLUID } from './order.js';

/**
 * Which popular build a player's build order is nearest to, where it left it, and what the other side did that
 * needed an answer.
 *
 * Players on the ladder are slower than the builds' times, evenly so: a build is compared at the player's own pace
 * first (is it this build?), and only then against its real times (how late was each step?). Openings are worked out to
 * the second and later play isn't, so past FLUID a step counts for being built, whenever that was. The limits here were
 * set by reading the builds of 27 real games (docs/sc2/plan.md), not learned.
 */
export const RACES = ['Terran', 'Zerg', 'Protoss'];
export const list = race => data[race] ?? [];
export const FOLLOWS = 75, CLOSE = 55;       // out of 100: following it, close to it; under that, none of ours
const WHOLE = 480;                            // builds are compared over the first eight minutes at most
const TELLS = ['Fusion Core', 'Armory', 'Dark Shrine', 'Templar Archives', 'Fleet Beacon', 'Stargate', 'Robotics Bay', 'Spire', 'Hydralisk Den', 'Roach Warren', 'Baneling Nest', 'Nydus Network', 'Lurker Den', 'Ultralisk Cavern'];
const EARLY = { 'Engineering Bay': 120, Forge: 120, 'Photon Cannon': 150, 'Evolution Chamber': 130 };   // only tells you something this early

const SMALL = ['Supply Depot', 'Pylon', 'Refinery', 'Assimilator', 'Extractor', 'Reactor', 'Tech Lab', 'Orbital Command', 'Engineering Bay', 'Forge', 'Evolution Chamber'], HALLS = ['Command Center', 'Nexus', 'Hatchery'];

const steps = b => b.steps.map(([t, name, n = 1, mark = 0]) => ({ t, name, n, mark: !! mark }));
const nth = (mine, name, n) => mine.filter(s => s.name === name)[n - 1]?.t ?? null;
const slack = t => 15 + 0.15 * t;

/** 0 to 100: how much of a build this is, going by everything started up to `until`. */
function fit(build, mine, until) {
    const all = steps(build).map(s => ({ ...s, at: nth(mine, s.name, s.n), loose: s.t === null || s.t > FLUID })).map(s => ({ ...s, at: s.at !== null && s.at <= until ? s.at : null }));
    const pace = Math.min(1.6, Math.max(0.95, middle(all.filter(s => s.t > 30 && s.at !== null).map(s => s.at / s.t)) ?? 1));
    let got = 0, of = 0;
    for (const s of all) {
        const w = s.mark ? 3 : 1, due = s.loose ? WHOLE * 0.9 : s.t * pace + 2 * slack(s.t);
        if (s.at === null) { if (due <= until) of += w; continue; }
        const off = s.loose ? 0 : Math.max(0, Math.abs(s.at - s.t * pace) - slack(s.t));
        of += w; got += w * Math.max(0, 1 - off / (2 * slack(s.t ?? 0)));
    }
    const has = new Set(all.map(s => s.name)), last = Math.min(until, 390);
    for (const name of new Set(mine.filter(s => s.t <= last && ! has.has(s.name) && (TELLS.includes(s.name) || s.t < (EARLY[s.name] ?? 0))).map(s => s.name))) of += 2;
    for (const [name, before] of build.not ?? []) { const t = nth(mine, name, 1); if (t !== null && t < before) of += 4; }
    for (const [name, last] of build.by ?? []) { const t = nth(mine, name, 1); if (t === null || t > last) of += 8; }
    const when = q => { const [, name, n] = q.match(/^(.*?)(?: (\d))?$/), t = nth(mine, name, +(n ?? 1)); return t !== null && t <= until ? t : null; };
    for (const [a, b] of build.order ?? []) { const [first, then] = [when(a), when(b)]; if (then !== null && (first === null || first > then)) of += 8; }
    return of ? Math.round(100 * got / of) : 0;
}
const middle = a => (a.length ? [...a].sort((x, y) => x - y)[a.length >> 1] : null);

/** One build and one player, whether or not it's the nearest: each step with when they did it, and where they left it. */
export function against(b, mine, seconds) {
    const rows = steps(b).map(s => {
        const at = nth(mine, s.name, s.n), loose = s.t === null || s.t > FLUID, far = loose ? WHOLE * 0.9 : s.t + Math.max(45, 0.5 * s.t);
        const late = loose || at === null ? null : at - s.t;
        const state = at === null ? (seconds < far ? 'over' : 'missed') : late === null || late <= slack(s.t) ? (late !== null && late < -Math.max(20, 0.25 * s.t) ? 'early' : 'ok') : late > Math.max(45, 0.4 * s.t) ? 'late' : 'behind';
        return { ...s, at, late, state };
    });
    const has = new Set(rows.map(r => r.name)), extra = [];
    for (const s of mine) if (s.t <= Math.min(FLUID, seconds) && ! has.has(s.name) && ! extra.some(e => e.name === s.name) && (TELLS.includes(s.name) || s.t < (EARLY[s.name] ?? 0))) extra.push({ name: s.name, at: s.t });
    // Where it left the build: the first thing that isn't in it, or the first step skipped or much too late.
    // Gas, supply, an Orbital and upgrades that come late are slow, and the rows say so. They aren't a change of plan.
    const slip = rows.find(r => (r.state === 'missed' && (r.mark || (r.t !== null && r.t <= FLUID && ! SMALL.includes(r.name)))) || (r.state === 'late' && (r.mark || HALLS.includes(r.name)))), odd = extra[0];
    const left = odd && (! slip || odd.at <= (slip.t ?? WHOLE)) ? { t: odd.at, name: odd.name, why: 'extra' } : slip ? { t: slip.t ?? null, name: slip.name, n: slip.n, why: slip.state, at: slip.at } : null;
    return { id: b.id, name: b.name, plan: b.plan, rush: b.rush ?? null, rows, extra, left };
}

/** The nearest build, step by step. Null for a race or a start we have no builds for. */
export function match(race, mine, seconds, foes = '') {
    const until = Math.min(WHOLE, seconds), builds = list(race);
    if (! builds.length || until < 120) return null;
    // The build it is, and the one it looked like early on. Level ones go to the one made for this opponent.
    // One with nothing yet that sets it apart is only a shared opening, so it goes behind the rest.
    const opened = (b, to) => b.steps.filter(q => { const t = q[3] ? nth(mine, q[1], q[2] ?? 1) : null; return t !== null && t <= to; }).length;
    const best = to => builds.map(b => ({ b, score: fit(b, mine, to), suits: ([...foes].some(f => b.vs.includes(f)) ? 2 : 0) + (opened(b, to) / 2 || -25) })).sort((x, y) => y.score + y.suits - x.score - x.suits);
    const ranked = best(until), top = ranked[0], sure = opened(top.b, until);
    // It changed if, earlier on, it was clearly another build: closer to that one, with something only that one has already up.
    let was = null;
    for (let t = 210; t <= until - 60; t += 60) { const early = best(t), w = early[0], then = early.find(q => q.b === top.b); if (w.b !== top.b && w.score >= CLOSE && w.score - then.score >= 12 && opened(w.b, t)) was = w; }
    const held = against(top.b, mine, seconds), { rows } = held;
    const turn = was && rows.filter(r => r.mark && r.at !== null && r.at > 60 && ! steps(was.b).some(q => q.name === r.name && q.n === r.n)).sort((a, b) => a.at - b.at)[0];
    return {
        ...held, score: top.score, level: ! sure ? 'none' : top.score >= FOLLOWS ? 'follows' : top.score >= CLOSE ? 'close' : 'none',
        from: turn ? { id: was.b.id, name: was.b.name, t: turn.at, step: turn.name } : null,
        others: ranked.map(r => ({ id: r.b.id, score: r.score })),
    };
}

/* ---- what the other side did that needed an answer ---- */
const DETECT = { Terran: ['Missile Turret', 'Raven'], Protoss: ['Photon Cannon', 'Observer', 'Oracle'], Zerg: ['Spore Crawler', 'Overseer'] };
const SHOOT_UP = { Terran: ['Marine', 'Viking', 'Missile Turret', 'Thor', 'Cyclone'], Protoss: ['Stalker', 'Phoenix', 'Void Ray', 'Photon Cannon', 'Archon'], Zerg: ['Queen', 'Hydralisk', 'Spore Crawler', 'Corruptor', 'Mutalisk'] };
const BIG_AIR = { Terran: ['Viking', 'Thor', 'Cyclone'], Protoss: ['Void Ray', 'Stalker', 'Tempest', 'Archon'], Zerg: ['Corruptor', 'Hydralisk'] };
const HOLD = { Terran: ['Bunker', 'Siege Tank', 'Planetary Fortress'], Protoss: ['Shield Battery', 'Photon Cannon'], Zerg: ['Spine Crawler', 'Roach Warren'] };
const THREATS = [
    { what: 'Dark Templar', unit: 'Dark Templar', tech: 'Dark Shrine', need: 'detection', by: DETECT },
    { what: 'Cloaked Banshees', unit: 'Banshee', tech: 'Banshee Cloak', only: 'Banshee Cloak', need: 'detection', by: DETECT },
    { what: 'Lurkers', unit: 'Lurker', tech: 'Lurker Den', need: 'detection', by: DETECT },
    { what: 'Battlecruisers', unit: 'Battlecruiser', tech: 'Fusion Core', need: 'anti-air', by: BIG_AIR },
    { what: 'Carriers', unit: 'Carrier', tech: 'Fleet Beacon', need: 'anti-air', by: BIG_AIR },
    { what: 'Void Rays', unit: 'Void Ray', tech: 'Stargate', need: 'anti-air', by: SHOOT_UP },
    { what: 'Mutalisks', unit: 'Mutalisk', tech: 'Spire', need: 'anti-air', by: SHOOT_UP },
];
const HURT = 300;                             // what a threat has to have killed before we say an answer was late

/**
 * Each thing this player had to answer: when it was started, when it was out, when the answer was ready, and what it
 * killed before then. `late` only when it did real damage first. A replay can't say whether they had scouted it.
 *
 * units: [{ owner, label, from, done, end, worth, by }] where `by` is what killed it.
 */
export function answers(who, race, foes, units, builds, matches, fights, seconds) {
    const out = [], ready = names => { let best = null; for (const u of units) if (u.owner === who && u.done !== null && names.includes(u.label) && (best === null || u.done < best.done)) best = u; return best; };
    const mine = units.filter(u => u.owner === who && u.end !== null && u.by);
    for (const x of THREATS) {
        const first = foes.map(f => units.filter(u => u.owner === f && u.label === x.unit && u.done !== null).sort((a, b) => a.done - b.done)[0]).filter(Boolean).sort((a, b) => a.done - b.done)[0];
        if (! first) continue;
        const start = nth(builds[first.owner], x.tech, 1);
        if (x.only && start === null) continue;
        const reply = ready(x.by[race]), kills = mine.filter(u => foes.includes(u.by.owner) && u.by.label === x.unit), before = kills.filter(u => reply === null || u.end < reply.done);
        const out1 = Math.max(first.done, x.only ? start + 79 : 0), lost = add(before);
        out.push({ what: x.what, need: x.need, by: first.owner, start, out: out1, reply: reply && { name: reply.label, t: reply.done }, lost, all: add(kills), late: lost >= HURT, answers: x.by[race].slice(0, 2) });
    }
    // An early attack: every one of them whose build is one, counted together, since they come at the same time.
    const rushers = foes.filter(f => matches[f]?.rush && matches[f].level !== 'none'), hits = fights.filter(q => q.home && q.owners.includes(who) && q.t < 330 && rushers.some(f => q.owners.includes(f)));
    if (hits.length) {
        const came = rushers.filter(f => hits.some(q => q.owners.includes(f))), reply = ready(HOLD[race]), lost = hits.reduce((n, q) => n + q.lost, 0), killed = hits.reduce((n, q) => n + q.killed, 0);
        const starts = came.map(f => matches[f].rows.find(q => q.mark && q.at !== null)?.at ?? null).filter(t => t !== null);
        out.push({ what: [...new Set(came.map(f => matches[f].name))].join(' and '), rush: true, need: 'early defence', by: came[0], start: starts.length ? Math.min(...starts) : null, out: hits[0].t, reply: reply && reply.done < 420 ? { name: reply.label, t: reply.done } : null, lost, all: lost, late: lost >= HURT && lost > killed && ! (reply && reply.done <= hits[0].t), answers: HOLD[race].slice(0, 2) });
    }
    // A second base much later than theirs, without an early attack to pay for it.
    const base = id => builds[id].find(s => s.kind === 'hall')?.t ?? null, own = base(who), theirs = foes.map(f => [f, base(f)]).filter(([, t]) => t !== null).sort((a, b) => a[1] - b[1]);
    const usual = theirs[theirs.length >> 1];
    if (usual && seconds > 240 && (own === null || own > Math.max(195, usual[1] + 75)) && ! matches[who]?.rush) out.push({ what: 'Second base', need: 'your own', by: usual[0], start: usual[1], out: null, reply: own === null ? null : { name: 'Yours', t: own }, lost: 0, all: 0, late: true, base: true });
    return out.sort((a, b) => (a.start ?? a.out) - (b.start ?? b.out));
}
const add = a => a.reduce((n, u) => n + u.worth, 0);
