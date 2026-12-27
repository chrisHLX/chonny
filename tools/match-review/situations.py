"""
The situation format: exporters and the one shared reader (format 1, agreed with chat B 27 Dec).

The spec is E:/MindCollector/research/situations/FORMAT.md. A file holds what happened (units and
timed events); the state at any moment is derived here, so the logs, the stored rounds and the sim
all mean the same thing by "Fade ready". Chat A owns this file; chat B imports it by path.

  python tools/match-review/situations.py export-log [--since=2026-09-01]      raw logs (mechanics cache)
  python tools/match-review/situations.py export-stored [--file=...jsonl.gz]   stored rounds (server dump)
  python tools/match-review/situations.py check FILE [--at=60]                 counts, order, one state

Reading:
    import situations as S
    for rnd in S.read(path):
        st = S.State(rnd)
        s = st.at(60.0)          # per unit: alive, hp, cc, dr, buffs, casting, cd_left, last
        st.next_death(60.0)      # (seconds, unit) or None
"""
import bisect
import collections
import csv
import gzip
import hashlib
import json
import os
import secrets
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import mechanics as M  # noqa: E402

FORMAT = 1
INSTANT = 0.05    # a start whose cast comes within this is a proc-made instant, not a hard cast
OUT = 'E:/MindCollector/research/situations'
META = 'E:/MindCollector/arena-logs/metadata'
STORED = 'E:/MindCollector/server-rounds/rounds-2026-12-13.jsonl.gz'
DR_RESET = M.DR_RESET
BRACKETS = {'Rated Solo Shuffle': 'shuffle', 'Solo Shuffle': 'shuffle', '3v3': '3v3', '2v2': '2v2',
            'Rated Arena 3v3': '3v3', 'Rated Arena 2v2': '2v2'}


# ---------------------------------------------------------------- hashing (no names or guids leave here)

def _salt():
    path = f'{OUT}/.salt'
    if not os.path.exists(path):
        os.makedirs(OUT, exist_ok=True)
        with open(path, 'w') as fh:
            fh.write(secrets.token_hex(16))
    return open(path).read().strip()


_SALT = None


def h(text):
    global _SALT
    if _SALT is None:
        _SALT = _salt()
    return hashlib.sha1((_SALT + text).encode()).hexdigest()[:12]


# ---------------------------------------------------------------- game data

def kinds():
    """Spell id -> control kind, and English name -> kind (every kind, not only lockout)."""
    spells, _ = M.game_data()
    by_id = {sid: row['cc_kind'] for sid, row in spells.items() if row['cc_kind']}
    by_name = {}
    for sid, k in by_id.items():
        n = spells[sid]['name']
        if n:
            by_name.setdefault(n, k)
    return by_id, by_name


def observed_gaps():
    """(spec name, spell) -> the logs' shortest usual gap between presses, from gaps of 10 s or more (so the
    several cast lines one press can log do not count), for buttons with 20+ such gaps."""
    out = {}
    path = f'{M.OUT}/cooldowns.tsv'
    if os.path.exists(path):
        with open(path, encoding='utf-8') as fh:
            for row in csv.DictReader(fh, delimiter='\t'):
                if row.get('p5_of_gaps_over_10s'):
                    out[(row['spec'], row['spell'])] = float(row['p5_of_gaps_over_10s'])
    return out


def kit_contradicted(spec, spell, cd, charges, gaps):
    """The logs' gap for a one-charge kit cooldown they contradict (pressed again in under half of it), else
    None. Talents shorten some (Retribution's Avenging Wrath 30 s, Holy's Guardian Spirit 71 s), some are
    pressed twice (Alter Time's return) and some have none (stored kits give Pyroblast 30 s; it is pressed whenever it is up)."""
    g = gaps.get((spec, spell))
    return round(g, 1) if charges == 1 and g is not None and cd and g < 0.5 * cd else None


