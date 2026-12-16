{{-- The Map tab (2026-12-16): where everyone stood over the round, on the arena's floor rebuilt from
     the archive (GameCardService::mapModel, wow:arena-layouts). Positions are a point a second, so a
     dot glides between them; a gap over 2.5s is shown as a faded dot where they were last seen, never
     guessed across. Pillars are the holes nobody ever stood in. $map is null for rounds measured
     before positions were kept. --}}
@if (empty($map))
    <div class="card muted small">No positions for this round: they are kept for games measured from 16 Dec 2026.</div>
@else
<div class="card mc-map" data-map='@json($map)'>
    <div class="kicker">@include('desktop.partials.icon', ['n' => 'map']){{ $map['arena'] ?? 'Arena' }} <span style="text-transform:none;letter-spacing:0;font-weight:400">&middot; where everyone stood</span></div>
    <canvas style="width:100%;display:block;margin:0 auto;border-radius:8px;background:#101114"></canvas>
    <div style="display:flex;align-items:center;gap:10px;margin-top:10px">
        <button type="button" class="mc-play chip" style="background:#262626;color:#fff;border:0;cursor:pointer">Play</button>
        <select class="mc-speed small" style="background:#262626;color:#ddd;border:0;border-radius:6px;padding:2px 4px">
            <option value="1">1x</option><option value="2">2x</option><option value="4" selected>4x</option><option value="8">8x</option>
        </select>
        <div style="flex:1;position:relative">
            <div class="mc-bar" style="position:relative;height:8px;border-radius:4px;background:#222;margin-bottom:4px"></div>
            <input type="range" class="mc-t" min="0" max="{{ $map['end'] }}" step="0.1" value="0" style="width:100%">
        </div>
        <span class="mc-clock small muted" style="min-width:42px;text-align:right">0:00</span>
    </div>
    <div class="small subtle" style="margin-top:6px">
        Your team ringed <span style="color:#7fd1ff">blue</span>, theirs <span style="color:#ff6b6b">red</span>; the bar shows
        <span style="color:#7fd1ff">your goes</span> and <span style="color:#ff6b6b">theirs</span>, and a white mark for each death.
        Floor from {{ $map['layout'] ? 'every archived game here' : 'this game alone (this arena isn\'t mapped yet)' }}.
    </div>
</div>
@endif

