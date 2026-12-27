"""
Timing between presses, found from the games with no list of what goes with what (2026-12-27).

Every press of a button with a cooldown, against every other button pressed within 10 s of it: the
player's own (self), a teammate's (team) or an enemy's (enemy). For each pair it asks two things:
  1. Do players press them together more than chance? (what players coordinate)
  2. Does the gap change what happens next, beyond what the moment already promised?
Nobody names the spells. Results are found in the older games and kept only if they hold in the newer.

  python tools/match-review/timing.py scan [--source=stored|log] [--bracket=3v3] [--cutoff=YYYY-MM-DD] [--min=40]
  python tools/match-review/timing.py show "Spell A" ["Spell B"] [--source=] [--rel=team]

Reads the situation files (E:/MindCollector/research/situations, situations.py). Writes
E:/MindCollector/research/timing/ (names no players).

Method:
- A press is a `cast` of a kit button with a cooldown of 15 s or more. B is the nearest press of a
  button by that unit within 10 s **before A, or with it** (within 0.5 s), put in a gap bin; "not used" =
  B was ready (off cooldown, alive, not locked out) and not pressed within 10 s. A pair where B comes
  well after A is counted from B's side (B, with A before it), so every outcome starts at the press it
  is credited to: a kill between the two presses is never lost from one side of a comparison.
- Outcomes, from the side of the unit that pressed A ("our"): kill = an enemy dies in the next 15 s,
  death = one of ours dies in the next 15 s, won = our team won the round, all from A's press.
- **Against the moment, not raw.** A defensive is pressed when someone is about to die, so its raw death
  rate is high. Each outcome is taken as observed minus expected, where expected is the rate at all
  presses in the same state: bracket, our lowest and their lowest health (under 35, 35-70, 70+), and who
  has more alive. The same idea as the win model's score, in miniature; chat B's model replaces it later.
- Two comparisons. Together vs not used, and tight vs loose (both pressed, only the gap differs).
- Held out: found where z passes 3 before the cutoff (the median date), kept if the same sign holds with
  z of 2 or more after it. Then the same player doing and not doing it, where enough players did both.
"""
import bisect
import collections
import glob
import gzip
import json
import math
import os
import re
import sys
from multiprocessing import Pool

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import mechanics as M  # noqa: E402
import situations as S  # noqa: E402

IN = S.OUT
OUT = 'E:/MindCollector/research/timing'
MIN_CD = 15.0
WINDOW = 10.0
AFTER = 15.0
BINS = [(-10, -5), (-5, -2), (-2, -0.5), (-0.5, 0.5)]   # B's press relative to A's: before it, or with it
NONE = len(BINS)                 # the "ready, not used" slot
NB = NONE + 1
OUTCOMES = ['kill', 'death', 'won']
NS = 2 + 2 * len(OUTCOMES)       # n, chance; then per outcome: sum of residuals, sum of squares
LOCK = {'Stun', 'Silence', 'Disorient', 'Incapacitate'}
SLICES = 4


def bin_of(d):
    for i, (a, b) in enumerate(BINS):
        if a <= d < b:
            return i
    return None


def label(i):
    if i == NONE:
        return 'not used'
    a, b = BINS[i]
    return 'together' if a == -0.5 else f'{a:+g}..{b:+g}s'


# ---------------------------------------------------------------- one round

def prepare(rnd):
    """Presses, deaths, health and lockouts of one round, in lookup form."""
    n = len(rnd['units'])
    team = [u['team'] for u in rnd['units']]
    kit = [{k['spell']: (k['cd'], k.get('charges') or 1) for k in u.get('kit') or []
            if k.get('cd') and k['cd'] >= MIN_CD} for u in rnd['units']]
    presses = [collections.defaultdict(list) for _ in range(n)]
    hp = [([], []) for _ in range(n)]
    death = [None] * n
    lock = [[] for _ in range(n)]
    open_cc = {}
    for e in rnd['events']:
        typ = e[1]
        if typ == 'cast':
            if e[3] in kit[e[2]]:
                presses[e[2]][e[3]].append(e[0])
        elif typ == 'hp':
            hp[e[2]][0].append(e[0])
            hp[e[2]][1].append(e[3])
        elif typ == 'death':
            if death[e[2]] is None:
                death[e[2]] = e[0]
        elif typ == 'cc+' and e[5] in LOCK:
            open_cc.setdefault((e[3], e[4]), e[0])
        elif typ == 'cc-':
            s = open_cc.pop((e[3], e[4]), None)
            if s is not None:
                lock[e[3]].append((s, e[0]))
    for (u, _sp), s in open_cc.items():
        lock[u].append((s, rnd['length']))
    return {'n': n, 'team': team, 'kit': kit, 'presses': presses, 'hp': hp, 'death': death, 'lock': lock,
            'length': max(rnd['length'], 1.0), 'winner': rnd['winner'], 'bracket': rnd['bracket'],
            'player': [u['player'] for u in rnd['units']]}