def observed_cooldowns():
    """(spec name, spell) -> (cooldown, charges): p5 of the gaps between presses, charges from the spell data."""
    out = {}
    path = f'{M.OUT}/cooldowns.tsv'
    if not os.path.exists(path):
        return out
    with open(path, encoding='utf-8') as fh:
        for row in csv.DictReader(fh, delimiter='\t'):
            p5 = float(row['p5'])
            data_cd = float(row['data_cooldown']) if row['data_cooldown'] else None
            charges = int(row['data_charges']) if row['data_charges'] else 1
            # Two charges show as short gaps: the p5 is then not the cooldown, the spell data is.
            cd = data_cd if charges > 1 and data_cd else p5
            # One press can log several cast lines (The Hunt): where the spell data gives a real cooldown,
            # measure it from the gaps of 10 s or more instead.
            if charges == 1 and cd < 10 and data_cd and data_cd >= 15 and row.get('p5_of_gaps_over_10s'):
                cd = float(row['p5_of_gaps_over_10s'])
            if cd >= 10:
                out[(row['spec'], row['spell'])] = (round(cd, 1), charges)
    return out


# ---------------------------------------------------------------- export: raw logs

def export_log(opts):
    spells, specs = M.game_data()
    cc_id, _ = kinds()
    cds = observed_cooldowns()
    cache = M.load_cache()
    since = opts.get('since', M.SINCE)
    rounds = [r for r in cache.values() if since == 'all' or r['date'] >= since]
    by_date = collections.defaultdict(list)
    for r in rounds:
        rnd = log_round(r, spells, specs, cc_id, cds)
        if rnd:
            by_date[r['date'][:7]].append(rnd)
    write(by_date, 'log')


def log_round(r, spells, specs, cc_id, cds):
    guids = sorted(r['players'], key=lambda g: (r['players'][g][0], g))
    u = {g: i for i, g in enumerate(guids)}
    names = r['names']
    meta = {}
    mpath = f"{META}/{r['file'].replace('.log.gz', '.json')}"
    if os.path.exists(mpath):
        try:
            meta = json.load(open(mpath, encoding='utf-8'))
        except ValueError:
            meta = {}

    def unit(g):
        return u.get(M.root(r, g)) if g else None

    ev = []
    cast_at = collections.defaultdict(list)       # (source, spell) -> times, to spot instant "starts"
    for t, src, spell, dst in r['casts']:
        cast_at[(src, spell)].append(t)
        a = unit(src)
        if a is not None:
            extra = {'id': spell, 'pet': True} if M.root(r, src) != src else {'id': spell}
            ev.append([t, 'cast', a, names.get(spell, str(spell)), unit(dst), extra])
    for v in cast_at.values():
        v.sort()
    for t, src, spell in r['starts']:
        a = unit(src)
        if a is None:
            continue
        # A proc can make a cast-time spell instant: the log still writes a start, with its cast at the same moment.
        ts = cast_at.get((src, spell), [])
        k = bisect.bisect_left(ts, t)
        if k < len(ts) and ts[k] - t < INSTANT:
            continue
        ev.append([t, 'start', a, names.get(spell, str(spell)), {'id': spell}])
    for t, code, src, dst, spell, buff in r['auras']:
        b = u.get(dst)
        if b is None or code == 'F':
            continue
        name = names.get(spell, str(spell))
        if spell in cc_id and not buff:
            ev.append([t, 'cc+' if code == 'A' else 'cc-', unit(src), b, name, cc_id[spell], {'id': spell}])
        else:
            ev.append([t, 'aura+' if code == 'A' else 'aura-', unit(src), b, name, 'buff' if buff else 'debuff',
                       {'id': spell}])
    for t, src, dst, spell, typ in r['misses']:
        b = u.get(dst)
        if b is not None:
            ev.append([t, 'miss', unit(src), b, names.get(spell, str(spell)), typ, {'id': spell}])
    for t, src, dst, spell, extra in r['kicks']:
        b = u.get(dst)
        if b is not None:
            ev.append([t, 'kick', unit(src), b, names.get(spell, str(spell)),
                       names.get(extra, str(extra)) if extra else None, {'id': spell}])
    for t, g in r['deaths']:
        if g in u:
            ev.append([t, 'death', u[g]])
    sec, last = set(), {}
    for t, g, pct in sorted(r.get('hp', [])):
        if g in u and (int(t), g) not in sec and last.get(g) != pct:
            sec.add((int(t), g))
            last[g] = pct
            ev.append([t, 'hp', u[g], pct])
    seen = set()
    for t, g, x, y in r.get('pos', []):
        if g in u and (int(t), u[g]) not in seen:
            seen.add((int(t), u[g]))
            ev.append([t, 'pos', u[g], x, y])
    for e in ev:
        e[0] = round(e[0], 1)
    ev.sort(key=lambda e: e[0])

    # Winner: the metadata's, else the team that did not die (a Shuffle round ends at its first death).
    winner = None
    if meta.get('winningTeamId') not in (None, ''):
        winner = int(meta['winningTeamId'])
    elif r['bracket'] == 'Rated Solo Shuffle':
        first = next((g for _t, g in sorted(r['deaths']) if g in u), None)
        winner = 1 - r['players'][first][0] if first else None
    elif r['winner'] in (0, 1):
        winner = r['winner']
    rec = [x['id'] for x in meta.get('units', []) if x.get('affiliation') == 1]
    recorder = u.get(rec[0]) if len(rec) == 1 else None

    units = []
    for g in guids:
        team, spec_id = r['players'][g]
        spec = specs.get(spec_id, '')
        pressed = {names.get(c[2]) for c in r['casts'] if M.root(r, c[1]) == g}
        kit = [{'spell': n, 'cd': cds[(spec, n)][0], 'charges': cds[(spec, n)][1], 'from': 'observed'}
               for n in sorted(x for x in pressed if x and (spec, x) in cds)]
        units.append({'u': u[g], 'team': team, 'spec': spec_id, 'healer': spec in HEALERS,
                      'player': h(g), 'kit': kit})
    return {'format': FORMAT, 'source': 'log',
            'has': ['cast', 'start', 'aura', 'cc', 'miss', 'kick', 'death', 'hp', 'pos'],
            'round': h(r['file']), 'bracket': BRACKETS.get(r['bracket'], r['bracket']), 'date': r['date'],
            'build': None, 'length': round(r['end'], 1), 'winner': winner, 'recorder': recorder,
            'rating': None, 'units': units, 'events': ev}


