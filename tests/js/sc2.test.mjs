/** /sc2/review: node --test tests/js. The games are the page's own examples, real ladder games with the names taken out. */
import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import bunzip2 from '../../resources/js/sc2/bz2.js';
import readReplay from '../../resources/js/sc2/replay.js';
import review, { unfit, percent, GOALS } from '../../resources/js/sc2/review.js';

import popular from '../../resources/js/sc2/builds.json' with { type: 'json' };
import names from '../../resources/js/sc2/units.json' with { type: 'json' };
import { read as readOrder, write, taken, alongside, sources, choices } from '../../resources/js/sc2/order.js';
import { match, answers } from '../../resources/js/sc2/builds.js';

const games = JSON.parse(fs.readFileSync(new URL('../../public/sc2-sample-games.json', import.meta.url)));
const me = g => g.players.find(p => p.toon === 'you').id;
const PACKED = 'QlpoOTFBWSZTWQXuE6gABzh/////////////////////////////////////////////sAFYCEmAAmAAJgAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAkwAEwABMAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAABJVRp6p6mTZQ0GgDQGQ0DJoAAaA0ZNGgBiDEaD1NPUDJoAAADQGgADQAA0AAANADQA0AAAAPDg4snJiXM5e5ukwdWjWYzKZu00msOCQgm7vOJzOp3PJ7Pp+8N6DFAkIIkEhA1BIQOSQhBQ6JRXl6o1HpD3SaVS6ZTXx9pz9T6hUalU6pVatV6xWa1W65XX+vV+wWGxWOAsllgYJ7BIQWaDs9ohLTarXbLbbrfcGgCQguMLDQ9yucCCAEmaQhB/rq/gkIHcEhAxERLYEhA1BIQXZwBIQM2QJCC7twSEEBeHEEhA2BIQXq9sAkIGzUEhAwwAkIL46MgSEEZfWgJCBmCQgburAJCC/Ql/wDq7O7w8vT2+Pr8/wEDBQcJCw0PERMVFxkbHR8hIyUnKSstLzEzNTc5Oz0/QUNFR0lLTU9RU1VXWVtdX2FjZWdpa21vcXN1d3l7fX+Bg4WHiYuNj5GTlZeZm52foaOlp6mrra+xs7W3ubu9v8HDxcfJy83P0dPV19nb3d/h4+Xn6evt7/Hz9ff5+i7kinChIAvcJ1A';

test('bzip2 unpacks to what went in, and refuses what is not bzip2', () => {
    const want = Buffer.concat([Buffer.from('aaaaaaaaaaaaaaaaaaaaaaaa Zergling Marine Zealot '.repeat(300)), Buffer.from(Array.from({ length: 256 }, (_, i) => i))]);
    const src = new Uint8Array(Buffer.from(PACKED, 'base64'));
    assert.deepEqual(Buffer.from(bunzip2(src)), want);
    assert.throws(() => bunzip2(new Uint8Array(100)));
    for (let i = 0; i < src.length; i++) { const bad = src.slice(); bad[i] ^= 0x55; try { bunzip2(bad); } catch { /* a clean refusal is what we want */ } }
    assert.throws(() => bunzip2(src.slice(0, 60)));
    assert.throws(() => bunzip2(src, 1000).length > 1e6 || (() => { throw new Error('small'); })());
});

test('a file that is not a replay is refused', async () => {
    for (const b of [new Uint8Array(0), new Uint8Array(64), new TextEncoder().encode('MPQ\x1b'.padEnd(400, 'x'))]) await assert.rejects(readReplay(b.slice().buffer));
});

test('the example games carry nobody\'s name or account', () => {
    for (const g of games) for (const p of g.players) {
        assert.match(p.name, /^(You|Computer|Ally( \d)?|Opponent \d)$/);
        assert.match(p.toon, /^(you|x)$/);
    }
});

test('every habit is a share of its chances, and every miss is inside the game', () => {
    for (const g of games) {
        assert.equal(unfit(g), null);
        const r = review(g, me(g));
        for (const p of g.players) for (const [id, h] of Object.entries(r.habits[p.id])) {
            assert.ok(id in GOALS);
            assert.ok(h.missed >= 0 && h.missed <= h.chances + 0.01, `${g.map} ${id} ${h.missed}/${h.chances}`);
            if (h.chances) assert.ok(percent(h) >= 0 && percent(h) <= 100);
            for (const m of h.misses) assert.ok(m.t >= 0 && m.t <= g.seconds + 1);
        }
        assert.ok(r.fights.length > 0 && r.lead.length > 20);
    }
});

