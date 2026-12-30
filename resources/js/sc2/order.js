import data from './units.json' with { type: 'json' };
import orders from './orders.json' with { type: 'json' };

/**
 * A build order, step by step: "19 1:28 Orbital Command". The popular builds, the ones a player writes or pastes, and
 * an opening taken from a replay are all this same text, read here and held against a game the same way.
 *
 * An opening is judged to the second. After FLUID a build depends on the game, so a step is only ticked when it was built.
 */
export const FLUID = 300;
/** Seconds that still count as on time: a little more the later the step is. Set by hand. Up to three times that is a bit late. */
export const spare = t => 6 + 0.1 * t;
export const ORDERED = 480;                   // a build is followed for eight minutes at most
export const MOST = 80;                       // steps in one build
export const sources = id => orders[id] ?? [];

const RACE_OF = n => (/^(Supply Depot|Refinery|Barracks|Orbital|Command Center|Factory|Starport)/.test(n) ? 'Terran' : /^(Pylon|Assimilator|Gateway|Nexus|Cybernetics)/.test(n) ? 'Protoss' : /^(Overlord|Extractor|Hatchery|Spawning|Queen)/.test(n) ? 'Zerg' : null);
const key = s => s.toLowerCase().replace(/[^a-z0-9+]/g, '');
const NAMES = new Map([...Object.values(data.units), ...Object.values(data.upgrades)].filter(u => u.k !== 'worker').map(u => [key(u.l), u.l]));
/** What people write for it. A gas, a base and a supply building are named by race. */
const SHORT = {
    cc: 'Command Center', orbital: 'Orbital Command', pf: 'Planetary Fortress', planetary: 'Planetary Fortress', depot: 'Supply Depot', supply: 'Supply Depot', rax: 'Barracks', fact: 'Factory', port: 'Starport', ebay: 'Engineering Bay', turret: 'Missile Turret', tank: 'Siege Tank', mine: 'Widow Mine', bc: 'Battlecruiser', stim: 'Stimpack', shield: 'Combat Shield', shields: 'Combat Shield', combatshields: 'Combat Shield', concussive: 'Concussive Shells', cloak: 'Banshee Cloak', cloakingfield: 'Banshee Cloak', bluflame: 'Infernal Pre-Igniter', blueflame: 'Infernal Pre-Igniter',
    hatch: 'Hatchery', pool: 'Spawning Pool', ov: 'Overlord', ovie: 'Overlord', overlords: 'Overlord', ling: 'Zergling', lings: 'Zergling', bane: 'Baneling', banes: 'Baneling', lingspeed: 'Metabolic Boost', zerglingspeed: 'Metabolic Boost', evo: 'Evolution Chamber', spine: 'Spine Crawler', spore: 'Spore Crawler', hydra: 'Hydralisk', hydras: 'Hydralisk', hydraden: 'Hydralisk Den', warren: 'Roach Warren', banenest: 'Baneling Nest', muta: 'Mutalisk', mutas: 'Mutalisk', nydus: 'Nydus Network', banespeed: 'Centrifugal Hooks', roachspeed: 'Glial Reconstitution', groovedspines: 'Evolve Grooved Spines', muscularaugments: 'Evolve Muscular Augments',
    gate: 'Gateway', cyber: 'Cybernetics Core', core: 'Cybernetics Core', cybercore: 'Cybernetics Core', robo: 'Robotics Facility', robobay: 'Robotics Bay', twilight: 'Twilight Council', cannon: 'Photon Cannon', battery: 'Shield Battery', wg: 'Warp Gate', warpgateresearch: 'Warp Gate', glaives: 'Resonating Glaives', storm: 'Psionic Storm', dt: 'Dark Templar', dts: 'Dark Templar', ht: 'High Templar', archives: 'Templar Archives', voidray: 'Void Ray', prism: 'Warp Prism', probe: '', probes: '', scv: '', scvs: '', drone: '', drones: '',
    '+1infantryweapons': 'Terran Infantry Weapons 1', '+1infantryarmor': 'Terran Infantry Armors 1', '+1groundweapons': 'Protoss Ground Weapons 1', '+1missile': 'Zerg Missile Weapons 1', '+1melee': 'Zerg Melee Weapons 1', '+1carapace': 'Zerg Ground Armors 1',
};
const BY_RACE = { gas: { Terran: 'Refinery', Protoss: 'Assimilator', Zerg: 'Extractor' }, expand: { Terran: 'Command Center', Protoss: 'Nexus', Zerg: 'Hatchery' }, natural: { Terran: 'Command Center', Protoss: 'Nexus', Zerg: 'Hatchery' } };

/** The game's name for what someone wrote, '' for a worker (left out of builds), or null. */
export function named(words, race) {
    const w = words.replace(/\(.*?\)|\[.*?\]/g, ' ').replace(/@.*$/, ' ').replace(/\blevel\s+(?=\d)/i, '').replace(/\barmor\b(?=\s*\d)/i, 'Armors').trim();
    const look = s => { const k = key(s), one = k.replace(/s$/, ''); return BY_RACE[k]?.[race] ?? BY_RACE[one]?.[race] ?? SHORT[k] ?? NAMES.get(k) ?? SHORT[one] ?? NAMES.get(one) ?? null; };
    // "Barracks Reactor" and "Reactor on Barracks" are the Reactor: that is all a replay says.
    const on = w.match(/\b(reactor|tech\s?lab)\b/i);
    return look(w) ?? (on ? look(on[1]) : null);
}

