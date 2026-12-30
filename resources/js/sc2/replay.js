import bunzip2 from './bz2.js';

/**
 * Reads a .SC2Replay in the browser: the archive it comes in (Blizzard's MPQ), then its details and tracker
 * events. Those two say what each value is as they go, so unlike a player's clicks and camera they read the
 * same on every patch, with no table to keep up to date per version. Layout from Blizzard's s2protocol
 * (MIT) and mpyq. A replay is a stranger's file: every length is checked, and a bad one throws.
 */
const LOOPS = 22.4;   // game loops a second at Faster, the ladder's speed

/* ---- the archive ---- */
const crypt = (() => {
    const t = new Uint32Array(0x500); let seed = 0x100001;
    const next = () => (seed = (seed * 125 + 3) % 0x2AAAAB) & 0xFFFF;
    for (let i = 0; i < 256; i++) for (let j = 0, k = i; j < 5; j++, k += 256) { const a = next(); t[k] = (a << 16 | next()) >>> 0; }
    return t;
})();
const hash = (s, type) => {
    let a = 0x7FED7FED, b = 0xEEEEEEEE;
    for (const ch of s.toUpperCase()) { const c = ch.charCodeAt(0); a = (crypt[(type << 8) + c] ^ (a + b)) >>> 0; b = (c + a + b + (b << 5) + 3) >>> 0; }
    return a;
};
const decrypt = (words, key) => {
    let a = key, b = 0xEEEEEEEE;
    return words.map(w => {
        b = (b + crypt[0x400 + (a & 255)]) >>> 0;
        const v = (w ^ (a + b)) >>> 0;
        a = (((~a << 21) + 0x11111111) | (a >>> 11)) >>> 0;
        b = (v + b + (b << 5) + 3) >>> 0;
        return v;
    });
};

async function inflate(data) {
    const out = new Response(new Blob([data]).stream().pipeThrough(new DecompressionStream('deflate')));
    return new Uint8Array(await out.arrayBuffer());
}
const unpack = data => {
    if (data[0] === 16) return bunzip2(data.subarray(1));
    if (data[0] === 2) return inflate(data.subarray(1));
    if (data[0] === 0) return data;
    throw new Error('packed in a way we do not read');
};

function archive(buffer) {
    const v = new DataView(buffer), u32 = o => v.getUint32(o, true);
    if (u32(0) !== 0x1B51504D) throw new Error('not a replay');
    const base = u32(8), header = new Uint8Array(buffer, 16, u32(12));
    if (u32(base) !== 0x1A51504D) throw new Error('not a replay');
    const sector = 512 << v.getUint16(base + 14, true);
    const table = (name, offset, entries) => {
        if (entries > 4096) throw new Error('bad table');
        return decrypt(Array.from({ length: entries * 4 }, (_, i) => u32(base + offset + i * 4)), hash(`(${name} table)`, 3));
    };
    const hashes = table('hash', u32(base + 16), u32(base + 24)), blocks = table('block', u32(base + 20), u32(base + 28));

    return {
        header,
        async file(name) {
            const a = hash(name, 1), b = hash(name, 2);
            let i = 0;
            while (i < hashes.length && ! (hashes[i] === a && hashes[i + 1] === b)) i += 4;
            if (i >= hashes.length) return null;
            const at = hashes[i + 3] * 4, [offset, packed, size, flags] = blocks.slice(at, at + 4);
            if (! (flags & 0x80000000) || ! packed) return null;
            if (flags & 0x10000 || size > 64 << 20) throw new Error('packed in a way we do not read');
            const data = new Uint8Array(buffer, base + offset, packed);
            if (flags & 0x1000000) return flags & 0x200 && size > packed ? unpack(data) : data;
            const out = new Uint8Array(size), d = new DataView(buffer, base + offset, packed);
            for (let n = 0, s = 0; n < size; s++) {
                const part = data.subarray(d.getUint32(s * 4, true), d.getUint32(s * 4 + 4, true));
                const got = flags & 0x200 && size - n > part.length && part.length < sector ? await unpack(part) : part;
                if (! got.length) throw new Error('bad sector');
                out.set(got.subarray(0, size - n), n); n += got.length;
            }
            return out;
        },
    };
}

/* ---- the values: each starts with a byte saying what kind it is ---- */
class Reader {
    constructor(data) { this.d = data; this.i = 0; }
    get done() { return this.i >= this.d.length; }
    byte() { if (this.i >= this.d.length) throw new Error('ran out'); return this.d[this.i++]; }
    int() {
        let b = this.byte(), v = (b >> 1) & 63, place = 64; const minus = b & 1;
        while (b & 128) { b = this.byte(); v += (b & 127) * place; place *= 128; }
        return minus ? -v : v;
    }
    take(n) { if (n < 0 || this.i + n > this.d.length) throw new Error('ran out'); return this.d.subarray(this.i, this.i += n); }
    value(deep = 0) {
        if (deep > 24) throw new Error('too deep');
        const kind = this.byte();
        switch (kind) {
            case 0: { const n = this.int(), a = []; if (n > this.d.length) throw new Error('bad list'); for (let i = 0; i < n; i++) a.push(this.value(deep + 1)); return a; }
            case 1: return this.take((this.int() + 7) >> 3);
            case 2: return this.take(this.int());
            case 3: this.int(); return this.value(deep + 1);
            case 4: return this.byte() ? this.value(deep + 1) : null;
            case 5: { const n = this.int(), s = {}; for (let i = 0; i < n; i++) { const tag = this.int(); s[tag] = this.value(deep + 1); } return s; }
            case 6: return this.byte();
            case 7: return this.take(4);
            case 8: return this.take(8);
            case 9: return this.int();
            default: throw new Error('unknown value');
        }
    }
}
const words = new TextDecoder();
const text = b => (typeof b === 'string' ? b : b ? words.decode(b) : '');   // already text in the example games

/** @returns the game as plain data: who played, and every tracker event with its time in seconds. */
export default async function readReplay(buffer) {
    const mpq = archive(buffer), head = new Reader(mpq.header).value();
    const [details, tracker] = await Promise.all([mpq.file('replay.details'), mpq.file('replay.tracker.events')]);
    if (! details || ! tracker) throw new Error('too old');   // tracker events began in patch 2.0.8
    const d = new Reader(details).value();

    const events = [], r = new Reader(tracker); let loop = 0;
    while (! r.done) {
        loop += r.value();
        const id = r.int9(), e = r.value();
        events.push({ id, t: loop / LOOPS, e });
    }
    const slots = {};
    for (const { id, e } of events) if (id === 9 && e[3] !== null && e[3] !== undefined) slots[e[3]] = e[0];

    return {
        version: `${head[1][1]}.${head[1][2]}.${head[1][3]}`, build: head[1][4], seconds: head[3] / LOOPS,
        map: text(d[1]), at: Number(d[5]) / 1e7 - 11644473600, speed: d[12],
        players: (d[0] ?? []).map((p, i) => ({
            id: slots[p[9]] ?? i + 1, name: text(p[0]).replace(/&lt;/g, '<').replace(/&gt;/g, '>').replace(/<sp\/>/g, ' '),
            toon: `${p[1][0]}-S2-${p[1][2]}-${p[1][4]}`, race: text(p[2]), control: p[4], team: p[5], observe: p[7], result: p[8],
        })),
        events,
    };
}
Reader.prototype.int9 = function () { if (this.byte() !== 9) throw new Error('bad event'); return this.int(); };
export { text };
