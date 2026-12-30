/**
 * Writes resources/js/sc2/units.json, the part of the game's data a replay review needs, small enough to send
 * to a browser: node tools/sc2/replay-units.mjs. Run it after data/sc2/techtree.json or roster.json changes.
 * Costs are cumulative (a Baneling's includes its Zergling), which is what losing one is worth.
 */
import fs from 'node:fs';

const tree = JSON.parse(fs.readFileSync('data/sc2/techtree.json')), roster = JSON.parse(fs.readFileSync('data/sc2/roster.json'));
const fixes = Object.fromEntries(roster.corrections.map(c => [c.name, c]));
const label = n => roster.labels[n] ?? n.replace(/(?<=[a-z])(?=[A-Z])/g, ' ');
const HALLS = ['CommandCenter', 'OrbitalCommand', 'PlanetaryFortress', 'Nexus', 'Hatchery', 'Lair', 'Hive'];
const WORKERS = ['SCV', 'Probe', 'Drone'];
// The other shapes a unit takes in a replay, as the unit a player knows it as.
const SHAPES = /(Burrowed|Sieged|Phasing|Assault|AG|AP|Flying|Uprooted|Lowered|SiegeMode)$/;
const ODD = { VikingAssault: 'VikingFighter', LiberatorAG: 'Liberator', ThorAP: 'Thor', WarpGate: 'Gateway', OverlordTransport: 'Overlord', OverseerSiegeMode: 'Overseer', Reactor: 'BarracksReactor', TechLab: 'BarracksTechLab' };
const NOT_ARMY = ['Larva', 'Egg', 'MULE', 'Interceptor', 'Broodling', 'AdeptPhaseShift', 'DisruptorPhased', 'Overlord', 'Overseer', 'OverlordTransport'];

const units = {};
for (const race of Object.values(roster.races)) for (const [list, building] of [[race.units, false], [race.structures, true]]) for (const name of list) {
    const u = tree.Unit.find(x => x.name === name); if (! u) continue;
    const f = fixes[name] ?? {};
    const kind = WORKERS.includes(name) ? 'worker' : HALLS.includes(name) ? 'hall' : building ? 'building' : NOT_ARMY.includes(name) ? 'other' : 'army';
    units[name] = { l: label(name), m: f.minerals ?? u.minerals, g: f.gas ?? u.gas, t: Math.round((f.seconds ?? u.time / 22.4) * 10) / 10, k: kind };
}
units.Archon = { l: 'Archon', m: 175, g: 275, t: 9, k: 'army' };
const shapes = {};
for (const u of tree.Unit) {
    if (units[u.name]) continue;
    const base = ODD[u.name] ?? u.name.replace(SHAPES, '');
    if (units[base]) shapes[u.name] = base;
}
// The game's own file keeps old working names for these; players know them by the ones on the button.
const NAMES = { ShieldWall: 'Combat Shield', PunisherGrenades: 'Concussive Shells', HighCapacityBarrels: 'Infernal Pre-Igniter', CentrificalHooks: 'Centrifugal Hooks', zerglingmovementspeed: 'Metabolic Boost', zerglingattackspeed: 'Adrenal Glands', overlordspeed: 'Pneumatized Carapace', overlordtransport: 'Overlord Transport', BlinkTech: 'Blink', AdeptPiercingAttack: 'Resonating Glaives', WarpGateResearch: 'Warp Gate', DarkTemplarBlinkUpgrade: 'Shadow Stride', PsiStormTech: 'Psionic Storm' };
const upgrades = {};
for (const u of tree.Upgrade) upgrades[u.name] = { l: NAMES[u.name] ?? label(u.name).replace(/ Level(\d)$/, ' $1'), t: Math.round(u.cost.time / 22.4) };
fs.writeFileSync('resources/js/sc2/units.json', JSON.stringify({ units, shapes, upgrades }));
console.log(Object.keys(units).length, 'units', Object.keys(shapes).length, 'shapes', Object.keys(upgrades).length, 'upgrades', fs.statSync('resources/js/sc2/units.json').size, 'bytes');
