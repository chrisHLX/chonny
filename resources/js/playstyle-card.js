/** The picture of a "How do you play?" result, drawn on the visitor's own device. Loaded only when asked for. */
const W = 1080, H = 1350;

export default async function draw({ game, role, name, line, color, corners, style, ends, address, notice, path }) {
    await document.fonts.ready;
    const c = Object.assign(document.createElement('canvas'), { width: W, height: H });
    const g = c.getContext('2d');
    const font = (size, weight = 500) => { g.font = `${weight} ${size}px "Inter Variable", Inter, system-ui, sans-serif`; };
    const text = (t, x, y, fill, align = 'left') => { g.fillStyle = fill; g.textAlign = align; g.fillText(t, x, y); };
    const wrap = (t, x, y, width, step, fill) => {
        let row = '';
        for (const word of t.split(' ')) {
            if (row && g.measureText(`${row} ${word}`).width > width) { text(row, x, y, fill); y += step; row = word; } else row = row ? `${row} ${word}` : word;
        }
        text(row, x, y, fill);
    };
    const block = (x, y, w, h, fill) => { g.fillStyle = fill; g.beginPath(); g.roundRect(x, y, w, h, 24); g.fill(); };

    g.fillStyle = '#121212';
    g.fillRect(0, 0, W, H);
    const wash = g.createLinearGradient(0, 0, W * 0.7, H * 0.6);
    wash.addColorStop(0, `${color}55`);
    wash.addColorStop(1, `${color}00`);
    g.fillStyle = wash;
    g.fillRect(0, 0, W, H);

    font(34, 600); text(`${game} · ${role}`, 80, 120, color);
    let size = 108;
    do { font(size, 800); size -= 4; } while (g.measureText(name).width > W - 160);
    text(name, 76, 236, '#fff');
    font(36); wrap(line, 80, 306, W - 160, 50, '#b3b3b3');

    const X = 140, Y = 470, w = 800, h = 600, gap = 10;
    corners.forEach(([key, label], n) => {
        const right = n % 2, low = n > 1;
        block(X + right * (w + gap) / 2, Y + low * (h + gap) / 2, (w - gap) / 2, (h - gap) / 2, key === style ? `${color}40` : '#1f1f1f');
        font(28, key === style ? 700 : 500);
        text(label, right ? X + w - 28 : X + 28, low ? Y + h - 30 : Y + 52, key === style ? '#fff' : '#8a8a8a', right ? 'right' : 'left');
    });
    font(26);
    text(ends.plan[0], W / 2, Y - 22, '#b3b3b3', 'center');
    text(ends.plan[1], W / 2, Y + h + 44, '#b3b3b3', 'center');
    text(`← ${ends.tempo[0]}`, X, Y + h + 44, '#b3b3b3');
    text(`${ends.tempo[1]} →`, X + w, Y + h + 44, '#b3b3b3', 'right');

    const at = p => [X + p.x / 100 * w, Y + p.y / 100 * h];
    g.strokeStyle = `${color}99`; g.lineWidth = 5; g.lineJoin = 'round'; g.beginPath();
    path.forEach((p, n) => g[n ? 'lineTo' : 'moveTo'](...at(p)));
    g.stroke();
    g.beginPath(); g.arc(...at(path[path.length - 1]), 25, 0, 7); g.fillStyle = color; g.fill();
    g.lineWidth = 10; g.strokeStyle = 'rgba(0,0,0,.5)'; g.stroke();

    font(34, 700); text('How do you play?', 80, 1218, '#fff');
    font(30); text(address, 80, 1264, '#C8952C');
    if (notice) { font(18); text(notice, 80, 1312, '#7a7a7a'); }

    return new Promise((yes, no) => c.toBlob(b => (b ? yes(b) : no(new Error('no picture'))), 'image/png'));
}