HEALERS = {'Discipline', 'Holy', 'Restoration', 'Mistweaver', 'Preservation'}


# ---------------------------------------------------------------- export: stored rounds

def export_stored(opts):
    _spells, specs = M.game_data()
    _, cc_name = kinds()
    gaps = observed_gaps()
    dropped = collections.Counter()
    path = opts.get('file', STORED)
    by_date = collections.defaultdict(list)
    goes = []
    n = skipped = 0
    with gzip.open(path, 'rt', encoding='utf-8') as fh:
        for line in fh:
            row = json.loads(line)
            a = (row.get('payload') or {}).get('analysis') or {}
            n += 1
            if (a.get('version') or 0) < 16 or not a.get('timeline'):
                skipped += 1
                continue
            rnd = stored_round(row, a, cc_name, specs, gaps, dropped)
            if rnd:
                by_date[rnd['date'][:7]].append(rnd)
                g = stored_goes(rnd, a)
                if g:
                    goes.append(g)
    print(f'{n} stored rounds, {skipped} too old to carry a timeline')
    if dropped:
        print(f'  kit cooldowns the logs contradict, set to the logs\' gap ({sum(dropped.values())} buttons): ' +
              ', '.join(f'{sp} {cd:g}->{g:g} s ({k})' for (sp, cd, g), k in dropped.most_common(14)))
    write(by_date, 'stored')
    path = f'{OUT}/goes-stored.jsonl.gz'
    with gzip.open(path, 'wt', encoding='utf-8', compresslevel=6) as fh:
        for g in goes:
            fh.write(json.dumps(g, separators=(',', ':'), ensure_ascii=False) + '\n')
    print(f'  {path}: goes for {len(goes)} rounds (an annotation, for comparison only)')