test('supply blocks and idle bases come out where they were', () => {
    // Ten minutes of one Command Center: workers on the beat, but none between 1:00 and 2:00, and 14 of 14 supply from 3:00 to 3:30.
    const e = [], stats = (t, used, made) => ({ id: 0, t, e: { 0: 1, 1: { 0: 50, 2: 800, 4: 14, 29: used * 4096, 30: made * 4096 } } });
    const born = (i, t, name, maker) => ({ id: 1, t, e: { 0: i, 1: 1, 2: name, 3: 1, 4: 1, 5: 10, 6: 10, ...(maker ? { 7: maker, 8: 1 } : {}) } });
    e.push(born(1, 0, 'CommandCenter')); for (let i = 0; i < 12; i++) e.push(born(10 + i, 0, 'SCV'));
    for (let t = 12.1, i = 50; t < 600; t += 12.1) if (t < 60 || t > 132) e.push(born(i++, t, 'SCV', 1));
    for (let t = 0; t < 600; t += 160 / 22.4) e.push(t > 180 && t < 210 ? stats(t, 14, 14) : stats(t, 13, 15));
    e.sort((a, b) => a.t - b.t);
    const r = review({ seconds: 600, map: 'x', events: e, players: [{ id: 1, team: 0, result: 0, race: 'Terran' }, { id: 2, team: 1, result: 0, race: 'Zerg' }] }, 1).habits[1];
    assert.equal(r.supply.misses.length, 1);
    assert.ok(Math.abs(r.supply.misses[0].t - 180) < 8 && Math.abs(r.supply.misses[0].secs - 30) < 8);
    const idle = r.workers.misses.filter(m => m.secs > 30);
    assert.equal(idle.length, 1);
    assert.ok(Math.abs(idle[0].t - 48.4) < 14 && Math.abs(idle[0].secs - 72) < 14, JSON.stringify(idle));
});

test('arcade maps, short games and one player on their own are left out, with the reason', () => {
    const g = games[0];
    assert.match(unfit({ ...g, seconds: 60 }), /minute and a half/);
    assert.match(unfit({ ...g, events: [] }), /custom and arcade/);
    assert.match(unfit({ ...g, players: g.players.slice(0, 1) }), /only one player/);
});

test('the game was decided after the last time it was close', () => {
    for (const g of games) {
        const { turn, lead } = review(g, me(g)), result = g.players.find(p => p.toon === 'you').result, way = result === 1 ? 1 : -1;
        if (turn.t !== null) assert.ok(lead.filter(l => l.t > turn.t).every(l => l.all * way > 0));
    }
});

test('every popular build is written with things that exist, in order, with a mark and a source', () => {
    const known = new Set([...Object.values(names.units), ...Object.values(names.upgrades)].map(u => u.l)), ids = new Set();
    for (const race of ['Terran', 'Zerg', 'Protoss']) for (const b of popular[race]) {
        assert.ok(! ids.has(b.id)); ids.add(b.id);
        for (const [, name] of b.steps) assert.ok(known.has(name), `${b.id}: ${name}`);
        for (const [name] of b.not ?? []) assert.ok(known.has(name));
        for (const name of (b.order ?? []).flat()) assert.ok(known.has(name.replace(/ \d$/, '')));
        const times = b.steps.map(q => q[0]).filter(t => t !== null);
        assert.deepEqual(times, [...times].sort((x, y) => x - y), b.id);
        assert.ok(b.steps.some(q => q[3]) && b.src.every(u => u.startsWith('https://')));
    }
});

test('a build played to its own times is that build, and played evenly slower it still is', () => {
    for (const race of ['Terran', 'Zerg', 'Protoss']) for (const b of popular[race]) for (const pace of [1, 1.3]) {
        // A step with no time goes in after the others, or just before it has to be up; earlier ones of the same thing are filled in too.
        const steps = b.steps.flatMap(([t, name, n = 1], i) => { const by = n === 1 && b.by?.find(q => q[0] === name)?.[1], at = t !== null ? t * pace : by ? by - 5 : 400 + i * 5, held = b.steps.filter(q => q[1] === name).map(q => q[2] ?? 1); return [...Array(n).keys()].map(k => k + 1).filter(k => k === n || (k < n && ! held.includes(k) && ! held.some(h => h > k && h < n))).map(k => ({ t: at - (n - k) * 0.1, name, kind: 'building' })); }).sort((x, y) => x.t - y.t);
        const m = match(race, steps, 700);
        assert.equal(m.id, b.id, `${b.id} at ${pace} came out as ${m.id} (${m.score})`);
        assert.equal(m.level, 'follows', `${b.id} at ${pace}: ${m.score}`);
        if (pace === 1) assert.equal(m.left, null, `${b.id}: ${JSON.stringify(m.left)}`);
    }
});