def hp_at(p, u, t):
    ts, vs = p['hp'][u]
    k = bisect.bisect_right(ts, t) - 1
    return vs[k] if k >= 0 else 100


def state(p, a, t):
    """The moment, coarsely: bracket, our lowest and their lowest health, who has more alive."""
    mine = p['team'][a]
    ours, theirs, alive = 100, 100, 0
    for u in range(p['n']):
        d = p['death'][u]
        if d is not None and d <= t:
            continue
        h = hp_at(p, u, t)
        if p['team'][u] == mine:
            ours = min(ours, h)
            alive += 1
        else:
            theirs = min(theirs, h)
            alive -= 1

    def band(x):
        return 0 if x < 35 else 1 if x < 70 else 2
    return (p['bracket'], band(ours), band(theirs), max(-1, min(1, alive)))


def outcomes(p, a, t):
    """kill, death, won: from the side of unit a, after time t."""
    mine = p['team'][a]
    kill = death = 0
    for u in range(p['n']):
        d = p['death'][u]
        if d is None or d < t or d > t + AFTER:
            continue
        if p['team'][u] == mine:
            death = 1
        else:
            kill = 1
    return kill, death, 1 if p['winner'] == mine else 0


def pairs(p, only=None):
    """Yield (key, slot, chance rate, time to measure from, unit a) for every press A and button B near it."""
    for a in range(p['n']):
        for sa, ta_list in p['presses'][a].items():
            for ta in ta_list:
                for b in range(p['n']):
                    rel = 'self' if b == a else 'team' if p['team'][b] == p['team'][a] else 'enemy'
                    alive_b = p['death'][b] is None or p['death'][b] > ta
                    for sb, (cd, ch) in p['kit'][b].items():
                        if b == a and sb == sa:
                            continue
                        key = (sa, rel, sb)
                        if only is not None and key not in only:
                            continue
                        tb = p['presses'][b].get(sb, [])
                        slot, t_from = None, ta
                        if tb:
                            k = bisect.bisect_left(tb, ta)
                            best = None
                            for j in (k - 1, k):
                                if 0 <= j < len(tb) and (best is None or abs(tb[j] - ta) < abs(best)):
                                    best = tb[j] - ta
                            if best is not None and 0.5 < best <= WINDOW:
                                continue        # B well after A: counted from B's side, as A before B
                            if best is not None and abs(best) <= WINDOW:
                                slot = bin_of(best)
                                t_from = max(ta, ta + best)
                        if slot is None:
                            locked = any(s <= ta < e for s, e in p['lock'][b])
                            if not alive_b or locked or S.cooldown_left(tb, ta, cd, ch) > 0:
                                continue
                            slot = NONE
                        yield key, slot, len(tb) / p['length'], t_from, a


# ---------------------------------------------------------------- passes

def files(source):
    return sorted(glob.glob(f'{IN}/{source}-*.jsonl.gz'))


def rounds_in(path, j, k, bracket):
    with gzip.open(path, 'rt', encoding='utf-8') as fh:
        for i, line in enumerate(fh):
            if i % k != j:
                continue
            rnd = json.loads(line)
            if bracket and rnd['bracket'] != bracket:
                continue
            if rnd['winner'] is None:
                continue
            yield rnd


ONLY, BASE = None, None


def set_globals(only, base):
    global ONLY, BASE
    ONLY, BASE = only, base


def work_count(task):
    """Pass 0: how often each pair occurs, and the outcome rates by state at every press (the baseline)."""
    path, j, k, bracket, _cutoff = task
    c = collections.Counter()
    base = collections.defaultdict(lambda: [0, 0, 0, 0])
    for rnd in rounds_in(path, j, k, bracket):
        p = prepare(rnd)
        for a in range(p['n']):
            for ts in p['presses'][a].values():
                for t in ts:
                    b = base[state(p, a, t)]
                    o = outcomes(p, a, t)
                    b[0] += 1
                    for i in range(3):
                        b[i + 1] += o[i]
        for key, _slot, _e, _t, _a in pairs(p):
            c[key] += 1
    return c, dict(base)


