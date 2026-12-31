/**
 * The desktop app's side of /sc2/app (tools/desktop-app/Replays.cs, docs/app-games.md). The app has the replay folder, the
 * menu and the list on the left; this page has everything else. The app hands over one replay at a time, asked for by a
 * number it gave out, and the page tells it what to list. Nothing goes to the website.
 */
export default function host(says) {
    const web = window.chrome?.webview, waiting = new Map(); let last = '';
    if (! web) return null;
    web.addEventListener('message', ({ data: m }) => {
        if (m?.type !== 'sc2-file') return says(m ?? {});
        waiting.get(m.id)?.(m.data ? Uint8Array.from(atob(m.data), c => c.charCodeAt(0)).buffer : new ArrayBuffer(0));
        waiting.delete(m.id);
    });
    return {
        ready: () => web.postMessage({ type: 'sc2-ready' }),
        /** A replay as page.js knows one from a folder: read only when it is wanted. */
        replay: ({ id, name, size, at, toon }) => ({ toon: toon || null, file: { name, size, lastModified: at, arrayBuffer: () => new Promise(yes => { waiting.set(id, yes); web.postMessage({ type: 'sc2-file', id }); }) } }),
        /** What the app lists and which row is open; sent only when it changed. */
        list(what) { const now = JSON.stringify(what); if (now !== last) { last = now; web.postMessage({ type: 'sc2-list', ...what }); } },
    };
}