def stored_goes(rnd, a):
    """MindCollector's goes for one stored round, units for guids and round times for go times.
    A hand-defined concept: for comparing with where a model finds turning points, never an input or label."""
    players = sorted(a['players'], key=lambda p: (0 if p['side'] == 'us' else 1, p['guid']))
    u = {p['guid']: i for i, p in enumerate(players)}
    out = []
    for g in a.get('goes') or []:
        f = float(g['from'])
        out.append({'team': 0 if g.get('side') == 'us' else 1, 'from': round(f, 1), 'to': round(float(g['to']), 1),
                    'tight': bool(g.get('good')), 'target': u.get(g.get('target')), 'kill': u.get(g.get('kill')),
                    'kill_later': bool(g.get('killLater')),
                    'links': [[round(f + l['t'], 1), l['spell'], l.get('cat'), u.get(l.get('by')), u.get(l.get('on'))]
                              for l in g.get('links') or []],
                    'forced': [[round(f + c['t'], 1), c['spell'], u.get(c.get('who'))] for c in g.get('forced') or []]})
    return {'round': rnd['round'], 'source': 'stored', 'goes': out} if out else None


def stored_round(row, a, cc_name, specs=None, gaps=None, dropped=None):
    players = sorted(a['players'], key=lambda p: (0 if p['side'] == 'us' else 1, p['guid']))
    u = {p['guid']: i for i, p in enumerate(players)}
    tl = a['timeline']
    ev = []
    for g, casts in (tl.get('casts') or {}).items():
        if g not in u:
            continue
        for c in casts:
            ev.append([c[0], 'cast', u[g], c[1], u.get(c[2]) if len(c) > 2 else None])
    for on, by, spell, kind, start, end, *_ in tl.get('control') or []:
        if on in u:
            ev.append([start, 'cc+', u.get(by), u[on], spell, kind or cc_name.get(spell)])
            ev.append([end, 'cc-', u.get(by), u[on], spell, kind or cc_name.get(spell)])
    for on, by, spell, start, end in tl.get('defUp') or []:
        if on in u:
            ev.append([start, 'aura+', u.get(by), u[on], spell, 'buff'])
            ev.append([end, 'aura-', u.get(by), u[on], spell, 'buff'])
    for who, spell, start, end in tl.get('offUp') or []:
        if who in u:
            ev.append([start, 'aura+', u[who], u[who], spell, 'buff'])
            ev.append([end, 'aura-', u[who], u[who], spell, 'buff'])
    for k in tl.get('kicks') or []:
        t, src, dst, spell, stopped = k[0], k[1], k[2], k[3], k[4] if len(k) > 4 else None
        if dst in u:
            ev.append([t, 'kick', u.get(src), u[dst], spell, stopped])
    for d in a.get('deaths') or []:
        if d.get('who') in u:
            ev.append([d['t'], 'death', u[d['who']]])
    for g, series in (tl.get('hp') or {}).items():
        if g not in u:
            continue
        last = None
        for i, pct in enumerate(series):
            if pct != last:
                ev.append([float(i), 'hp', u[g], pct])
                last = pct
    for e in ev:
        e[0] = round(float(e[0]), 1)
    ev.sort(key=lambda e: e[0])
    length = max([e[0] for e in ev] or [0.0])
    mmr = a.get('mmr') or {}
    def kit(p):
        spec = (specs or {}).get(p.get('specExternalId'), '')
        out = []
        for k in p.get('kit') or []:
            if not k.get('cd'):
                continue
            seen = kit_contradicted(spec, k['name'], k['cd'], k.get('charges', 1), gaps) if gaps else None
            if seen is not None:
                if dropped is not None:
                    dropped[(k['name'], k['cd'], seen)] += 1
                out.append({'spell': k['name'], 'cd': seen, 'charges': 1, 'from': 'observed'})
                continue
            out.append({'spell': k['name'], 'cd': k.get('cd'), 'charges': k.get('charges', 1), 'from': 'kit'})
        return out
    units = [{'u': u[p['guid']], 'team': 0 if p['side'] == 'us' else 1, 'spec': p.get('specExternalId'),
              'healer': bool(p.get('healer')), 'player': h(p['guid']), 'kit': kit(p)} for p in players]
    rec = next((u[p['guid']] for p in players if p.get('logger')), None)
    return {'format': FORMAT, 'source': 'stored', 'has': ['cast', 'aura', 'cc', 'kick', 'death', 'hp'],
            'round': h(f"{row.get('match_id')}:{row.get('sequence')}"),
            'bracket': BRACKETS.get(row.get('bracket'), row.get('bracket')),
            'date': (row.get('played_at') or row.get('created_at') or '')[:10], 'build': None,
            'length': length, 'winner': (0 if a.get('won') else 1) if a.get('won') is not None else None,
            'recorder': rec, 'rating': {'0': mmr.get('us'), '1': mmr.get('them')},
            'units': units, 'events': ev}