def expected(base, st):
    b = base.get(st)
    if not b or b[0] < 30:                      # thin cell: drop the alive split, then the health bands
        b = [0, 0, 0, 0]
        for s2, v in base.items():
            if s2[0] == st[0] and s2[1] == st[1] and s2[2] == st[2]:
                for i in range(4):
                    b[i] += v[i]
    return [b[i + 1] / b[0] for i in range(3)] if b[0] else [0.0, 0.0, 0.0]


def residuals(p, a, t, cache):
    r = cache.get((a, t))
    if r is None:
        o = outcomes(p, a, t)
        e = expected(BASE, state(p, a, t))
        r = cache[(a, t)] = [o[i] - e[i] for i in range(3)]
    return r


def work(task):
    path, j, k, bracket, cutoff = task
    agg = {}
    for rnd in rounds_in(path, j, k, bracket):
        half = 0 if rnd['date'] < cutoff else 1
        p = prepare(rnd)
        cache = {}
        for key, slot, rate, t_from, a in pairs(p, only=ONLY):
            v = agg.get(key)
            if v is None:
                v = agg[key] = [0.0] * (2 * NB * NS)
            o = (half * NB + slot) * NS
            v[o] += 1
            if slot != NONE:
                lo, hi = BINS[slot]
                v[o + 1] += rate * (hi - lo)
            r = residuals(p, a, t_from, cache)
            for i in range(3):
                v[o + 2 + 2 * i] += r[i]
                v[o + 3 + 2 * i] += r[i] * r[i]
    return agg


def work_players(task):
    """For the kept results: per player of A, the mean residual in each of the two gaps compared."""
    path, j, k, bracket, _cutoff, wanted = task
    keys = {w[0] for w in wanted}
    by_key = collections.defaultdict(list)
    for w in wanted:
        by_key[w[0]].append(w)
    agg = collections.defaultdict(lambda: [0, 0.0, 0, 0.0])
    for rnd in rounds_in(path, j, k, bracket):
        p = prepare(rnd)
        cache = {}
        for key, slot, _r, t_from, a in pairs(p, only=keys):
            for w in by_key[key]:
                _k, sa, sb, metric = w
                if slot not in (sa, sb):
                    continue
                x = agg[(w, p['player'][a])]
                r = residuals(p, a, t_from, cache)[OUTCOMES.index(metric)]
                if slot == sa:
                    x[0] += 1
                    x[1] += r
                else:
                    x[2] += 1
                    x[3] += r
    return dict(agg)


def merge(results):
    total = {}
    for agg in results:
        for key, v in agg.items():
            t = total.get(key)
            if t is None:
                total[key] = list(v)
            else:
                for i, x in enumerate(v):
                    t[i] += x
    return total


# ---------------------------------------------------------------- reading the totals

def cell(v, half, slot):
    out = [0.0] * NS
    for h in ([0, 1] if half is None else [half]):
        o = (h * NB + slot) * NS
        for i in range(NS):
            out[i] += v[o + i]
    return out


def compare(v, half, sa, sb, metric):
    """Mean residual in gap sa minus in gap sb, its z, and the two counts."""
    a, b = cell(v, half, sa), cell(v, half, sb)
    i = 2 + 2 * OUTCOMES.index(metric)
    n1, n2 = a[0], b[0]
    if n1 < 2 or n2 < 2:
        return 0.0, 0.0, n1, n2
    m1, m2 = a[i] / n1, b[i] / n2
    v1, v2 = max(a[i + 1] / n1 - m1 * m1, 0), max(b[i + 1] / n2 - m2 * m2, 0)
    se = math.sqrt(v1 / n1 + v2 / n2)
    return m1 - m2, (m1 - m2) / se if se else 0.0, n1, n2


