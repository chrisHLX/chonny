/**
 * Writes public/sc2-sample-games.json, the example on /sc2/review: node tools/sc2/sample-games.mjs OUT YOUR-TOON a.SC2Replay ...
 * Names, accounts and dates are taken out, so nobody in the games can be told from it. The tests read it too.
 */
import fs from 'node:fs';
import readReplay, { text } from '../../resources/js/sc2/replay.js';

const [out, toon, ...files] = process.argv.slice(2);
// Which of a player's numbers, and which fields of an event, review.js looks at. The rest is most of the file.
const STATS = [0, 1, 2, 3, 4, 11, 12, 13, 14, 15, 16, 17, 20, 23, 26, 29, 30, 31, 32], FIELDS = { 1: [0, 1, 2, 3, 5, 6, 7, 8], 2: [0, 1, 2, 3, 4, 5, 6], 4: [0, 1, 2], 5: [0, 1, 2], 6: [0, 1, 2, 3, 5, 6], 7: [0, 1] };
const plain = v => (v instanceof Uint8Array ? text(v) : v);
const games = [];
for (const [n, f] of files.entries()) {
    const b = fs.readFileSync(f), g = await readReplay(b.buffer.slice(b.byteOffset, b.byteOffset + b.length)), me = g.players.find(p => p.toon === toon);
    let ally = 0, foe = 0;
    g.players = g.players.map(p => ({ ...p, toon: p === me ? 'you' : 'x', name: p === me ? 'You' : p.control === 3 ? 'Computer' : p.team === me.team ? `Ally${++ally > 1 ? ` ${ally}` : ''}` : `Opponent ${++foe}` }));
    // Only what the review reads: no positions, no who-controls-what, and times to a hundredth.
    g.events = g.events.filter(e => [0, 1, 2, 4, 5, 6, 7].includes(e.id) && ! /^Beacon|Dummy/.test(plain(e.e[2]) ?? '')).map(e => { const v = {};
        if (e.id === 0) { v[0] = e.e[0]; v[1] = Object.fromEntries(STATS.map(k => [k, e.e[1][k]])); }
        else for (const k of FIELDS[e.id]) if (e.e[k] != null) v[k] = plain(e.e[k]);
        return { id: e.id, t: Math.round(e.t * 100) / 100, e: v }; });
    g.at = 1700000000 - n * 86400;
    games.push(g);
}
fs.writeFileSync(out, `[${games.map(g => JSON.stringify(g)).join(',\n')}]`);
console.log(games.length, 'games', fs.statSync(out).size, 'bytes');