/** Text to steps. Lines we can't read come back in `lost`, so they can be shown and never silently dropped. */
export function read(text, race) {
    const steps = [], lost = [];
    for (const line of String(text ?? '').slice(0, 8000).split(/[\n;]+/)) {
        let rest = line.replace(/[\u2013\u2014|\t]/g, ' ').trim(); if (! rest) continue;
        const clock = rest.match(/(?:^|\s)(\d{1,2}):([0-5]\d)(?=\s|$)/), t = clock ? +clock[1] * 60 + +clock[2] : null;
        if (clock) rest = rest.replace(clock[0], ' ').trim();
        const food = rest.match(/^(\d{1,3})(?:\/\d+)?[.):]?(?=\s)/), supply = food && +food[1] <= 200 ? +food[1] : null;
        rest = (food ? rest.slice(food[0].length) : rest.replace(/^-\s+/, '')).replace(/^[-\s]+/, '').trim();
        for (const part of rest.split(/\s*,\s*/).filter(Boolean)) {
            const times = part.match(/\s*[x\u00d7]\s*(\d{1,2})\b|\b(\d{1,2})\s*[x\u00d7]\s+/i), name = named(times ? part.replace(times[0], ' ') : part, race);
            if (name === null) lost.push(part.slice(0, 60)); else if (name && steps.length < MOST) steps.push({ supply, t, name, count: Math.min(20, +(times?.[1] ?? times?.[2] ?? 1) || 1) });
        }
    }
    // Written in the order they're done. Where every step has a time, the time decides.
    if (steps.every(s => s.t !== null)) steps.sort((a, b) => a.t - b.t);
    return { steps, lost };
}
const clock = t => `${Math.floor(t / 60)}:${String(Math.floor(t % 60)).padStart(2, '0')}`;
export const write = steps => steps.map(s => `${s.supply ?? '-'} ${s.t === null ? '' : `${clock(s.t)} `}${s.name}${s.count > 1 ? ` x${s.count}` : ''}`).join('\n');
export const raceIn = text => { for (const race of ['Terran', 'Zerg', 'Protoss']) { const n = read(text, race).steps.map(s => RACE_OF(s.name)).filter(Boolean); if (n.length) return n[0]; } return null; };

/** What a player opened with, as a build: everything they started before FLUID, the same things in a row put together. */
export function taken(made, supplyAt) {
    const steps = [];
    for (const m of made) {
        if (m.t > FLUID || steps.length >= MOST) break;
        const last = steps.at(-1);
        if (last && last.name === m.name && m.t - last.t < 6) last.count++; else steps.push({ supply: supplyAt(m.t), t: Math.round(m.t), name: m.name, count: 1 });
    }
    return steps;
}

/**
 * A build held against what a player started. Each step is matched to the same one of theirs: the second Barracks to
 * the second Barracks. `slip` is the first step where they fell well behind in one go (or the worst, when none was
 * that bad): what comes after it is late because of it.
 */
export function alongside(steps, made, seconds) {
    const seen = {}, rows = steps.map(s => {
        const n = (seen[s.name] ?? 0) + 1; seen[s.name] = n + s.count - 1;
        // Zerglings come in twos and people count them both ways, so only the first ones are compared.
        const skip = s.name === 'Zergling' && n > 1, at = skip ? null : made.filter(m => m.name === s.name)[n - 1]?.t ?? null, loose = s.t === null || s.t > FLUID;
        const late = loose || at === null ? null : Math.round(at - s.t);
        const state = skip ? 'skip' : at === null ? (loose ? 'open' : seconds < s.t + 60 ? 'over' : 'missed') : loose ? 'done' : late <= spare(s.t) ? 'ok' : late <= 3 * spare(s.t) ? 'behind' : 'late';
        return { ...s, n, at, late, state };
    });
    const judged = rows.filter(r => ['ok', 'behind', 'late', 'missed'].includes(r.state)); let worst = 0, slip = null, most = 10;
    for (const r of judged) if (r.late !== null) { if (most < 30 && r.late - worst > most && r.state !== 'ok') { slip = { name: r.name, n: r.n, t: r.t, at: r.at, late: r.late, by: r.late - worst }; most = r.late - worst; } worst = Math.max(worst, r.late); }
    return { rows, judged: judged.length, ok: judged.filter(r => r.state === 'ok').length, slip };
}

/** What can be put in a build, for the race: its buildings, units and the upgrades people time. */
const UPGRADES = {
    Terran: ['Stimpack', 'Combat Shield', 'Concussive Shells', 'Terran Infantry Weapons 1', 'Terran Infantry Armors 1', 'Terran Vehicle Weapons 1', 'Infernal Pre-Igniter', 'Banshee Cloak'],
    Zerg: ['Metabolic Boost', 'Centrifugal Hooks', 'Glial Reconstitution', 'Zerg Melee Weapons 1', 'Zerg Missile Weapons 1', 'Zerg Ground Armors 1', 'Pneumatized Carapace', 'Burrow'],
    Protoss: ['Warp Gate', 'Charge', 'Blink', 'Resonating Glaives', 'Protoss Ground Weapons 1', 'Protoss Ground Armors 1', 'Psionic Storm', 'Extended Thermal Lance'],
};
export function choices(race) {
    const out = { Buildings: [], Units: [], Upgrades: UPGRADES[race] ?? [] }; let now = null;
    // units.json lists each race's units together, starting with its worker; the Archon is added at the end.
    for (const u of Object.values(data.units)) { now = { SCV: 'Terran', Probe: 'Protoss', Drone: 'Zerg' }[u.l] ?? now; if (u.k !== 'worker' && (u.l === 'Archon' ? 'Protoss' : now) === race) { const to = out[u.k === 'army' || u.k === 'other' ? 'Units' : 'Buildings']; if (! to.includes(u.l)) to.push(u.l); } }
    return out;
}