def write(by_month, source):
    os.makedirs(OUT, exist_ok=True)
    total = 0
    for month, rnds in sorted(by_month.items()):
        path = f'{OUT}/{source}-{month}.jsonl.gz'
        with gzip.open(path, 'wt', encoding='utf-8', compresslevel=6) as fh:
            for rnd in sorted(rnds, key=lambda x: (x['date'], x['round'])):
                fh.write(json.dumps(rnd, separators=(',', ':'), ensure_ascii=False) + '\n')
        total += len(rnds)
        print(f'  {path}: {len(rnds)} rounds, {os.path.getsize(path) / 1e6:.1f} MB')
    print(f'{total} rounds written')


# ---------------------------------------------------------------- reading

def read(path):
    with gzip.open(path, 'rt', encoding='utf-8') as fh:
        for line in fh:
            yield json.loads(line)


class State:
    """The state of every unit at any moment of one round, from its events alone."""

    def __init__(self, rnd):
        self.r = rnd
        n = len(rnd['units'])
        self.hp = [([], []) for _ in range(n)]          # times, values
        self.cc = [[] for _ in range(n)]                 # [start, end, spell, kind]
        self.buffs = [[] for _ in range(n)]              # [start, end, spell]
        self.casts = [collections.defaultdict(list) for _ in range(n)]
        self.starts = [[] for _ in range(n)]             # [t, spell, end]
        self.death = [None] * n
        open_cc, open_buff = {}, {}
        end = rnd['length']
        for e in rnd['events']:
            t, typ = e[0], e[1]
            if typ == 'hp':
                self.hp[e[2]][0].append(t)
                self.hp[e[2]][1].append(e[3])
            elif typ == 'cast':
                self.casts[e[2]][e[3]].append(t)
            elif typ == 'start':
                self.starts[e[2]].append([t, e[3], None])
            elif typ == 'cc+':
                key = (e[3], e[4])
                if key not in open_cc:
                    open_cc[key] = [t, None, e[4], e[5]]
                    self.cc[e[3]].append(open_cc[key])
            elif typ == 'cc-':
                x = open_cc.pop((e[3], e[4]), None)
                if x:
                    x[1] = t
            elif typ == 'aura+' and e[5] == 'buff':
                key = (e[3], e[4])
                if key not in open_buff:
                    open_buff[key] = [t, None, e[4]]
                    self.buffs[e[3]].append(open_buff[key])
            elif typ == 'aura-' and e[5] == 'buff':
                x = open_buff.pop((e[3], e[4]), None)
                if x:
                    x[1] = t
            elif typ == 'death' and self.death[e[2]] is None:
                self.death[e[2]] = t
        for lst in self.cc + self.buffs:
            for x in lst:
                if x[1] is None:
                    x[1] = end
        # A cast start ends at the unit's next cast of that spell within 4 s, else ~1.5 s later (stopped).
        for i in range(n):
            for s in self.starts[i]:
                done = [x for x in self.casts[i].get(s[1], []) if 0 <= x - s[0] <= 4.0]
                s[2] = done[0] if done else s[0] + 1.5
        self.kit = [{k['spell']: (k['cd'], k.get('charges') or 1) for k in un.get('kit') or [] if k.get('cd')}
                    for un in rnd['units']]

    def at(self, t):
        out = []
        for i in range(len(self.r['units'])):
            ts, vs = self.hp[i]
            k = bisect.bisect_right(ts, t) - 1
            cc = next(([x[2], x[3], round(x[1] - t, 1)] for x in self.cc[i] if x[0] <= t < x[1]), None)
            casting = next(([s[1], round(t - s[0], 1)] for s in self.starts[i] if s[0] <= t < s[2]), None)
            buffs = {x[2]: round(t - x[0], 1) for x in self.buffs[i] if x[0] <= t < x[1]}
            cd_left = {}
            for spell, (cd, charges) in self.kit[i].items():
                cd_left[spell] = cooldown_left(self.casts[i].get(spell, []), t, cd, charges)
            last = {sp: round(t - max(x for x in v if x <= t), 1) for sp, v in self.casts[i].items() if v and v[0] <= t}
            out.append({'alive': self.death[i] is None or t < self.death[i],
                        'hp': vs[k] if k >= 0 else 100, 'cc': cc, 'dr': self.dr(i, t), 'buffs': buffs,
                        'casting': casting, 'cd_left': cd_left, 'last': last})
        return out

    def dr(self, i, t):
        """Kind -> level (0 fresh, 1, 2 = the next lands at the last step or not at all), reset DR_RESET."""
        out = {}
        chains = collections.defaultdict(lambda: [0, None])
        for start, end, _spell, kind in sorted(self.cc[i]):
            if start > t:
                break
            c = chains[kind]
            c[0] = c[0] + 1 if c[1] is not None and start - c[1] <= DR_RESET else 1
            c[1] = end
        for kind, (lvl, end) in chains.items():
            out[kind] = 0 if end is not None and t - end > DR_RESET and t > end else min(lvl, 2)
        return out

    def next_death(self, t):
        ds = [(d - t, i) for i, d in enumerate(self.death) if d is not None and d >= t]
        return min(ds) if ds else None


