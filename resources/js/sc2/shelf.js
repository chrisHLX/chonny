/**
 * Where a player's replays are kept: in their own browser (IndexedDB), never sent to us. The files themselves
 * are stored, not our reading of them, so a better review reaches old games without asking for them again.
 */
const KEEP = 60;

let opening;
const open = () => opening ??= new Promise((yes, no) => {
    const r = indexedDB.open('mc-sc2', 1);
    r.onupgradeneeded = () => { r.result.createObjectStore('games', { keyPath: 'key' }); r.result.createObjectStore('kept'); };
    r.onsuccess = () => yes(r.result);
    r.onerror = () => no(r.error);
});
const run = async (store, mode, f) => {
    const db = await open();
    return new Promise((yes, no) => { const tx = db.transaction(store, mode), q = f(tx.objectStore(store)); tx.oncomplete = () => yes(q?.result); tx.onerror = tx.onabort = () => no(tx.error); });
};

export const games = () => run('games', 'readonly', s => s.getAll()).catch(() => []);
export const put = game => run('games', 'readwrite', s => s.put(game)).catch(() => {});   // a private window may refuse: the review still shows
export const drop = key => run('games', 'readwrite', s => s.delete(key)).catch(() => {});
export const recall = name => run('kept', 'readonly', s => s.get(name)).catch(() => undefined);
export const remember = (name, value) => run('kept', 'readwrite', s => s.put(value, name)).catch(() => {});
/** The games and whose they are. Builds a player wrote stay: they delete those one at a time. */
export const forget = async () => { await run('games', 'readwrite', s => s.clear()).catch(() => {}); await run('kept', 'readwrite', s => { s.delete('toons'); s.delete('folder'); }).catch(() => {}); };
export { KEEP };

/** Every replay under a folder the player picked, newest first, with the account whose folder it sits in. */
export async function* folder(handle, toon = null, deep = 0) {
    for await (const h of handle.values()) {
        if (h.kind === 'file' && /\.SC2Replay$/i.test(h.name)) yield { file: await h.getFile(), toon };
        else if (h.kind === 'directory' && deep < 6) yield* folder(h, /^\d-S2-\d-\d+$/.test(h.name) ? h.name : toon, deep + 1);
    }
}