@once
<script>
(function () {
    function clock(t) { var s = Math.max(0, Math.floor(t)); return Math.floor(s / 60) + ':' + ('0' + (s % 60)).slice(-2); }

    function setup(el) {
        if (el.dataset.ready) { return; }
        el.dataset.ready = '1';
        var m = JSON.parse(el.dataset.map), cv = el.querySelector('canvas'), ctx = cv.getContext('2d');
        var slider = el.querySelector('.mc-t'), play = el.querySelector('.mc-play'), speed = el.querySelector('.mc-speed');
        var clockEl = el.querySelector('.mc-clock'), bar = el.querySelector('.mc-bar');
        var L = m.layout, floor = null, xMax, yMax, cell, nx, ny;

        if (L) {
            cell = L.cell; xMax = L.xMax; yMax = L.yMax; nx = L.nx; ny = L.ny;
            floor = document.createElement('canvas'); floor.width = ny; floor.height = nx;
            var fc = floor.getContext('2d'); fc.fillStyle = '#2c313c';
            L.rows.forEach(function (row, r) {
                var c = 0, on = false;
                row.split(',').forEach(function (n) { n = +n; if (on && n) { fc.fillRect(c, r, n, 1); } c += n; on = !on; });
            });
        } else {
            // No layout: frame the players' own tracks.
            var xs = [], ys = [];
            m.players.forEach(function (p) { p.track.forEach(function (pt) { xs.push(pt[1]); ys.push(pt[2]); }); });
            cell = 0.5; xMax = Math.max.apply(null, xs) + 5; yMax = Math.max.apply(null, ys) + 5;
            nx = Math.ceil((xMax - Math.min.apply(null, xs) + 5) / cell); ny = Math.ceil((yMax - Math.min.apply(null, ys) + 5) / cell);
        }

        // The time bar: goes as bands, deaths as ticks.
        // A go can outlast the round (a shuffle round ends at its first death), so it is cut there.
        m.goes.forEach(function (g) {
            var from = Math.max(0, g.from), to = Math.min(m.end, g.to);
            if (from >= m.end) { return; }
            var d = document.createElement('div');
            d.style.cssText = 'position:absolute;top:0;bottom:0;border-radius:3px;opacity:.75;left:' + (100 * from / m.end) + '%;width:' + Math.max(0.6, 100 * (to - from) / m.end) + '%;background:' + (g.side === 'us' ? '#3d8fb8' : '#b84a4a');
            bar.appendChild(d);
        });
        m.deaths.forEach(function (dd) {
            var d = document.createElement('div');
            d.style.cssText = 'position:absolute;top:-3px;bottom:-3px;width:2px;background:#fff;left:' + (100 * Math.min(dd.t, m.end) / m.end) + '%';
            d.title = dd.name + ' died at ' + clock(dd.t);
            bar.appendChild(d);
        });

        function at(track, t) {
            if (!track.length) { return null; }
            for (var i = track.length - 1; i >= 0; i--) {
                if (track[i][0] <= t) {
                    var a = track[i], b = track[i + 1];
                    if (b && b[0] - a[0] <= 2.5) {
                        var k = (t - a[0]) / (b[0] - a[0]);
                        return { x: a[1] + (b[1] - a[1]) * k, y: a[2] + (b[2] - a[2]) * k, stale: false };
                    }
                    return { x: a[1], y: a[2], stale: t - a[0] > 2.5 };
                }
            }
            return { x: track[0][1], y: track[0][2], stale: true };
        }

        function draw() {
            // As wide as the card, but never so tall the controls fall off the screen (the floor is
            // about square, so a full-width map on a wide window was taller than the window).
            var room = el.clientWidth - 2 * (parseFloat(getComputedStyle(el).paddingLeft) || 0);
            var w = Math.floor(Math.min(room, Math.max(260, (window.innerHeight - 190) * ny / nx)));
            if (!w || room <= 0) { return; }
            if (cv.style.width !== w + 'px') { cv.style.width = w + 'px'; }
            var s = w / ny, h = Math.round(nx * s), dpr = window.devicePixelRatio || 1;
            if (cv.width !== Math.round(w * dpr) || cv.height !== Math.round(h * dpr)) {
                cv.width = Math.round(w * dpr); cv.height = Math.round(h * dpr); cv.style.height = h + 'px';
            }
            ctx.setTransform(dpr, 0, 0, dpr, 0, 0);
            ctx.clearRect(0, 0, w, h);
            if (floor) { ctx.imageSmoothingEnabled = false; ctx.drawImage(floor, 0, 0, w, h); }
            var px = function (x, y) { return [(yMax - y) / cell * s, (xMax - x) / cell * s]; };
            var t = +slider.value;
            clockEl.textContent = clock(t);

            m.players.forEach(function (p) {
                var died = m.deaths.filter(function (d) { return d.name === p.name; })[0], dead = died && died.t <= t;
                var ring = p.side === 'us' ? '#7fd1ff' : '#ff6b6b';
                // The last five seconds as a fading trail.
                ctx.lineWidth = 2;
                for (var k = 0; k < p.track.length - 1; k++) {
                    var a = p.track[k], b = p.track[k + 1];
                    if (b[0] > t || b[0] < t - 5 || b[0] - a[0] > 2.5) { continue; }
                    var pa = px(a[1], a[2]), pb = px(b[1], b[2]);
                    ctx.strokeStyle = p.color; ctx.globalAlpha = 0.15 + 0.6 * (1 - (t - b[0]) / 5);
                    ctx.beginPath(); ctx.moveTo(pa[0], pa[1]); ctx.lineTo(pb[0], pb[1]); ctx.stroke();
                }
                ctx.globalAlpha = 1;
                var pos = at(p.track, dead ? died.t : t);
                if (!pos) { return; }
                var q = px(pos.x, pos.y), r = p.you ? 7 : 5.5;
                if (dead) {
                    ctx.strokeStyle = '#999'; ctx.lineWidth = 2.5;
                    ctx.beginPath(); ctx.moveTo(q[0] - 5, q[1] - 5); ctx.lineTo(q[0] + 5, q[1] + 5); ctx.moveTo(q[0] + 5, q[1] - 5); ctx.lineTo(q[0] - 5, q[1] + 5); ctx.stroke();
                } else {
                    ctx.globalAlpha = pos.stale ? 0.35 : 1;
                    ctx.fillStyle = p.color; ctx.beginPath(); ctx.arc(q[0], q[1], r, 0, 6.283); ctx.fill();
                    ctx.lineWidth = 2; ctx.strokeStyle = ring; ctx.stroke();
                    if (p.healer) { ctx.fillStyle = '#fff'; ctx.fillRect(q[0] - 1, q[1] - 3.5, 2, 7); ctx.fillRect(q[0] - 3.5, q[1] - 1, 7, 2); }
                }
                ctx.globalAlpha = dead ? 0.6 : (pos.stale ? 0.4 : 0.95);
                ctx.fillStyle = '#e6e6e6'; ctx.font = (p.you ? '600 ' : '') + '11px Segoe UI, Arial, sans-serif';
                ctx.fillText(p.you ? 'You' : p.name, q[0] + r + 3, q[1] + 4);
                ctx.globalAlpha = 1;
            });
        }

        var playing = false, last = 0;
        function frame(ts) {
            if (!playing) { return; }
            if (last) {
                var v = +slider.value + (ts - last) / 1000 * (+speed.value);
                if (v >= m.end) { v = m.end; playing = false; play.textContent = 'Play'; }
                slider.value = v;
            }
            last = ts; draw();
            if (playing) { requestAnimationFrame(frame); }
        }
        play.addEventListener('click', function () {
            playing = !playing; play.textContent = playing ? 'Pause' : 'Play'; last = 0;
            if (playing && +slider.value >= m.end) { slider.value = 0; }
            if (playing) { requestAnimationFrame(frame); }
        });
        slider.addEventListener('input', draw);
        if (window.ResizeObserver) { new ResizeObserver(draw).observe(el); }
        window.addEventListener('resize', draw);
        draw();
    }

    function setupAll() { Array.prototype.forEach.call(document.querySelectorAll('.mc-map'), setup); }
    if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', setupAll); } else { setupAll(); }
})();
</script>
@endonce