test('a change of plan is seen where it happens, and a shared opening is not one', () => {
    const roach = [[43, 'Spawning Pool'], [72, 'Hatchery'], [73, 'Extractor'], [95, 'Queen'], [156, 'Metabolic Boost'], [201, 'Roach Warren'], [241, 'Hatchery'], [271, 'Roach'], [277, 'Lair']].map(([t, name]) => ({ t, name }));
    assert.equal(match('Zerg', roach, 600).from, null);
    const bio = popular.Terran[0].steps.filter(q => q[0] !== null).map(([t, name]) => ({ t, name })), odd = [...bio, { t: 100, name: 'Fusion Core' }].sort((a, b) => a.t - b.t);
    assert.deepEqual([match('Terran', odd, 600).left.name, match('Terran', odd, 600).left.why], ['Fusion Core', 'extra']);
    assert.equal(match('Terran', bio, 90), null);
});

test('an answer is late only when the threat did damage before it', () => {
    const dt = { owner: 2, label: 'Dark Templar', from: 300, done: 320, end: null, worth: 250, by: null }, turret = done => ({ owner: 1, label: 'Missile Turret', from: done - 18, done, end: null, worth: 100, by: null });
    const dead = t => ({ owner: 1, label: 'Marine', from: 100, done: 100, end: t, worth: 500, by: { owner: 2, label: 'Dark Templar' } }), builds = { 1: [{ t: 100, name: 'Command Center', kind: 'hall' }], 2: [{ t: 90, name: 'Nexus', kind: 'hall' }, { t: 240, name: 'Dark Shrine', kind: 'building' }] };
    const ask = units => answers(1, 'Terran', [2], units, builds, {}, [], 600)[0];
    assert.deepEqual([ask([dt, turret(400), dead(350)]).late, ask([dt, turret(400), dead(350)]).lost], [true, 500]);
    assert.equal(ask([dt, turret(310), dead(350)]).late, false);
    assert.equal(ask([dt, turret(400), dead(450)]).late, false);
    assert.equal(ask([dt, dead(350)]).reply, null);
});

test('what a side has after a fight is what it had, less what died, plus what was made', () => {
    for (const g of games) for (const f of review(g, me(g)).fights) for (const side of [f.us, f.them]) {
        const cost = Object.fromEntries(Object.values(names.units).map(u => [u.l, u.m + u.g]));
        for (const at of ['before', 'after']) assert.equal(side.rows.reduce((n, r) => n + r[at] * cost[r.name], 0), side[at]);
        for (const r of side.rows) assert.ok(r.before >= 0 && r.after >= 0 && r.lost >= 0);
    }
});

test('a game from the patch that began with 8 workers is read, and not held to 12-worker builds', () => {
    const g = games[0], few = new Set(); const events = g.events.filter(({ id, t, e }) => { if (id !== 1 || t !== 0 || ! /^(SCV|Probe|Drone)$/.test(e[2])) return true; const k = e[3]; few[k] = (few[k] ?? 0) + 1; return few[k] <= 8; });
    assert.equal(unfit({ ...g, events }), null);
    assert.ok(Object.values(review({ ...g, events }, me(g)).matches).every(m => m === null));
});

test('every full build order is read whole, in order, says who it is from, and opens with that build', () => {
    for (const race of ['Terran', 'Zerg', 'Protoss']) for (const b of popular[race]) {
        const all = sources(b.id);
        // Without a guide, no step past the shared opening may claim a time.
        if (! all.length) assert.ok(b.steps.every(q => q[0] === null || (b.opening && q[0] <= 165)), b.id); else assert.deepEqual(all.map(v => v.src), b.src);
        for (const v of all) {
            const { steps, lost } = readOrder(v.steps, race);
            assert.deepEqual(lost, [], b.id);
            assert.ok(steps.length >= 5 && steps.every(q => q.t !== null) && v.by && v.src.startsWith('https://') && v.patch, b.id);
            assert.deepEqual(readOrder(write(steps), race).steps, steps, b.id);   // what is written is what is read back
        }
    }
});

