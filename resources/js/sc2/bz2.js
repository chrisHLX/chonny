/** Unpacks bzip2, which StarCraft II replays use and browsers have nothing built in for. */
export default function bunzip2(src, limit = 64 << 20) {
    let at = 0, bit = 0;
    const bits = n => {
        let v = 0;
        while (n > 0) {
            if (at >= src.length) throw new Error('bz2: ran out');
            const take = Math.min(n, 8 - bit);
            v = v * 2 ** take + ((src[at] >> (8 - bit - take)) & ((1 << take) - 1));
            bit += take; n -= take;
            if (bit === 8) { bit = 0; at++; }
        }
        return v;
    };
    if (bits(24) !== 0x425A68) throw new Error('bz2: not bz2');
    const size = (bits(8) - 48) * 100000;
    if (size < 100000 || size > 900000) throw new Error('bz2: bad size');
    let out = new Uint8Array(size), n = 0;
    const put = b => {
        if (n === out.length) {
            if (n >= limit) throw new Error('bz2: too big');
            const more = new Uint8Array(out.length * 2); more.set(out); out = more;
        }
        out[n++] = b;
    };
    const tt = new Uint32Array(size);

    for (;;) {
        const magic = bits(48);
        if (magic === 0x177245385090) break;
        if (magic !== 0x314159265359) throw new Error('bz2: bad block');
        bits(32);
        if (bits(1)) throw new Error('bz2: randomised');
        const start = bits(24);
        const groups = bits(16), symbols = [];
        for (let i = 0; i < 16; i++) if (groups & (0x8000 >> i)) { const m = bits(16); for (let j = 0; j < 16; j++) if (m & (0x8000 >> j)) symbols.push(i * 16 + j); }
        const alpha = symbols.length + 2, tables = bits(3), selectors = bits(15);
        if (tables < 2 || tables > 6 || ! selectors || ! symbols.length) throw new Error('bz2: bad tables');
        const mtf = Array.from({ length: tables }, (_, i) => i), select = new Uint8Array(selectors);
        for (let i = 0; i < selectors; i++) {
            let j = 0;
            while (bits(1)) if (++j >= tables) throw new Error('bz2: bad selector');
            const v = mtf.splice(j, 1)[0]; mtf.unshift(v); select[i] = v;
        }
        const huff = [];
        for (let t = 0; t < tables; t++) {
            const lens = []; let len = bits(5);
            for (let i = 0; i < alpha; i++) { while (bits(1)) len += bits(1) ? -1 : 1; if (len < 1 || len > 20) throw new Error('bz2: bad code'); lens.push(len); }
            const perm = [], limitOf = new Int32Array(22).fill(-1), base = new Int32Array(22);
            let code = 0, seen = 0;
            for (let l = 1; l <= 20; l++) {
                base[l] = seen - code;
                for (let i = 0; i < alpha; i++) if (lens[i] === l) { perm.push(i); seen++; code++; }
                limitOf[l] = code - 1;
                code <<= 1;
            }
            huff.push({ perm, limitOf, base });
        }
        const list = symbols.slice(); let count = 0, run = 0, place = 1, group = -1, left = 0, h;
        const counts = new Uint32Array(256);
        for (;;) {
            if (! left) { left = 50; if (++group >= selectors) throw new Error('bz2: ran past'); h = huff[select[group]]; }
            left--;
            let l = 1, code = bits(1);
            while (code > h.limitOf[l]) { if (++l > 20) throw new Error('bz2: bad symbol'); code = code * 2 + bits(1); }
            const s = h.perm[code + h.base[l]];
            if (s < 2) { run += place << s; place <<= 1; if (run > size) throw new Error('bz2: bad run'); continue; }
            if (run) {
                if (count + run > size) throw new Error('bz2: overfull');
                const b = list[0]; counts[b] += run;
                while (run--) tt[count++] = b;
                run = 0;
            }
            place = 1;
            if (s === alpha - 1) break;
            const b = list.splice(s - 1, 1)[0]; list.unshift(b);
            if (count >= size) throw new Error('bz2: overfull');
            counts[b]++; tt[count++] = b;
        }
        if (start >= count) throw new Error('bz2: bad start');
        let sum = 0; const first = new Uint32Array(256);
        for (let i = 0; i < 256; i++) { first[i] = sum; sum += counts[i]; }
        for (let i = 0; i < count; i++) tt[first[tt[i] & 255]++] |= i << 8;
        let pos = tt[start] >>> 8, last = -1, same = 0;
        for (let i = 0; i < count; i++) {
            const e = tt[pos], b = e & 255; pos = e >>> 8;
            if (same === 4) { for (let r = b; r > 0; r--) put(last); same = 0; last = -1; continue; }
            same = b === last ? same + 1 : 1; last = b; put(b);
        }
    }
    return out.subarray(0, n);
}
