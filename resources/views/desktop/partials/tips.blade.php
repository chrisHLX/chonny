{{-- One tip for everything drawn: a hit, a span, a kit icon (`data-tip`), and what an ability does (`data-sp`, its
     text in window.mcTips from App\Support\CardTips). A tap reaches it as a hover does; a tap elsewhere closes it. --}}
<script>
    (function () {
        function tip(e) {
            var el = e.target.closest ? e.target.closest('[data-tip],[data-sp]') : null, box = document.getElementById('dt-tip');
            if (!el) { if (box) { box.style.display = 'none'; } return; }
            if (!box) { box = document.createElement('div'); box.id = 'dt-tip'; box.setAttribute('role', 'tooltip'); document.body.appendChild(box); }
            var name = el.getAttribute('data-sp'), said = el.getAttribute('data-tip'), t = name && window.mcTips ? window.mcTips[name] : null;
            box.textContent = '';
            function line(cls, text) { var d = document.createElement('div'); d.className = cls; d.textContent = text; box.appendChild(d); }
            line(t ? 'n' : 'p', said || name);
            if (t && t[0]) { line('d', t[0]); }
            if (t && t[1]) { line('f', t[1]); }
            box.style.display = 'block';
            var r = el.getBoundingClientRect(), w = box.offsetWidth, h = box.offsetHeight, up = r.top - h - 8, down = r.bottom + 8;
            box.style.left = Math.max(6, Math.min(window.innerWidth - w - 6, r.left + r.width / 2 - w / 2)) + 'px';
            box.style.top = (up >= 4 ? up : down + h <= window.innerHeight - 4 ? down : Math.max(4, window.innerHeight - h - 4)) + 'px';
        }
        document.addEventListener('mouseover', tip);
        document.addEventListener('click', tip);
        document.addEventListener('scroll', function () { var b = document.getElementById('dt-tip'); if (b) { b.style.display = 'none'; } }, true);
    })();
</script>