def scan(opts):
    source = opts.get('source', 'stored')
    bracket = opts.get('bracket') or None
    min_n = int(opts.get('min', 40))
    paths = files(source)
    if not paths:
        sys.exit(f'No {source}-*.jsonl.gz in {IN}: run situations.py export-{source} first.')
    dates = []
    for path in paths:
        with gzip.open(path, 'rt', encoding='utf-8') as fh:
            for line in fh:
                m = re.search(r'"date":"([0-9-]{10})"', line)
                if m and (not bracket or f'"bracket":"{bracket}"' in line):
                    dates.append(m.group(1))
    dates.sort()
    cutoff = opts.get('cutoff') or dates[len(dates) // 2]
    tasks = [(path, j, SLICES, bracket, cutoff) for path in paths for j in range(SLICES)]
    counts, base = collections.Counter(), {}
    with Pool() as pool:
        for c, b in pool.imap_unordered(work_count, tasks):
            counts.update(c)
            for st, x in b.items():
                y = base.setdefault(st, [0, 0, 0, 0])
                for i in range(4):
                    y[i] += x[i]
    common = {k for k, n in counts.items() if n >= min_n}
    with Pool(initializer=set_globals, initargs=(common, base)) as pool:
        total = merge(pool.imap_unordered(work, tasks))
    print(f'{source}: {len(dates)} rounds, {len(counts)} pairs of buttons, {len(total)} seen {min_n}+ times; '
          f'cutoff {cutoff}')

    # 1. Together more than chance, by relation.
    together = collections.defaultdict(list)
    for key, v in total.items():
        best = None
        for slot in range(NONE):
            c = cell(v, None, slot)
            if c[0] >= min_n and c[1] > 0 and (best is None or c[0] / c[1] > best[0]):
                best = (c[0] / c[1], slot, int(c[0]))
        if best and best[0] >= 2:
            together[key[1]].append((key, best))
    for rel in together:
        together[rel].sort(key=lambda x: -x[1][0] * math.sqrt(x[1][2]))

    # 2. The gap and what happens next, against the moment: find before, keep after.
    tests = 0
    found = []
    for key, v in total.items():
        for metric in OUTCOMES:
            for sa in range(NONE):
                for sb in list(range(sa + 1, NONE)) + [NONE]:
                    d0, z0, n0a, n0b = compare(v, 0, sa, sb, metric)
                    if n0a < min_n / 2 or n0b < min_n / 2:
                        continue
                    tests += 1
                    if abs(z0) < 3:
                        continue
                    d1, z1, n1a, n1b = compare(v, 1, sa, sb, metric)
                    held = n1a >= min_n / 2 and n1b >= min_n / 2 and z1 * z0 > 0 and abs(z1) >= 2
                    found.append((key, sa, sb, metric, d0, z0, n0a, n0b, d1, z1, n1a, n1b, held))
    found.sort(key=lambda x: (not x[12], -min(abs(x[5]), abs(x[9]))))
    held = [x for x in found if x[12]]

    # 3. The same player doing and not doing it.
    within = {}
    wanted = [(x[0], x[1], x[2], x[3]) for x in held[:400]]
    if wanted:
        tasks2 = [(path, j, SLICES, bracket, cutoff, wanted) for path in paths for j in range(SLICES)]
        acc = collections.defaultdict(lambda: collections.defaultdict(lambda: [0, 0.0, 0, 0.0]))
        with Pool(initializer=set_globals, initargs=(None, base)) as pool:
            for part in pool.imap_unordered(work_players, tasks2):
                for (w, pl), x in part.items():
                    y = acc[w][pl]
                    for i in range(4):
                        y[i] += x[i]
        for w, players in acc.items():
            num = den = n = 0
            for nA, sA, nB, sB in players.values():
                if nA >= 3 and nB >= 3:
                    wgt = min(nA, nB)
                    num += wgt * (sA / nA - sB / nB)
                    den += wgt
                    n += 1
            within[w] = (num / den if den else None, n)

    # Write.
    os.makedirs(OUT, exist_ok=True)
    tag = f"{source}{'-' + bracket if bracket else ''}"
    rows = []
    for key, v in total.items():
        for slot in range(NB):
            c = cell(v, None, slot)
            if c[0] < 10:
                continue
            n = c[0]
            rows.append(list(key) + [label(slot), int(n), round(n / c[1], 2) if c[1] else ''] +
                        [round(c[2 + 2 * i] / n, 3) for i in range(3)] +
                        [int(cell(v, 0, slot)[0]), int(cell(v, 1, slot)[0])])
    M.OUT = OUT
    M.write_tsv(f'pairs-{tag}.tsv', ['spell_a', 'relation', 'spell_b', 'gap', 'presses', 'lift_vs_chance',
                                     'kill_vs_expected', 'death_vs_expected', 'won_vs_expected',
                                     'n_before', 'n_after'], rows)

    def wp(x):
        w = within.get((x[0], x[1], x[2], x[3]))
        return (round(w[0], 3), w[1]) if w and w[0] is not None else ('', w[1] if w else 0)
    M.write_tsv(f'found-{tag}.tsv', ['spell_a', 'relation', 'spell_b', 'gap', 'against', 'outcome',
                                     'diff_before', 'z_before', 'n_before', 'n_against_before',
                                     'diff_after', 'z_after', 'n_after', 'n_against_after', 'held',
                                     'same_player_diff', 'players_both'],
                [list(x[0]) + [label(x[1]), label(x[2]), x[3], round(x[4], 3), round(x[5], 1), int(x[6]),
                               int(x[7]), round(x[8], 3), round(x[9], 1), int(x[10]), int(x[11]), x[12], *wp(x)]
                 for x in found])

    def line(x):
        w = wp(x)
        same = f'{w[0]:+.2f} ({w[1]})' if w[0] != '' else f'- ({w[1]})'
        return (f'  {x[0][0][:24]:24} with {x[0][1]:5} {x[0][2][:24]:24} {label(x[1]):>9} vs {label(x[2]):<9} '
                f'{x[3]:5} before {x[4]:+.2f} (z {x[5]:+.1f}, {int(x[6])}/{int(x[7])})  '
                f'after {x[8]:+.2f} (z {x[9]:+.1f}, {int(x[10])}/{int(x[11])})  same player {same}')

    lines = [f'{source}{" " + bracket if bracket else ""}: {len(dates)} rounds, cutoff {cutoff}. '
             f'Buttons with a cooldown of {MIN_CD:g} s or more; pairs within {WINDOW:g} s.', '',
             '1. Pressed together more than chance: B, then A that many seconds later (the gap with the highest',
             '   lift over chance; presses in that gap)']
    names = {'self': 'one player', 'team': 'teammates', 'enemy': 'a reply to the enemy (B is the enemy\'s)'}
    for rel in ('self', 'team', 'enemy'):
        lines += ['', f'  {names[rel]}:']
        for key, (lift, slot, n) in together[rel][:20]:
            lines.append(f'  {lift:6.1f}x  {key[2][:26]:26} {label(slot):>10} before {key[0][:26]:26} {n:5}')
    lines += ['', f'2. The gap and what happens next, against what the moment promised: {tests} comparisons, '
              f'{len(found)} found before the cutoff (|z| >= 3), {len(held)} held after it (same sign, |z| >= 2).',
              f'   By chance about {round(len(found) * 0.023)} of the found would hold.',
              '   A, with B pressed in the first gap before it, against B in the second gap (or ready, not used).',
              '   diff = (observed - expected) in the first minus in the second: +0.10 = 10 points more often.',
              '   same player = that difference for players who did both 3+ times (how many players).']
    for rel in ('self', 'team', 'enemy'):
        sub = [x for x in held if x[0][1] == rel]
        lines += ['', f'  {names[rel]}: {len(sub)} held']
        lines += [line(x) for x in sub[:25]]
    report = '\n'.join(lines) + '\n'
    with open(f'{OUT}/report-{tag}.txt', 'w', encoding='utf-8') as fh:
        fh.write(report)
    print(report)


def show(pos, opts):
    """Every gap for one press A (and B), from the pairs file."""
    source = opts.get('source', 'stored')
    path = f"{OUT}/pairs-{source}{'-' + opts['bracket'] if opts.get('bracket') else ''}.tsv"
    with open(path, encoding='utf-8') as fh:
        head = fh.readline().rstrip('\n').split('\t')
        rows = [dict(zip(head, line.rstrip('\n').split('\t'))) for line in fh]
    a = pos[0].lower()
    b = pos[1].lower() if len(pos) > 1 else None
    rel = opts.get('rel')
    sel = [r for r in rows if r['spell_a'].lower() == a and (b is None or r['spell_b'].lower() == b)
           and (not rel or r['relation'] == rel)]
    order = [label(i) for i in range(NB)]
    sel.sort(key=lambda r: (r['relation'], r['spell_b'], order.index(r['gap'])))
    last = None
    for r in sel:
        if (r['relation'], r['spell_b']) != last:
            last = (r['relation'], r['spell_b'])
            print(f"\n{r['spell_a']} -> {r['relation']} {r['spell_b']}   (vs expected: kill, death, won)")
        print(f"  {r['gap']:>11} {r['presses']:>6}  lift {r['lift_vs_chance'] or '-':>5}  "
              f"{float(r['kill_vs_expected']):+.3f}  {float(r['death_vs_expected']):+.3f}  {float(r['won_vs_expected']):+.3f}")


def main():
    if len(sys.argv) < 2:
        print(__doc__)
        return
    pos, opts = M.parse_args(sys.argv[2:])
    if sys.argv[1] == 'scan':
        scan(opts)
    elif sys.argv[1] == 'show':
        show(pos, opts)
    else:
        print(__doc__)


if __name__ == '__main__':
    main()
