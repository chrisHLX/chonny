/**
 * What /sc2/review is drawn with: its icons and the pieces every part of the page shares. The icons are our own drawings,
 * one for each kind of thing. They are not Blizzard's art, and none of them stands for the game's or a race's logo.
 */
export const BLUE = '#3FA7F5', RED = '#E5534B', GREEN = '#34C38F', GOLD = '#C8952C', GREY = '#8F8F8F';
export const esc = s => String(s ?? '').replace(/[&<>"']/g, c => `&#${c.charCodeAt(0)};`);
export const clock = s => `${Math.floor(s / 60)}:${String(Math.floor(s % 60)).padStart(2, '0')}`;
export const PANEL = 'rounded-xl bg-surface-1 ring-1 ring-inset ring-white/[.06]';

/* ---- drawings, on a 24 by 24 grid ---- */
const DRAWN = {
    base: 'M3 20h18M5 20v-7l7-7 7 7v7M10 20v-4.5h4V20M12 6V3',
    supply: 'M12 3l8 4.2v9.6L12 21l-8-4.2V7.2zM4 7.2l8 4.3 8-4.3M12 11.5V21',
    gas: 'M12 3c3.8 4.6 6 7.9 6 11.2A6 6 0 0 1 6 14.2C6 10.9 8.2 7.6 12 3zM9.5 15a2.8 2.8 0 0 0 2.5 2.5',
    crystal: 'M12 2.5l4.5 5v9L12 21.5l-4.5-5v-9zM7.5 7.5L12 10l4.5-2.5M12 10v11.5',
    barracks: 'M3 20h18M5 20V10l7-5 7 5v10M9 20v-5h6v5M9 11h6',
    gear: 'M12 8.5a3.5 3.5 0 1 0 0 7 3.5 3.5 0 0 0 0-7zM12 3v2.5M12 18.5V21M3 12h2.5M18.5 12H21M5.6 5.6l1.8 1.8M16.6 16.6l1.8 1.8M18.4 5.6l-1.8 1.8M7.4 16.6l-1.8 1.8',
    port: 'M4 20h16M12 3l2.5 6.5L20 13v2l-6-1.2V17h-4v-3.2L4 15v-2l5.5-3.5z',
    arch: 'M3 20h18M5 20v-8a7 7 0 0 1 14 0v8M9.5 20v-7a2.5 2.5 0 0 1 5 0v7',
    ring: 'M12 4a8 8 0 1 0 0 16 8 8 0 0 0 0-16zM12 8.5a3.5 3.5 0 1 0 0 7 3.5 3.5 0 0 0 0-7z',
    pool: 'M3 14c0-2.5 4-4.5 9-4.5s9 2 9 4.5-4 4.5-9 4.5-9-2-9-4.5zM8 9.5C8 7 9 5 7.5 3.5M13 9.5c0-2 1.5-3.5.5-6M17.5 10.5c0-1.5 1-2.5.5-4',
    den: 'M3 19h18M5 19c0-7 3-12 7-12s7 5 7 12M9.5 19c0-3 1-5 2.5-5s2.5 2 2.5 5M7.5 8.5L6 5M16.5 8.5L18 5',
    flask: 'M9.5 3h5M10.5 3v6L5.3 18a2 2 0 0 0 1.7 3h10a2 2 0 0 0 1.7-3L13.5 9V3M7.8 15h8.4',
    armoury: 'M4 20h16M6 20V9l6-4 6 4v11M9 12l3-2.5 3 2.5M9 16l3-2.5 3 2.5',
    star: 'M12 3l2.6 6 6.4.600-4.9 4.2 1.5 6.3L12 16.7l-5.6 3.4 1.5-6.3L3 9.6 9.4 9z',
    turret: 'M6 20h12M8 20l1-6h6l1 6M7 14h10M12 10V3M8.5 10h7M8.5 10V6M15.5 10V6',
    bunker: 'M3 18h18M4 18c0-6 3.5-10 8-10s8 4 8 10M8 14h3M13 14h3',
    battery: 'M12 3l8 3v6c0 4.8-3.5 7.5-8 9-4.5-1.5-8-4.2-8-9V6zM12.5 7.5L9.5 12.5h5l-3 4.5',
    addon: 'M5 5h14v14H5zM12 9v6M9 12h6',
    pick: 'M4.5 19.5L14 10M7.5 5.5C13 4 20 11 18.5 16.5M12.2 5.2l6.6 6.6',
    person: 'M12 4a3.5 3.5 0 1 0 0 7 3.5 3.5 0 0 0 0-7zM5 20.5c0-4 3-6.5 7-6.5s7 2.5 7 6.5',
    gun: 'M3 9h14l4 2v2h-9l-2 2H8l-2 5H3l1.5-6M12 9V6.5',
    blade: 'M20 4l-9.5 9.5M20 4l-1 5-7 7-4-4 7-7zM6 12.5L11.5 18M8.5 15.5L4 20',
    tank: 'M3 15.5h18l-2.5 4h-13zM6.5 15.5V11h7.5v4.5M14 12.5h7',
    car: 'M3 15l2-4 5-1 3-3h4l4 5v3M6.5 14a2.5 2.5 0 1 0 0 5 2.5 2.5 0 0 0 0-5zM17.5 14a2.5 2.5 0 1 0 0 5 2.5 2.5 0 0 0 0-5zM9 16.5h6',
    mech: 'M8 4h8v7H8zM8 7H4v5M16 7h4v5M9.5 11L8 16v4H5.5M14.5 11l1.5 5v4h2.5M11 7.5h2',
    jet: 'M12 2.5l2.3 7L21 13.5v2l-6.5-1.3-.7 4.3 2.2 1.5v1.5h-8V20l2.2-1.5-.7-4.3L3 15.5v-2l6.7-4z',
    ship: 'M12 2.5c2 2.5 3 5.5 3 9l5 3.5-4.5 1-1 3.5H9.5l-1-3.5L4 15l5-3.5c0-3.5 1-6.5 3-9zM12 8v5',
    carry: 'M12 3v9M8.5 8.5L12 12l3.5-3.5M4 14v6h16v-6',
    eye: 'M2.5 12S6 5.5 12 5.5 21.5 12 21.5 12 18 18.5 12 18.5 2.5 12 2.5 12zM12 9.2a2.8 2.8 0 1 0 0 5.6 2.8 2.8 0 0 0 0-5.6z',
    moon: 'M19.5 14.5A8 8 0 1 1 10 4a6.5 6.5 0 0 0 9.5 10.5zM15 4.5l3 3M18 4.5l-3 3',
    spark: 'M12 3l1.8 7.2L21 12l-7.2 1.8L12 21l-1.8-7.2L3 12l7.2-1.8z',
    crown: 'M4 19h16M4.5 15.5L3 6.5l5 4L12 4l4 6.5 5-4-1.5 9z',
    claws: 'M6.5 4C5 9.5 5.5 15 9 20M12.5 3c-1.5 6-1 12 2.5 18M18.5 4c-1.2 4.5-1 8.5.800 12.5',
    burst: 'M12 7.5a4.5 4.5 0 1 0 0 9 4.5 4.5 0 0 0 0-9zM12 2.5v2M12 19.5v2M2.5 12h2M19.5 12h2M5.3 5.3l1.4 1.4M17.3 17.3l1.4 1.4M18.7 5.3l-1.4 1.4M6.7 17.3l-1.4 1.4',
    shell: 'M4 15c0-5 3.5-9 8-9s8 4 8 9zM8 15c0-4 1.5-7 4-9 2.5 2 4 5 4 9M6 15l-2 4M18 15l2 4M12 15v4',
    spines: 'M12 21V9M12 9L8 3M12 9l4-6M12 14L5 8M12 14l7-6M12 19l-6-5M12 19l6-5',
    wings: 'M12 8v11M12 10C9 5 5.5 4 2.5 5c.500 5 3.5 9 9.5 9M12 10c3-5 6.5-6 9.5-5-.5 5-3.5 9-9.5 9M9.5 21l2.5-2 2.5 2',
    pod: 'M12 4c4.5 0 8 2.5 8 6s-3.5 5.5-8 5.5S4 13.5 4 10s3.5-6 8-6zM8 15l-1 5M12 15.5V21M16 15l1 5',
    fast: 'M13.5 2.5L5 13.5h6l-1 8 8.5-11h-6z',
    sharp: 'M6 12l6-6 6 6M6 18.5l6-6 6 6',
    guard: 'M12 3l8 3v6c0 4.8-3.5 7.5-8 9-4.5-1.5-8-4.2-8-9V6zM12 8.5v7M8.5 12h7',
    // the page's own buttons and labels
    down: 'M6 9.5l6 6 6-6', back: 'M15 5l-7 7 7 7', next: 'M9 5l7 7-7 7', plus: 'M12 5v14M5 12h14', close: 'M6 6l12 12M18 6L6 18', check: 'M5 12.5l4.5 4.5L19 7.5',
    pencil: 'M4 20h4L19 9l-4-4L4 16zM13 7l4 4', bin: 'M4 7h16M9 7V4h6v3M6 7l1 13h10l1-13M10 11v5M14 11v5', aim: 'M12 4a8 8 0 1 0 0 16 8 8 0 0 0 0-16zM12 1.5V6M12 18v4.5M1.5 12H6M18 12h4.5', keep: 'M6 3.5h12V21l-6-4.5L6 21z',
    folder: 'M3 6h6.5l2 2.5H21V19H3z', file: 'M6 3h8l4 4v14H6zM14 3v4h4M12 17v-6M9.5 13.5L12 11l2.5 2.5', find: 'M10.5 4a6.5 6.5 0 1 0 0 13 6.5 6.5 0 0 0 0-13zM15.5 15.5L20.5 20.5', out: 'M14 4h6v6M20 4l-9 9M18 14v6H4V6h6', people: 'M9 5a3 3 0 1 0 0 6 3 3 0 0 0 0-6zM3 19c0-3.5 2.5-5.5 6-5.5s6 2 6 5.5M16 5.5a3 3 0 0 1 0 5.5M18 14c2 .8 3 2.5 3 5', bars: 'M5 20v-7M12 20V4M19 20v-11', steps: 'M9 6h11M9 12h11M9 18h11M4.5 6h.010M4.5 12h.010M4.5 18h.010', clockface: 'M12 4a8 8 0 1 0 0 16 8 8 0 0 0 0-16zM12 7.5V12l3 2',
};
export const icon = (name, size = 'w-4 h-4', more = '') => `<svg class="${size} shrink-0 ${more}" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="${DRAWN[name] ?? DRAWN.spark}"/></svg>`;

/* ---- what each thing in the game is drawn as, and what it's for ---- */
const MONEY = '#7CC7F2', MAKES = '#D6D9DE', TECH = '#B7A3F5', ARMY = '#F0B678', SAFE = '#8FD3B6';
const KINDS = [
    [MONEY, { base: 'Command Center|Orbital Command|Planetary Fortress|Nexus|Hatchery|Lair|Hive', supply: 'Supply Depot|Pylon', pod: 'Overlord', gas: 'Refinery|Assimilator|Extractor', pick: 'SCV|Probe|Drone' }],
    [MAKES, { barracks: 'Barracks', gear: 'Factory|Robotics Facility', port: 'Starport', arch: 'Gateway', ring: 'Stargate', pool: 'Spawning Pool', addon: 'Reactor|Tech Lab' }],
    [SAFE, { bunker: 'Bunker', turret: 'Missile Turret|Photon Cannon|Spore Crawler|Sensor Tower', battery: 'Shield Battery', spines: 'Spine Crawler' }],
    [TECH, { armoury: 'Engineering Bay|Armory|Forge|Evolution Chamber', flask: 'Cybernetics Core|Twilight Council|Templar Archives|Robotics Bay|Ghost Academy|Infestation Pit', star: 'Fusion Core|Fleet Beacon|Greater Spire', moon: 'Dark Shrine', den: 'Roach Warren|Baneling Nest|Hydralisk Den|Lurker Den|Nydus Network|Ultralisk Cavern', wings: 'Spire' }],
    [ARMY, { gun: 'Marine|Marauder|Reaper|Adept|Stalker', blade: 'Zealot', moon: 'Dark Templar|Ghost', spark: 'High Templar|Sentry|Archon|Infestor|Viper', car: 'Hellion|Cyclone', burst: 'Baneling|Widow Mine|Disruptor', tank: 'Siege Tank|Immortal', mech: 'Hellbat|Thor|Colossus', jet: 'Viking|Banshee|Liberator|Phoenix|Void Ray|Oracle', ship: 'Battlecruiser|Carrier|Tempest|Mothership', carry: 'Medivac|Warp Prism', eye: 'Raven|Observer|Overseer', crown: 'Queen', claws: 'Zergling|Ultralisk', shell: 'Roach|Ravager|Swarm Host', spines: 'Hydralisk|Lurker', wings: 'Mutalisk|Corruptor|Brood Lord' }],
];
const LOOK = new Map(KINDS.flatMap(([colour, kinds]) => Object.entries(kinds).flatMap(([k, names]) => names.split('|').map(n => [n, [k, colour]]))));
/** Anything else that can be started is an upgrade. */
export const look = name => LOOK.get(name) ?? [/Weapon/.test(name) ? 'sharp' : /Armor|Shield|Carapace|Plating/.test(name) ? 'guard' : 'fast', TECH];
export const tile = (name, size = 'w-7 h-7', more = '') => { const [k, c] = look(name); return `<span class="${size} shrink-0 rounded-md grid place-items-center ${more}" style="color:${c};background:${c}1f">${icon(k, 'w-[62%] h-[62%]')}</span>`; };

/* ---- the races: a plate, a claw and a crystal ---- */
const EMBLEM = { Terran: ['#7FB2E5', 'M12 2.5l8.2 4.75v9.5L12 21.5l-8.2-4.75v-9.5zM8 9.5h8M12 9.5V17'], Zerg: ['#C08BE8', 'M4 5c5 0 8 2.5 8 7s-2.5 7-6 8.5M20 5c-5 0-8 2.5-8 7M20.5 11c-3.5.500-5.5 2.5-5.5 6'], Protoss: ['#E9C65B', 'M12 2l5.5 10L12 22 6.5 12zM12 7.5l2.5 4.5L12 16.5 9.5 12zM3 12h3.5M17.5 12H21'] };
export const tint = race => EMBLEM[race]?.[0] ?? '#8F8F8F';
export const emblem = (race, size = 'w-5 h-5') => `<span class="emblem ${size} shrink-0 rounded-[5px] inline-grid place-items-center" style="color:${tint(race)};background:${tint(race)}24" title="${esc(race)}"><svg class="w-[70%] h-[70%]" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linejoin="round" stroke-linecap="round" aria-hidden="true"><path d="${EMBLEM[race]?.[1] ?? DRAWN.spark}"/></svg></span>`;

/* ---- shared pieces ---- */
export const heading = (title, sub = '', action = '') => `<div class="flex items-end gap-3 mt-10 mb-3"><div class="min-w-0"><h2 class="text-[20px] font-bold text-ink leading-tight">${title}</h2>${sub ? `<p class="text-[13px] text-ink-muted mt-1">${sub}</p>` : ''}</div>${action ? `<div class="ml-auto shrink-0">${action}</div>` : ''}</div>`;
export const link = (attr, words) => `<button ${attr} class="inline-flex items-center gap-1 text-[13px] text-gold-light font-semibold hover:underline">${words}${icon('next', 'w-3.5 h-3.5')}</button>`;
export const button = (attr, words, pic, kind = 'secondary') => `<button ${attr} class="btn-${kind} !text-[13px] !py-2 ${kind === 'ghost' ? '!px-3.5' : '!px-4'}">${pic ? icon(pic) : ''}${words}</button>`;
/** A choice between a few: one pill with the chosen part lit. */
export const segments = (attr, options, on) => `<div class="inline-flex flex-wrap gap-1 rounded-[20px] bg-black/30 ring-1 ring-inset ring-white/[.07] p-1">${options.map(([k, words, pic = '']) => `<button data-${attr}="${esc(k)}" aria-pressed="${k === on}" class="inline-flex items-center gap-1.5 rounded-full px-3 py-1.5 text-[13px] font-semibold transition-colors ${k === on ? 'bg-ink text-black [&_.emblem]:!bg-black' : 'text-ink-muted hover:text-ink'}">${pic}${words}</button>`).join('')}</div>`;
/** How much of something, as a ring with the number in it. */
export const ring = (share, colour, inside, under) => { const r = 23, round = 2 * Math.PI * r, part = Math.max(0, Math.min(1, share)); return `<span class="inline-flex flex-col items-center gap-1.5 w-[76px]"><span class="relative w-14 h-14 grid place-items-center"><svg viewBox="0 0 56 56" class="absolute inset-0 -rotate-90" aria-hidden="true"><circle cx="28" cy="28" r="${r}" fill="none" stroke="#fff" stroke-opacity=".09" stroke-width="5"/>${part > 0 ? `<circle cx="28" cy="28" r="${r}" fill="none" stroke="${colour}" stroke-width="5" stroke-linecap="round" stroke-dasharray="${part * round} ${round}"/>` : ''}</svg><b class="relative text-[14px] text-ink tabular-nums">${inside}</b></span><span class="text-[11.5px] leading-tight text-center text-ink-muted">${under}</span></span>`; };
export const fold = (words, body, more = '') => `<details class="group ${PANEL} ${more}"><summary class="flex items-center gap-2 px-5 py-3.5 cursor-pointer list-none [&::-webkit-details-marker]:hidden text-[13.5px] font-semibold text-ink-muted hover:text-ink">${icon('next', 'w-4 h-4', 'transition-transform group-open:rotate-90')}${words}</summary><div class="px-5 pb-5">${body}</div></details>`;
/** Wins and losses in one bar. */
export const record = (won, all) => `<span class="flex h-1.5 w-full rounded-full overflow-hidden gap-[2px]"><i style="width:${won / all * 100}%;background:${GREEN}"></i><i class="flex-1" style="background:${RED}"></i></span>`;