def cooldown_left(presses, t, cd, charges):
    """Seconds until a charge is back at t (0 = one is ready). Charges recharge one at a time."""
    have, back = charges, None     # charges in hand, when the next one returns

    def advance(now):
        nonlocal have, back
        while back is not None and back <= now:
            have += 1
            back = back + cd if have < charges else None

    for p in presses:
        if p > t:
            break
        advance(p)
        have = max(have - 1, 0)    # the log says it went off, so a charge was there
        if back is None:
            back = p + cd
    advance(t)
    return 0.0 if have > 0 else round(back - t, 1)


# ---------------------------------------------------------------- check

def check(pos, opts):
    path = pos[0]
    at = float(opts.get('at', 60))
    n = 0
    types = collections.Counter()
    bad = 0
    first = None
    for rnd in read(path):
        n += 1
        ts = [e[0] for e in rnd['events']]
        bad += ts != sorted(ts)
        types.update(e[1] for e in rnd['events'])
        for e in rnd['events']:
            if e[1] not in rnd['has'] and e[1].rstrip('+-') not in rnd['has']:
                types['NOT IN has: ' + e[1]] += 1
        if first is None and rnd['length'] > at:
            first = rnd
    print(f'{path}: {n} rounds, {bad} out of order')
    print('  events: ' + ', '.join(f'{k} {v}' for k, v in types.most_common()))
    if first:
        st = State(first)
        print(f"\n  round {first['round']} ({first['bracket']}, {first['date']}, winner {first['winner']}), state at {at:g} s:")
        for un, s in zip(first['units'], st.at(at)):
            ready = [k for k, v in s['cd_left'].items() if v == 0]
            print(f"   u{un['u']} team {un['team']} spec {un['spec']}: hp {s['hp']}, cc {s['cc']}, dr {s['dr']}, "
                  f"casting {s['casting']}, buffs {len(s['buffs'])}, ready {ready[:6]}")
        print(f'  next death after {at:g} s: {st.next_death(at)}')


def main():
    if len(sys.argv) < 2:
        print(__doc__)
        return
    pos, opts = M.parse_args(sys.argv[2:])
    cmd = sys.argv[1]
    if cmd == 'export-log':
        export_log(opts)
    elif cmd == 'export-stored':
        export_stored(opts)
    elif cmd == 'check':
        check(pos, opts)
    else:
        print(__doc__)


if __name__ == '__main__':
    main()