test('a build is read the way people write them, and what can\'t be read is said', () => {
    const { steps, lost } = readOrder('14  0:18\tSupply Depot (ramp)\n16 rax\n2x Barracks\n19\t1:28\tReaper, Orbital\n20 1:40 CC\n- Terran Infantry Weapons Level 1\n24 Reactor on Barracks\n21 1:45 SCV\n30 <img src=x onerror=alert(1)>', 'Terran');
    assert.deepEqual(steps.map(q => [q.supply, q.t, q.name, q.count]), [[14, 18, 'Supply Depot', 1], [16, null, 'Barracks', 1], [null, null, 'Barracks', 2], [19, 88, 'Reaper', 1], [19, 88, 'Orbital Command', 1], [20, 100, 'Command Center', 1], [null, null, 'Terran Infantry Weapons 1', 1], [24, null, 'Reactor', 1]]);
    assert.equal(lost.length, 1);
    assert.equal(readOrder('17 1:08 gas', 'Zerg').steps[0].name, 'Extractor');
    assert.equal(readOrder('Pylon\n'.repeat(500), 'Protoss').steps.length, 80);
    for (const race of ['Terran', 'Zerg', 'Protoss']) for (const n of Object.values(choices(race)).flat()) assert.equal(readOrder(`20 2:00 ${n}`, race).steps[0]?.name, n);
});

test('an opening is judged to the second, and after five minutes a step only counts for being built', () => {
    const { steps } = readOrder('14 0:18 Supply Depot\n16 0:41 Barracks\n20 1:40 CC\n23 2:10 Factory\n30 3:00 Barracks x2\n40 4:00 Armory\n70 6:00 Engineering Bay\n80 7:00 Fusion Core', 'Terran');
    const made = [[20, 'Supply Depot'], [45, 'Barracks'], [150, 'Command Center'], [185, 'Factory'], [190, 'Barracks'], [240, 'Barracks'], [470, 'Engineering Bay']].map(([t, name]) => ({ t, name })), q = alongside(steps, made, 600);
    assert.deepEqual(q.rows.map(r => r.state), ['ok', 'ok', 'late', 'behind', 'ok', 'missed', 'done', 'open']);
    assert.deepEqual([q.ok, q.judged, q.slip.name, q.slip.late], [3, 6, 'Command Center', 50]);
    assert.equal(alongside(steps, made, 200).rows[5].state, 'over');
});

test('an opening saved from a game, held against that game, is on time all the way', () => {
    for (const g of games) { const r = review(g, me(g)); for (const p of g.players.filter(q => ! q.observe)) {
        const steps = taken(r.made[p.id], () => 12), q = alongside(readOrder(write(steps), r.races[p.id]).steps, r.made[p.id], g.seconds);
        assert.ok(steps.length > 5); assert.equal(q.ok, q.judged, `${p.id}: ${q.ok} of ${q.judged}`);
    } }
});

test('in the desktop app a replay is asked for by its number, and the list is sent only when it changed', async () => {
    const { default: host } = await import('../../resources/js/sc2/host.js'), sent = [], said = []; let hear;
    globalThis.window = {}; assert.equal(host(() => {}), null);   // in a browser there is no app to talk to
    globalThis.window = { chrome: { webview: { postMessage: m => sent.push(m), addEventListener: (_, f) => { hear = data => f({ data }); } } } };
    const app = host(m => said.push(m.type)), { file, toon } = app.replay({ id: 7, name: 'a.SC2Replay', size: 3, at: 5, toon: '' });
    const bytes = file.arrayBuffer(), gone = app.replay({ id: 8, name: 'b' }).file.arrayBuffer();
    hear({ type: 'sc2-file', id: 8, data: null }); hear({ type: 'sc2-file', id: 7, data: btoa('\x01\x02\xff') }); hear({ type: 'sc2-show' });
    assert.deepEqual([...new Uint8Array(await bytes)], [1, 2, 255]); assert.equal((await gone).byteLength, 0); assert.equal(toon, null);
    app.list({ a: 1 }); app.list({ a: 1 }); app.list({ a: 2 });
    assert.deepEqual(said, ['sc2-show']); assert.deepEqual(sent.map(m => m.type), ['sc2-file', 'sc2-file', 'sc2-list', 'sc2-list']);
    delete globalThis.window;
});
