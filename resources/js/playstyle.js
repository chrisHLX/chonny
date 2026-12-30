/**
 * "How do you play?" (/sc2/diagnostic, /lol/diagnostic; views in livewire/quizzes). Everything here runs in
 * the visitor's browser: the site is asked once, when the last question is answered. A map, a slider and a
 * list are three ways to pick the same four options, so the scoring never changes with them.
 */
const still = () => window.matchMedia('(prefers-reduced-motion: reduce)').matches;

export default function (Alpine) {
    Alpine.data('playstyleQuiz', ({ questions, contact, seconds }) => ({
        all: questions, role: null, i: 0, picked: [], order: [], chosen: null, slide: 1.5, dragging: null,
        clock: 'off', sending: false, failed: false, own: false, text: '', problem: '',

        get list() { return this.role ? this.all[this.role] : []; },
        get q() { return this.list[this.i]; },
        get kind() { return this.q?.play?.type ?? 'list'; },
        get written() { return this.picked.filter((p, n) => typeof p === 'string' && n !== this.i).length; },
        get last() { return this.i + 1 === this.list.length; },
        get token() {
            if (this.dragging) return this.dragging;
            return (this.chosen === null ? this.q.play.from : this.q.play.spots[this.chosen]).slice(0, 2);
        },

        start(role) { this.role = role; this.picked = []; this.show(0); this.$wire.begin(role); },
        show(i) {
            this.i = i;
            this.order = [0, 1, 2, 3].map(n => [Math.random(), n]).sort((a, b) => a[0] - b[0]).map(p => p[1]);
            const was = this.picked[i];
            this.own = typeof was === 'string';
            this.text = this.own ? was : '';
            this.chosen = typeof was === 'number' ? was : null;
            this.slide = this.kind === 'slider' && this.chosen !== null ? this.q.play.order.indexOf(this.chosen) : 1.5;
            this.problem = '';
            this.dragging = null;
            clearTimeout(this.timer);
            this.clock = this.q.play?.type === 'clock' && was === undefined && ! still() ? 'on' : 'off';
            if (this.clock === 'on') this.timer = setTimeout(() => { this.clock = 'out'; }, seconds * 1000);
        },

        // The map: tap a spot, or drag the marker and it settles on the nearest one.
        grab(e) { if (this.sending) return; e.currentTarget.setPointerCapture(e.pointerId); this.drag(e, true); },
        drag(e, begin = false) {
            if (! begin && ! this.dragging) return;
            const box = e.currentTarget.getBoundingClientRect();
            const at = v => Math.min(96, Math.max(4, v * 100));
            this.dragging = [at((e.clientX - box.left) / box.width), at((e.clientY - box.top) / box.height)];
        },
        drop() {
            if (! this.dragging) return;
            const far = this.q.play.spots.map(([x, y]) => Math.hypot(x - this.dragging[0], y - this.dragging[1]));
            this.choose(far.indexOf(Math.min(...far)));
            this.dragging = null;
        },
        choose(n) { this.chosen = n; this.own = false; },
        slid(snap) { const at = Math.round(this.slide); this.choose(this.q.play.order[at]); if (snap) this.slide = at; },

        openOwn() { this.own = true; clearTimeout(this.timer); this.clock = 'off'; this.$nextTick(() => document.getElementById('own-words')?.focus()); },
        write() {
            const text = this.text.trim();
            if (text.length < 3) { this.problem = 'Write a few words first.'; return; }
            if (contact.test(text)) { this.problem = 'Leave out links, emails and phone numbers.'; return; }
            this.pick(text);
        },
        pick(n) {
            if (this.sending || this.moving) return;
            clearTimeout(this.timer);
            this.picked[this.i] = n;
            if (this.last) { this.send(); return; }
            this.moving = true;   // a double tap must not answer the next question too
            setTimeout(() => { this.moving = false; this.show(this.i + 1); }, 160);
        },
        send() {
            this.sending = true;
            this.failed = false;
            this.$wire.finish(this.role, this.picked)
                .then(ok => { this.failed = ok === false; }).catch(() => { this.failed = true; }).finally(() => { this.sending = false; });
        },
        back() { if (this.moving) return; clearTimeout(this.timer); if (this.i > 0) this.show(this.i - 1); else this.role = null; },
        destroy() { clearTimeout(this.timer); },
    }));

    // The result: the dot walks through the answers to where it ended up.
    Alpine.data('playstyleResult', ({ path, fresh, card }) => ({
        path, step: path.length - 1, hidden: false, playing: false, saving: false,

        init() { if (fresh && ! still()) { this.hidden = true; this.replay(); } },
        destroy() { clearInterval(this.timer); },
        get at() { return this.path[this.step]; },
        get trail() { return this.path.slice(0, this.step + 1).map(p => `${p.x},${p.y}`).join(' '); },
        replay() {
            clearInterval(this.timer);
            this.step = 0;
            this.playing = true;
            this.timer = setInterval(() => { this.step < this.path.length - 1 ? this.step++ : this.finish(); }, 520);
        },
        finish() { clearInterval(this.timer); this.step = this.path.length - 1; this.playing = false; this.hidden = false; },

        async share() {
            this.saving = true;
            try {
                const { default: draw } = await import('./playstyle-card');
                const file = new File([await draw({ ...card, path: this.path })], 'how-i-play.png', { type: 'image/png' });
                if (navigator.canShare?.({ files: [file] }) && window.matchMedia('(pointer: coarse)').matches) {
                    await navigator.share({ files: [file] });
                } else {
                    const a = Object.assign(document.createElement('a'), { href: URL.createObjectURL(file), download: file.name });
                    a.click();
                    setTimeout(() => URL.revokeObjectURL(a.href), 5000);
                }
            } catch (e) {
                if (e.name !== 'AbortError') console.warn('The picture could not be made', e);   // AbortError: they closed the share sheet
            } finally {
                this.saving = false;
            }
        },
    }));
}
