"""
Mechanics learned from the raw logs, with no hand-written list of what answers what (2026-12-25).

The research split (E:/MindCollector/research/WORKSPLIT.md, step 1): the system finds which crowd
control fails after which press, what a button's real cooldown is, and what a spec presses around a
spell, from every player in every archived game. A player's read is one candidate; this checks it.

  python tools/match-review/mechanics.py extract                 read new raw logs into the cache
  python tools/match-review/mechanics.py answers [--show=Fade,Shadow Word: Death]
  python tools/match-review/mechanics.py cooldowns [--spell=Fade,...] [--spec=Discipline]
  python tools/match-review/mechanics.py around "Deep Breath" [--spec=Devastation] [--pair=X]
  python tools/match-review/mechanics.py ccverify               lockout kinds checked against play (run first)
  python tools/match-review/mechanics.py dr
  python tools/match-review/mechanics.py stopped                 control casts that never finish, by enemy press
  python tools/match-review/mechanics.py timing --answer=Fade [--buff=Phase Shift]

Inputs: raw logs (E:/MindCollector/arena-logs/raw, one round per file), and the game data from
mechanics-export.php (spells.tsv: control kind, cooldown and charges from the spell data; specs.tsv).
Outputs go to E:/MindCollector/research/mechanics. They name no players.

Method notes (also in match-review-operations.md once settled):
- An attempt is a SPELL_CAST_SUCCESS by a player or pet on an enemy player, of a spell whose casts are
  followed by a control aura on that target (the cast -> aura map is learned: Fear casts 5782, the
  aura is 118699). Area control with no target in the cast line is not an attempt.
- Outcome: landed (a mapped aura from the caster's side on the target within -0.3..+2.5 s), a miss
  on the target by type, redirected (the aura or a miss on someone else), or nothing.
- The baseline is the same control spell at the same diminishing-returns level, without the feature.
  A feature is a spell the target pressed in the 1.5 s before (to +0.3), a buff on the target at the
  cast, or a teammate's press in the same window. "expected" is what the baseline predicts for those
  attempts; z is (landed - expected) over its binomial spread.
- Held out: every rate is shown before and after a date cutoff (default: the median round date).
"""
import bisect
import collections
import csv
import datetime
import gzip
import math
import os
import pickle
import statistics
import sys
from multiprocessing import Pool

RAW = 'E:/MindCollector/arena-logs/raw'
OUT = 'E:/MindCollector/research/mechanics'
CACHE = f'{OUT}/cache/extract.pkl.gz'
NIL = '0000000000000000'

LAND_FROM, LAND_TO = -0.3, 2.5     # seconds around the cast for its aura to count as landed
PRESS_FROM, PRESS_TO = -1.5, 0.3   # a press this close to the cast is a feature of the attempt
SINCE = '2026-09-01'                # Midnight's games only by default (May's are the old expansion); --since=all for every round
DR_RESET = 20.0                    # seconds after a control ends before its kind starts fresh: `dr` shows landing
                                   # 75% at 18-20 s and 93% at 20-22 s (25 Dec, 23,771 tries)

WANT = {'SPELL_CAST_START', 'SPELL_CAST_SUCCESS', 'SPELL_AURA_APPLIED', 'SPELL_AURA_REFRESH',
        'SPELL_AURA_REMOVED', 'SPELL_AURA_BROKEN', 'SPELL_AURA_BROKEN_SPELL', 'SPELL_MISSED',
        'SPELL_INTERRUPT', 'UNIT_DIED', 'SPELL_SUMMON'}
# Lines whose advanced fields describe the unit hit or healed: health and position samples for situations.py.
# Field 12 is that unit, 14/15 its health and maximum, 26/27 its position (12.1 logs); a swing's are 9 lower.
HP_EVENTS = {'SPELL_DAMAGE': 12, 'SPELL_PERIODIC_DAMAGE': 12, 'SPELL_HEAL': 12, 'SPELL_PERIODIC_HEAL': 12,
             'SWING_DAMAGE': 9, 'SWING_DAMAGE_LANDED': 9}
AURA_CODE = {'SPELL_AURA_APPLIED': 'A', 'SPELL_AURA_REFRESH': 'F', 'SPELL_AURA_REMOVED': 'R',
             'SPELL_AURA_BROKEN': 'R', 'SPELL_AURA_BROKEN_SPELL': 'R'}


# ---------------------------------------------------------------- extract

_days = {}


def stamp(head):
    d, t = head.split(' ')
    day = _days.get(d)
    if day is None:
        mo, da, yr = d.split('/')
        day = _days[d] = datetime.date(int(yr), int(mo), int(da)).toordinal() * 86400
    hh, mm, ss = t.split(':')
    for sign in '-+':   # newer logs end the time with the zone: 54.815-5
        if sign in ss:
            ss = ss[:ss.index(sign)]
    return day + int(hh) * 3600 + int(mm) * 60 + float(ss)


def extract(path):
    """One raw log -> one round: players, and every event that touches a player or a pet."""
    r = {'file': os.path.basename(path), 'bracket': None, 'date': None, 'players': {}, 'owner': {},
         'casts': [], 'starts': [], 'auras': [], 'misses': [], 'kicks': [], 'deaths': [], 'names': {},
         'winner': None, 'end': 0.0, 'hp': [], 'pos': []}
    t0 = None
    last_hp, last_pos = {}, {}

    def sample(t, p, i):
        # One health sample per unit per 0.5 s, one position per second.
        g = p[i]
        if not g.startswith('Player-') or len(p) <= i + 15:
            return
        try:
            cur, mx = int(p[i + 2]), int(p[i + 3])
            x, y = float(p[i + 14]), float(p[i + 15])
        except ValueError:
            return
        if mx > 0 and t - last_hp.get(g, -9) >= 0.5:
            last_hp[g] = t
            r['hp'].append((t, g, round(100 * cur / mx)))
        if t - last_pos.get(g, -9) >= 1.0:
            last_pos[g] = t
            r['pos'].append((t, g, round(x, 1), round(y, 1)))

    try:
        fh = gzip.open(path, 'rt', encoding='utf-8', errors='replace')
        for line in fh:
            sep = line.find('  ')
            if sep < 0:
                continue
            head, body = line[:sep], line[sep + 2:].rstrip('\n')
            ev = body[:body.find(',')]
            if ev == 'ARENA_MATCH_START':
                r['bracket'] = body.split(',')[3]
                mo, da, yr = head.split(' ')[0].split('/')
                r['date'] = f'{yr}-{int(mo):02d}-{int(da):02d}'
                t0 = stamp(head)
                continue
            if ev == 'COMBATANT_INFO':
                p = body.split(',', 26)
                r['players'][p[1]] = [int(p[2]), int(p[25])]   # team, spec id
                continue
            if ev == 'ARENA_MATCH_END':
                r['winner'] = int(body.split(',')[1])
                r['end'] = stamp(head) - t0 if t0 else 0.0
                continue
            if t0 is not None and ev in HP_EVENTS:
                sample(round(stamp(head) - t0, 3), body.split(','), HP_EVENTS[ev])
                continue
            if ev not in WANT or t0 is None:
                continue
            try:
                p = next(csv.reader([body]))
            except Exception:
                continue
            t = round(stamp(head) - t0, 3)
            if ev == 'UNIT_DIED':
                if p[5].startswith('Player-'):
                    r['deaths'].append((t, p[5]))
                continue
            src, dst = p[1], p[5]
            if ev == 'SPELL_SUMMON':
                r['owner'][dst] = src
                continue
            try:
                spell = int(p[9])
            except ValueError:
                continue
            r['names'].setdefault(spell, p[10])
            if ev == 'SPELL_CAST_SUCCESS':
                if len(p) > 13 and p[13] != NIL and p[12] == src:
                    r['owner'][src] = p[13]
                r['casts'].append((t, src, spell, dst if dst != NIL else ''))
                if len(p) > 27 and p[12] == src:
                    sample(t, p, 12)
            elif ev == 'SPELL_CAST_START':
                r['starts'].append((t, src, spell))
            elif ev in AURA_CODE:
                buff = p[-1] == 'BUFF' or (len(p) > 12 and p[12] == 'BUFF')
                r['auras'].append((t, AURA_CODE[ev], src, dst, spell, buff))
            elif ev == 'SPELL_MISSED':
                r['misses'].append((t, src, dst, spell, p[12] if len(p) > 12 else '?'))
            elif ev == 'SPELL_INTERRUPT':
                r['kicks'].append((t, src, dst, spell, int(p[12]) if len(p) > 12 and p[12].isdigit() else 0))
        fh.close()
    except (OSError, EOFError):
        return None
    if r['end'] == 0.0:
        r['end'] = max([c[0] for c in r['casts']] or [0.0])
    return r if r['players'] and r['date'] else None


def load_cache():
    if os.path.exists(CACHE):
        with gzip.open(CACHE, 'rb') as fh:
            return pickle.load(fh)
    return {}


def cmd_extract(_args):
    os.makedirs(os.path.dirname(CACHE), exist_ok=True)
    cache = load_cache()
    files = sorted(f for f in os.listdir(RAW) if f.endswith('.log.gz'))
    todo = [f'{RAW}/{f}' for f in files if f not in cache]
    print(f'{len(files)} raw logs, {len(cache)} cached, {len(todo)} to read')
    if todo:
        with Pool(max(1, os.cpu_count() - 2)) as pool:
            for i, r in enumerate(pool.imap_unordered(extract, todo, chunksize=4), 1):
                if r:
                    cache[r['file']] = r
                if i % 100 == 0:
                    print(f'  {i}/{len(todo)}')
        with gzip.open(CACHE, 'wb', compresslevel=3) as fh:
            pickle.dump(cache, fh, protocol=pickle.HIGHEST_PROTOCOL)
    brackets = collections.Counter(r['bracket'] for r in cache.values())
    dates = sorted(r['date'] for r in cache.values())
    print(f'{len(cache)} rounds, {dates[0]} to {dates[-1]}: ' + ', '.join(f'{b} {n}' for b, n in brackets.most_common()))


# ---------------------------------------------------------------- shared

def game_data(raw=False):
    """Spell rows and spec names. Unless raw, a control kind the logs contradict (`ccverify`) is blanked."""
    spells, specs = {}, {}
    with open(f'{OUT}/spells.tsv', encoding='utf-8') as fh:
        for row in csv.DictReader(fh, delimiter='\t'):
            spells[int(row['spell_id'])] = row
    with open(f'{OUT}/specs.tsv', encoding='utf-8') as fh:
        for row in csv.DictReader(fh, delimiter='\t'):
            specs[int(row['spec_id'])] = row['spec']
    if not raw and os.path.exists(f'{OUT}/cc-verify.tsv'):
        with open(f'{OUT}/cc-verify.tsv', encoding='utf-8') as fh:
            for row in csv.DictReader(fh, delimiter='\t'):
                sid = int(row['spell_id'])
                if row['verdict'] == 'not control' and sid in spells:
                    spells[sid] = dict(spells[sid], cc_kind='')
    return spells, specs


def rounds(args):
    cache = load_cache()
    if not cache:
        sys.exit('No cache: run `mechanics.py extract` first.')
    rs = list(cache.values())
    if args.get('bracket'):
        rs = [r for r in rs if r['bracket'] == args['bracket']]
    since = args.get('since', SINCE)
    if since and since != 'all':
        rs = [r for r in rs if r['date'] >= since]
    names = {}
    for r in rs:
        names.update(r['names'])
    dates = sorted(r['date'] for r in rs)
    cutoff = args.get('cutoff') or dates[len(dates) // 2]
    return rs, names, cutoff


def root(r, g):
    seen = 0
    while g in r['owner'] and seen < 3:
        g = r['owner'][g]
        seen += 1
    return g


def team(r, g):
    p = r['players'].get(root(r, g))
    return p[0] if p else None


def pct(a, b):
    return f'{100 * a / b:.0f}%' if b else '-'


def parse_args(argv):
    pos, opts = [], {}
    for a in argv:
        if a.startswith('--'):
            k, _, v = a[2:].partition('=')
            opts[k] = v if v else True
        else:
            pos.append(a)
    return pos, opts


def write_tsv(name, header, rows):
    with open(f'{OUT}/{name}', 'w', encoding='utf-8', newline='') as fh:
        w = csv.writer(fh, delimiter='\t')
        w.writerow(header)
        w.writerows(rows)


# ---------------------------------------------------------------- answers

LOCKOUT = 'Stun,Silence,Disorient,Incapacitate'


def control_map(rs, spells, kinds=LOCKOUT):
    """Cast spell -> the control auras its casts put on their target (learned), and each aura's kind.

    A cast that is control in the spell data keeps itself plus any aura that follows half its casts
    (Fear 5782 puts aura 118699). A cast that is not (Deep Breath) maps only to auras that follow half
    its casts, so a damage spell that happens to precede a teammate's stun does not count.
    """
    allowed = {k.strip() for k in kinds.split(',')}
    kind = {sid: row['cc_kind'] for sid, row in spells.items() if row['cc_kind'] in allowed}
    follow = collections.defaultdict(collections.Counter)
    casts = collections.Counter()
    for r in rs:
        auras_on = collections.defaultdict(list)
        for a in r['auras']:
            if a[1] in 'AF' and a[4] in kind and a[3] in r['players']:
                auras_on[a[3]].append(a)
        for t, src, spell, dst in r['casts']:
            if dst not in r['players'] or team(r, src) is None or team(r, src) == team(r, dst):
                continue
            casts[spell] += 1
            hit = {a[4] for a in auras_on[dst] if LAND_FROM <= a[0] - t <= LAND_TO and root(r, a[2]) == root(r, src)}
            for aura in hit:
                follow[spell][aura] += 1
    cmap = {}
    for spell, n in casts.items():
        if n < 20:
            continue
        auras = {a for a, k in follow[spell].items() if k >= 0.5 * n}
        if spell in kind:
            auras.add(spell)
        if auras:
            cmap[spell] = auras
    return cmap, kind


def attempts(r, cmap, kind):
    """Every control attempt on a player in one round, with its outcome, DR level and features."""
    landed_on = collections.defaultdict(list)    # dst -> [(t, aura, src root)]
    removed = collections.defaultdict(list)      # (dst, aura) -> [t]
    buffs = collections.defaultdict(list)        # dst -> [(from, to, spell)]
    open_buff = {}
    for t, code, src, dst, spell, buff in r['auras']:
        if dst not in r['players']:
            continue
        if spell in kind and code in 'AF' and not buff:
            landed_on[dst].append((t, spell, root(r, src)))
        if spell in kind and code == 'R':
            removed[(dst, spell)].append(t)
        if buff:
            key = (dst, spell)
            if code == 'A' or (code == 'F' and key not in open_buff):
                open_buff.setdefault(key, t)
            elif code == 'R' and key in open_buff:
                buffs[dst].append((open_buff.pop(key), t, spell))
    for (dst, spell), t in open_buff.items():
        buffs[dst].append((t, r['end'], spell))

    # Landed control spans by kind, for DR: (start, end) with end = the next removal of that aura.
    spans = collections.defaultdict(list)        # (dst, kind) -> [(from, to)]
    for dst, ls in landed_on.items():
        for t, aura, _src in ls:
            ends = [x for x in removed[(dst, aura)] if x >= t]
            spans[(dst, kind[aura])].append((t, min(ends) if ends else t + 4))
    for k in spans:
        spans[k].sort()

    cc_applied = [a for a in r['auras'] if a[1] in 'AF' and a[4] in kind]
    cc_missed = [m for m in r['misses'] if m[3] in kind or m[3] in cmap]

    by_caster = collections.defaultdict(list)
    for c in r['casts']:
        by_caster[root(r, c[1])].append(c)

    out = []
    for t, src, spell, dst in r['casts']:
        if spell not in cmap or dst not in r['players']:
            continue
        side, their = team(r, src), team(r, dst)
        if side is None or side == their:
            continue
        auras = cmap[spell]
        ck = kind.get(next(iter(sorted(auras))), '?')
        me = root(r, src)
        # Outcome.
        outcome = 'none'
        if any(LAND_FROM <= x[0] - t <= LAND_TO and x[1] in auras and x[2] == me for x in landed_on[dst]):
            outcome = 'landed'
        else:
            miss = next((m for m in cc_missed if m[2] == dst and (m[3] == spell or m[3] in auras)
                         and root(r, m[1]) == me and LAND_FROM <= m[0] - t <= LAND_TO), None)
            if miss:
                outcome = 'miss:' + miss[4]
            elif any(a[4] in auras and a[3] != dst and root(r, a[2]) == me
                     and LAND_FROM <= a[0] - t <= LAND_TO for a in cc_applied) or \
                    any(m[2] != dst and (m[3] == spell or m[3] in auras) and root(r, m[1]) == me
                        and LAND_FROM <= m[0] - t <= LAND_TO for m in cc_missed):
                outcome = 'redirected'
        # DR level of this kind on the target at the cast.
        level, last_end = 0, None
        for a, b in spans[(dst, ck)]:
            if a >= t - 0.1:
                break
            level = level + 1 if last_end is not None and a - last_end <= DR_RESET else 1
            last_end = b
        since = (t - last_end) if last_end is not None else None
        if since is not None and since > DR_RESET:
            level = 0
        # Features.
        feats = set()
        for c in by_caster.get(dst, []):
            if PRESS_FROM <= c[0] - t <= PRESS_TO and c[2] != spell:
                feats.add(('self', c[2]))
        for a, b, s in buffs[dst]:
            if a <= t + PRESS_TO and b >= t:
                feats.add(('buff', s))
        if True:   # one round per file, so COMBATANT_INFO's teams hold in Solo Shuffle too
            for g, (tm, _spec) in r['players'].items():
                if g != dst and tm == their:
                    for c in by_caster.get(g, []):
                        if PRESS_FROM <= c[0] - t <= PRESS_TO:
                            feats.add(('team', c[2]))
        out.append({'t': t, 'dst': dst, 'spell': spell, 'kind': ck, 'outcome': outcome, 'level': min(level, 2),
                    'since': since, 'feats': feats, 'dst_spec': r['players'][dst][1], 'date': r['date']})
    return out


def all_attempts(rs, spells, kinds=LOCKOUT):
    cmap, kind = control_map(rs, spells, kinds)
    att = []
    for r in rs:
        att.extend(attempts(r, cmap, kind))
    return att, cmap, kind


def feature_table(att, names, cutoff, min_n=20):
    """Each feature's landed count against what the baseline (same spell and DR level, without it) predicts."""
    # The baseline: the same spell at the same DR level on the same target spec, else on any spec.
    strata = collections.defaultdict(lambda: [0, 0])  # key -> [landed, n] over all attempts
    for a in att:
        for k in ((a['spell'], a['level'], a['dst_spec']), (a['spell'], a['level'])):
            s = strata[k]
            s[0] += a['outcome'] == 'landed'
            s[1] += 1
    by_feat = collections.defaultdict(list)
    for a in att:
        for f in a['feats']:
            by_feat[(f[0], names.get(f[1], str(f[1])))].append(a)
    rows = []
    for (where, name), xs in by_feat.items():
        # Deduplicate attempts that carry the feature twice under two ids of one name.
        xs = list({id(a): a for a in xs}.values())
        if len(xs) < min_n:
            continue
        with_s = collections.defaultdict(lambda: [0, 0])
        for a in xs:
            for k in ((a['spell'], a['level'], a['dst_spec']), (a['spell'], a['level'])):
                w = with_s[k]
                w[0] += a['outcome'] == 'landed'
                w[1] += 1

        def summary(sel):
            obs = exp = var = n = 0
            for a in sel:
                for k in ((a['spell'], a['level'], a['dst_spec']), (a['spell'], a['level'])):
                    land_all, n_all = strata[k]
                    land_w, n_w = with_s[k]
                    n_wo = n_all - n_w
                    if n_wo >= 5:
                        break
                else:
                    continue
                p = (land_all - land_w) / n_wo
                obs += a['outcome'] == 'landed'
                exp += p
                var += p * (1 - p)
                n += 1
            z = (obs - exp) / math.sqrt(var) if var > 0 else 0.0
            return n, obs, exp, z

        n, obs, exp, z = summary(xs)
        if n < min_n:
            continue
        n1, o1, e1, _ = summary([a for a in xs if a['date'] < cutoff])
        n2, o2, e2, _ = summary([a for a in xs if a['date'] >= cutoff])
        rows.append((where, name, n, obs, exp, z, n1, o1, e1, n2, o2, e2))
    rows.sort(key=lambda x: x[5])
    return rows


def cmd_answers(args):
    _pos, opts = args
    spells, specs = game_data()
    rs, names, cutoff = rounds(opts)
    att, cmap, kind = all_attempts(rs, spells, str(opts.get('kinds', LOCKOUT)))
    out = collections.Counter(a['outcome'] for a in att)
    print(f'{len(rs)} rounds, {len(att)} control attempts on players by {len(cmap)} spells '
          f'(cutoff {cutoff}: found before, confirmed from then on)')
    print('  outcomes: ' + ', '.join(f'{k} {pct(v, len(att))}' for k, v in out.most_common()))
    write_tsv('control-map.tsv', ['cast_id', 'cast', 'aura_ids', 'kind'],
              [(s, names.get(s, ''), ','.join(map(str, sorted(a))), kind.get(sorted(a)[0], ''))
               for s, a in sorted(cmap.items())])

    rows = feature_table(att, names, cutoff)
    write_tsv('answers.tsv', ['where', 'feature', 'attempts', 'landed', 'expected', 'z',
                              'attempts_before', 'landed_before', 'expected_before',
                              'attempts_after', 'landed_after', 'expected_after'],
              [(w, n, a, o, f'{e:.1f}', f'{z:.1f}', a1, o1, f'{e1:.1f}', a2, o2, f'{e2:.1f}')
               for w, n, a, o, e, z, a1, o1, e1, a2, o2, e2 in rows])
    print('\nPresses and buffs after which control lands least, against the same spell at the same DR level on the same target spec')
    print('without them (z under -3; "where": self = the target pressed it, buff = on the target, team = a teammate pressed it)')
    print(f'  {"where":5} {"feature":32} {"tries":>6} {"landed":>7} {"expected":>9} {"z":>6}   before (landed/exp)   after (landed/exp)')
    for w, n, a, o, e, z, a1, o1, e1, a2, o2, e2 in rows:
        if z > -3:
            break
        print(f'  {w:5} {n[:32]:32} {a:6} {pct(o, a):>7} {pct(e, a):>9} {z:6.1f}   '
              f'{a1:4} {pct(o1, a1):>4}/{pct(e1, a1):>4}       {a2:4} {pct(o2, a2):>4}/{pct(e2, a2):>4}')

    # Per control spell, for the features asked about.
    show = [s.strip() for s in str(opts.get('show', 'Fade,Shadow Word: Death')).split(',') if s.strip()]
    strata = collections.defaultdict(lambda: [0, 0])
    for a in att:
        strata[(a['spell'], a['level'])][0] += a['outcome'] == 'landed'
        strata[(a['spell'], a['level'])][1] += 1
    table = []
    for feat in show:
        print(f'\n{feat}: control by spell when the target pressed it (or had it up), against the same spell without it')
        per = collections.defaultdict(lambda: [0, 0, 0.0, collections.Counter()])
        for a in att:
            if not any(names.get(f[1]) == feat and f[0] in ('self', 'buff') for f in a['feats']):
                continue
            k = (a['spell'], a['level'])
            land_all, n_all = strata[k]
            x = per[a['spell']]
            x[0] += 1
            x[1] += a['outcome'] == 'landed'
            x[3][a['outcome']] += 1
        for spell, (n, land, _e, oc) in sorted(per.items(), key=lambda kv: -kv[1][0]):
            base_l = sum(v[0] for k, v in strata.items() if k[0] == spell)
            base_n = sum(v[1] for k, v in strata.items() if k[0] == spell)
            base_l -= land
            base_n -= n
            if n < 3:
                continue
            rest = ', '.join(f'{k} {v}' for k, v in oc.most_common() if k != 'landed')
            print(f'  {names.get(spell, spell)[:28]:28} {kind.get(sorted(cmap[spell])[0], ""):12} '
                  f'{n:4} tries, landed {pct(land, n):>4}   without: {base_n:5} tries, landed {pct(base_l, base_n):>4}   ({rest})')
            table.append((feat, names.get(spell, spell), kind.get(sorted(cmap[spell])[0], ''), n, land, base_n, base_l, rest))
    write_tsv('answers-by-control.tsv', ['answer', 'control', 'kind', 'tries_with', 'landed_with',
                                         'tries_without', 'landed_without', 'other_outcomes'], table)


def cmd_dr(args):
    """Control landing by DR level and by seconds since the last of its kind ended, to check DR_RESET."""
    _pos, opts = args
    spells, _ = game_data()
    rs, _names, _c = rounds(opts)
    att, _m, _k = all_attempts(rs, spells)
    lv = collections.defaultdict(lambda: [0, 0])
    for a in att:
        lv[a['level']][0] += a['outcome'] == 'landed'
        lv[a['level']][1] += 1
    print('Landed by DR level (0 = fresh, 1 = one before it in the chain, 2 = two or more):')
    for k in sorted(lv):
        print(f'  level {k}: {lv[k][1]:6} tries, landed {pct(*lv[k])}')
    bins = collections.defaultdict(lambda: [0, 0, 0])
    for a in att:
        if a['since'] is None or a['since'] < 0:   # still under the last one: not a reset question
            continue
        b = min(int(a['since'] // 2) * 2, 30)
        bins[b][0] += a['outcome'] == 'landed'
        bins[b][1] += 1
        bins[b][2] += a['outcome'] == 'miss:IMMUNE'
    print('\nBy seconds since the last control of the same kind on that target ended:')
    for b in sorted(bins):
        land, n, imm = bins[b]
        print(f'  {b:2}-{b + 2:2}s {"+" if b == 30 else " "} {n:6} tries, landed {pct(land, n):>4}, immune {pct(imm, n):>4}')


# ---------------------------------------------------------------- ccverify

CC_VERIFY_RATIO = 0.75   # a lockout whose target casts at 3/4 of everyone's usual rate is not locking anything


def cmd_ccverify(args):
    """Check each lockout kind in the spell data against play: under a real stun, silence, disorient or
    incapacitate the target almost never casts. An aura its target keeps casting through is not control
    (Garrote's bleed, 703, carries the Silence of its talent in the spell data). Writes cc-verify.tsv,
    which game_data() then applies to every command and to situations.py."""
    _pos, opts = args
    spells, _ = game_data(raw=True)
    rs, names, _c = rounds(opts)
    lock = {k.strip() for k in LOCKOUT.split(',')}
    stat = collections.defaultdict(lambda: [0, 0.0, 0, []])   # windows, seconds, casts inside, durations
    for r in rs:
        casts = collections.defaultdict(list)
        for t, src, _spell, _dst in r['casts']:
            casts[root(r, src)].append(t)
        for v in casts.values():
            v.sort()
        open_ = {}
        for t, code, _src, dst, spell, buff in sorted(r['auras'], key=lambda a: a[0]):
            if buff or (spells.get(spell) or {}).get('cc_kind') not in lock or dst not in r['players']:
                continue
            if code == 'A':
                open_[(dst, spell)] = t
            elif code == 'R' and (dst, spell) in open_:
                s = open_.pop((dst, spell))
                if t - s <= 0.5:
                    continue
                ts = casts.get(dst, [])
                inside = bisect.bisect_left(ts, t - 0.2) - bisect.bisect_right(ts, s + 0.2)   # not the edges
                st = stat[spell]
                st[0] += 1
                st[1] += t - s
                st[2] += max(inside, 0)
                st[3].append(t - s)
    base = sum(len(r['casts']) for r in rs) / max(sum(r['end'] * len(r['players']) for r in rs), 1)
    rows = []
    for sid, (w, secs, n, ds) in stat.items():
        rate = n / secs if secs else 0.0
        verdict = 'too few' if w < 20 else 'not control' if rate >= CC_VERIFY_RATIO * base else 'control'
        rows.append((sid, names.get(sid, spells[sid]['name']), spells[sid]['cc_kind'], w,
                     round(statistics.median(ds), 1), round(rate, 2), round(base, 2), verdict))
    rows.sort(key=lambda x: -x[5])
    write_tsv('cc-verify.tsv', ['spell_id', 'name', 'kind', 'windows', 'median_s', 'casts_per_s',
                                'everyone_casts_per_s', 'verdict'], rows)
    print(f'{len(rs)} rounds; everyone casts {base:.2f} a second. Casts a second by the target while the aura is on:')
    for x in rows[:12]:
        print(f'  {x[5]:.2f}  {x[1][:30]:30} ({x[0]}) {x[2]:12} {x[3]:5} windows, median {x[4]} s  {x[7]}')
    print(f'  ... {len(rows)} lockout auras, {sum(x[7] == "not control" for x in rows)} not control -> cc-verify.tsv')


# ---------------------------------------------------------------- timing

def cmd_timing(args):
    """How soon before a control lands an answer must be pressed: landing by the gap between the
    target's own press and the cast, optionally split by a buff on the target (--buff=Phase Shift)."""
    _pos, opts = args
    spells, _specs = game_data()
    rs, names, _c = rounds(opts)
    answers = [a.strip() for a in str(opts.get('answer', 'Fade,Shadow Word: Death')).split(',') if a.strip()]
    buff = str(opts.get('buff', '')).strip()
    cmap, kind = control_map(rs, spells, str(opts.get('kinds', LOCKOUT)))
    edges = [(-0.5, 0, 'after'), (0, 0.25, '0-0.25s'), (0.25, 0.5, '0.25-0.5s'), (0.5, 1, '0.5-1s'),
             (1, 1.5, '1-1.5s'), (1.5, 2, '1.5-2s'), (2, 3, '2-3s')]
    res = collections.defaultdict(lambda: [0, 0])
    for r in rs:
        att = attempts(r, cmap, kind)
        by = collections.defaultdict(list)
        for c in r['casts']:
            by[c[1]].append(c)
        for a in att:
            for ans in answers:
                offs = [a['t'] - c[0] for c in by[a['dst']] if names.get(c[2]) == ans and -0.5 <= a['t'] - c[0] <= 3.0]
                if not offs:
                    continue
                o = min(offs)
                label = next(lb for lo, hi, lb in edges if lo <= o < hi or (hi == 3 and o == 3))
                split = ''
                if buff:
                    split = f' with {buff}' if any(f[0] == 'buff' and names.get(f[1]) == buff for f in a['feats']) else f' without {buff}'
                x = res[(ans + split, [e[2] for e in edges].index(label), label)]
                x[0] += a['outcome'] == 'landed'
                x[1] += 1
    print('Control landing on a player by how long before it that player pressed the answer')
    for (ans, _i, label), (land, n) in sorted(res.items()):
        print(f'  {ans[:40]:40} pressed {label:>9} before: {n:5} tries, landed {pct(land, n):>4}')


# ---------------------------------------------------------------- stopped casts

def cmd_stopped(args):
    """Control with a cast time that never finished: which presses by the caster's enemies, during the
    cast, go with it finishing less often than the same spell does otherwise. An answer that makes the
    cast fail leaves no SPELL_CAST_SUCCESS, so `answers` cannot see it; this can. The log's cast start
    names no target, so a press by any enemy of the caster counts."""
    _pos, opts = args
    spells, _specs = game_data()
    rs, names, cutoff = rounds(opts)
    cmap, _kind = control_map(rs, spells, str(opts.get('kinds', LOCKOUT)))
    casts_by = []   # (spell, outcome, feats, date)
    dur = collections.defaultdict(list)
    for r in rs:
        succ = collections.defaultdict(list)
        for c in r['casts']:
            if c[2] in cmap:
                succ[(c[1], c[2])].append(c[0])
        kicked = collections.defaultdict(list)
        for k in r['kicks']:
            kicked[k[2]].append(k[0])
        for t, src, spell in r['starts']:
            if spell not in cmap:
                continue
            ok = [x for x in succ[(src, spell)] if 0 <= x - t <= 4.0]
            if ok:
                dur[spell].append(ok[0] - t)
            casts_by.append((r, t, src, spell, ok[0] if ok else None, any(0 <= x - t <= 4.0 for x in kicked[src])))
    med = {s: statistics.median(v) for s, v in dur.items() if v}
    rows = []
    for r, t, src, spell, done, kick in casts_by:
        if spell not in med:
            continue
        end = done if done is not None else t + med[spell]
        outcome = 'finished' if done is not None else 'kicked' if kick else 'stopped'
        side = team(r, src)
        feats = set()
        for c in r['casts']:
            if t <= c[0] <= end + 0.2 and c[1] in r['players'] and r['players'][c[1]][0] != side:
                feats.add(names.get(c[2], str(c[2])))
        rows.append((spell, outcome, feats, r['date']))
    base = collections.defaultdict(lambda: [0, 0])
    for spell, outcome, _f, _d in rows:
        base[spell][0] += outcome == 'finished'
        base[spell][1] += 1
    oc = collections.Counter(x[1] for x in rows)
    print(f'{len(rows)} cast-time control casts started: ' + ', '.join(f'{k} {pct(v, len(rows))}' for k, v in oc.most_common()))
    by_feat = collections.defaultdict(list)
    for x in rows:
        for f in x[2]:
            by_feat[f].append(x)
    out = []
    for f, xs in by_feat.items():
        if len(xs) < 20:
            continue
        w = collections.defaultdict(lambda: [0, 0])
        for spell, outcome, _f, _d in xs:
            w[spell][0] += outcome == 'finished'
            w[spell][1] += 1

        def summary(sel):
            obs = exp = var = n = 0
            for spell, outcome, _f, _d in sel:
                n_wo = base[spell][1] - w[spell][1]
                if n_wo < 5:
                    continue
                p = (base[spell][0] - w[spell][0]) / n_wo
                obs += outcome == 'finished'
                exp += p
                var += p * (1 - p)
                n += 1
            return n, obs, exp, ((obs - exp) / math.sqrt(var) if var else 0.0)

        n, obs, exp, z = summary(xs)
        n1, o1, e1, _ = summary([x for x in xs if x[3] < cutoff])
        n2, o2, e2, _ = summary([x for x in xs if x[3] >= cutoff])
        out.append((f, n, obs, exp, z, n1, o1, e1, n2, o2, e2))
    out.sort(key=lambda x: x[4])
    write_tsv('stopped.tsv', ['enemy_press', 'casts', 'finished', 'expected', 'z', 'casts_before', 'finished_before',
                              'expected_before', 'casts_after', 'finished_after', 'expected_after'],
              [(f, n, o, f'{e:.1f}', f'{z:.1f}', n1, o1, f'{e1:.1f}', n2, o2, f'{e2:.1f}') for f, n, o, e, z, n1, o1, e1, n2, o2, e2 in out])
    show = {s.strip() for s in str(opts.get('show', 'Shadow Word: Death,Fade,Grounding Totem')).split(',')}
    print(f'\nPresses by the caster\'s enemies during the cast, with the cast finishing least often (cutoff {cutoff})')
    print(f'  {"press":32} {"casts":>6} {"finished":>9} {"expected":>9} {"z":>6}   before        after')
    for f, n, o, e, z, n1, o1, e1, n2, o2, e2 in out:
        if z <= -4 or f in show:
            print(f'  {f[:32]:32} {n:6} {pct(o, n):>9} {pct(e, n):>9} {z:6.1f}   {pct(o1, n1):>4}/{pct(e1, n1):>4}   {pct(o2, n2):>4}/{pct(e2, n2):>4}')


# ---------------------------------------------------------------- cooldowns

def cmd_cooldowns(args):
    _pos, opts = args
    spells, specs = game_data()
    rs, names, _c = rounds(opts)
    want = {s.strip().lower() for s in str(opts.get('spell', '')).split(',') if s.strip()}
    spec_f = str(opts.get('spec', '')).lower()
    gaps = collections.defaultdict(list)
    casts = collections.Counter()
    ids = collections.defaultdict(set)
    who = collections.defaultdict(set)
    for r in rs:
        per = collections.defaultdict(list)
        for t, src, spell, _dst in r['casts']:
            if src in r['players']:
                per[(src, names.get(spell, str(spell)))].append((t, spell))
        for (src, name), ts in per.items():
            spec = specs.get(r['players'][src][1], str(r['players'][src][1]))
            key = (spec, name)
            ts.sort()
            last = None
            for t, spell in ts:
                if last is not None and t - last < 0.3:
                    continue   # one press logged twice
                casts[key] += 1
                ids[key].add(spell)
                if last is not None:
                    gaps[key].append(t - last)
                last = t
            who[key].add(src)
    rows = []
    for key, g in gaps.items():
        if len(g) < 20:
            continue
        g.sort()
        q = lambda f: g[min(len(g) - 1, int(f * len(g)))]
        data = next((spells[i] for i in sorted(ids[key]) if i in spells and spells[i]['cooldown']), None)
        cd = float(data['cooldown']) if data and data['cooldown'] else None
        ch = data['charges'] if data else ''
        below = sum(1 for x in g if cd and x < 0.9 * cd)
        # A press can log several cast lines (The Hunt's charge and impact, a channel's ticks), which makes
        # p5 the gap between lines. No two real presses of a 15 s+ one-charge cooldown come within 10 s,
        # so p5 of the gaps of 10 s or more is the cooldown measure for those (situations.py uses it).
        long = [x for x in g if x >= 10]
        p5_long = f'{long[min(len(long) - 1, int(0.05 * len(long)))]:.1f}' if len(long) >= 20 else ''
        rows.append((key[0], key[1], ','.join(map(str, sorted(ids[key]))), casts[key], len(who[key]), len(g),
                     f'{g[0]:.1f}', f'{q(0.05):.1f}', f'{q(0.10):.1f}', f'{q(0.25):.1f}', f'{q(0.5):.1f}',
                     f'{cd:g}' if cd else '', ch, pct(below, len(g)) if cd else '', p5_long))
    rows.sort()
    write_tsv('cooldowns.tsv', ['spec', 'spell', 'ids', 'casts', 'players', 'gaps', 'min', 'p5', 'p10', 'p25',
                                'median', 'data_cooldown', 'data_charges', 'gaps_under_90pct_of_data',
                                'p5_of_gaps_over_10s'], rows)
    print(f'cooldowns.tsv: {len(rows)} spec/spell pairs with 20+ gaps between presses')
    if want or spec_f:
        print(f'  {"spec":14} {"spell":28} {"casts":>6} {"gaps":>5} {"min":>5} {"p5":>5} {"p10":>5} {"p25":>5} {"med":>5}  data cd/charges  under data')
        for x in rows:
            if (not want or x[1].lower() in want) and (not spec_f or x[0].lower() == spec_f):
                print(f'  {x[0][:14]:14} {x[1][:28]:28} {x[3]:6} {x[5]:5} {x[6]:>5} {x[7]:>5} {x[8]:>5} {x[9]:>5} {x[10]:>5}  {x[11]:>6} {x[12] or "-":>3}       {x[13]}')


# ---------------------------------------------------------------- around

def cmd_around(args):
    pos, opts = args
    if not pos:
        sys.exit('around needs an anchor spell name')
    anchor = pos[0].lower()
    spells, specs = game_data()
    rs, names, cutoff = rounds(opts)
    W = float(opts.get('window', 15))
    spec_f = str(opts.get('spec', '')).lower()
    tspec_f = str(opts.get('target-spec', '')).lower()
    pair = str(opts.get('pair', '')).lower()
    spec_of = lambda r, g: specs.get(r['players'][g][1], '?') if g in r['players'] else '?'

    n_anchor = 0
    gaps = []
    groups = {'own': collections.defaultdict(list), 'target': collections.defaultdict(list),
              'team': collections.defaultdict(list)}
    rate = {'own': collections.Counter(), 'target': collections.Counter(), 'team': collections.Counter()}
    time_in = {'own': 0.0, 'target': 0.0, 'team': collections.Counter()}
    n_with = {'own': 0, 'target': 0, 'team': collections.Counter()}
    applied = {'enemy': collections.defaultdict(list), 'ally': collections.defaultdict(list)}
    # A press within PAIR seconds of the same player's last one is the second of a pair (Deep Breath
    # goes out in twos); what each puts on enemies is shown apart.
    PAIR = float(opts.get('pair-gap', 20))
    by_order = {'first': collections.defaultdict(list), 'second': collections.defaultdict(list)}
    n_order = collections.Counter()
    pair_off = []
    for r in rs:
        by = collections.defaultdict(list)
        for c in r['casts']:
            if c[1] in r['players']:
                by[c[1]].append(c)
        for p, cs in by.items():
            if spec_f and spec_of(r, p).lower() != spec_f:
                continue
            mine = [c for c in cs if names.get(c[2], '').lower() == anchor]
            if not mine:
                continue
            kept = []
            for c in mine:
                if kept and c[0] - kept[-1][0] < 0.3:
                    continue
                kept.append(c)
            for a, b in zip(kept, kept[1:]):
                gaps.append(b[0] - a[0])
            dur = max(r['end'], 1.0)
            mates = [g for g, (tm, _s) in r['players'].items() if tm == r['players'][p][0] and g != p]
            prev = None
            for c in kept:
                t, _src, _spell, dst = c
                order = 'second' if prev is not None and t - prev <= PAIR else 'first'
                prev = t
                tgt = dst if dst in r['players'] and dst != p and r['players'][dst][0] == r['players'][p][0] else None
                if tspec_f and (tgt is None or spec_of(r, tgt).lower() != tspec_f):
                    continue
                n_anchor += 1
                sets = [('own', p, cs)]
                if tgt:
                    sets.append(('target', tgt, by.get(tgt, [])))
                for g in mates:
                    if g != tgt:
                        sets.append(('team', g, by.get(g, [])))
                for grp, g, gc in sets:
                    label = names.get(0, '')
                    seen = {}
                    for x in gc:
                        off = x[0] - t
                        if -W <= off <= W and not (grp == 'own' and x is c):
                            nm = names.get(x[2], str(x[2]))
                            key = nm if grp != 'team' else f'{spec_of(r, g)}: {nm}'
                            if key not in seen or abs(off) < abs(seen[key]):
                                seen[key] = off
                    for key, off in seen.items():
                        groups[grp][key].append(off)
                    # Baseline: this player's presses of each spell per second over the round.
                    for x in gc:
                        nm = names.get(x[2], str(x[2]))
                        key = nm if grp != 'team' else f'{spec_of(r, g)}: {nm}'
                        rate[grp][key] += 1 / dur
                    if grp == 'team':
                        n_with['team'][spec_of(r, g)] += 1
                    else:
                        n_with[grp] += 1
                    if pair and grp == ('target' if tgt else 'own'):
                        offs = [x[0] - t for x in gc if names.get(x[2], '').lower() == pair and abs(x[0] - t) <= 30]
                        if offs:
                            pair_off.append((min(offs, key=abs), r['date'] >= cutoff))
                        else:
                            pair_off.append((None, r['date'] >= cutoff))
                n_order[order] += 1
                for a in r['auras']:
                    if a[1] == 'A' and 0 <= a[0] - t <= 3 and root(r, a[2]) == p and a[3] in r['players']:
                        side = 'enemy' if r['players'][a[3]][0] != r['players'][p][0] else 'ally'
                        applied[side][names.get(a[4], str(a[4]))].append(a[0] - t)
                        if side == 'enemy':
                            by_order[order][names.get(a[4], str(a[4]))].append(a[0] - t)
    print(f'{anchor}: {n_anchor} presses' + (f' by {spec_f}' if spec_f else '') + (f' on a {tspec_f}' if tspec_f else ''))
    if not n_anchor:
        return
    if gaps:
        hist = collections.Counter(min(int(g), 60) for g in gaps)
        print('  gap to the same player\'s next press (s): ' + ', '.join(f'{k}{"+" if k == 60 else ""}:{v}' for k, v in sorted(hist.items()) if v >= max(2, len(gaps) // 50)))
    for side in ('enemy', 'ally'):
        xs = sorted(applied[side].items(), key=lambda kv: -len(kv[1]))[:10]
        if xs:
            print(f'  auras the presser put on {side} players in the 3 s after: ' + '; '.join(
                f'{k} {pct(len(v), n_anchor)} (+{statistics.median(v):.1f}s)' for k, v in xs))
    if n_order['second']:
        for order in ('first', 'second'):
            xs = sorted(by_order[order].items(), key=lambda kv: -len(kv[1]))[:6]
            print(f'  {order} of a pair ({n_order[order]} presses), on enemies in the 3 s after: ' + '; '.join(
                f'{k} {len(v) / n_order[order]:.2f} per press (+{statistics.median(v):.1f}s)' for k, v in xs))
    for grp, title in (('own', 'the presser\'s own casts'), ('target', 'the target\'s casts'), ('team', 'teammates\' casts')):
        if not groups[grp]:
            continue
        base_n = n_with[grp] if grp != 'team' else None
        rows = []
        for key, offs in groups[grp].items():
            n = base_n if base_n is not None else n_with['team'][key.split(': ')[0]]
            if not n or len(offs) < max(5, 0.1 * n):
                continue
            # rate[] summed per-anchor round rates; average it per anchor for the chance of a press in 2W seconds.
            r_per = rate[grp][key] / n
            expect = 1 - math.exp(-r_per * 2 * W)
            share = len(offs) / n
            rows.append((share / expect if expect else 0, key, share, expect, statistics.median(offs), n))
        rows.sort(key=lambda x: -x[2])
        print(f'\n  {title} within {W:g} s (share of presses with it near, against chance; median offset)')
        for lift, key, share, expect, med, n in rows[:18]:
            print(f'    {key[:40]:40} {share * 100:4.0f}%  chance {expect * 100:4.0f}%  x{lift:4.1f}  {med:+5.1f}s  (of {n})')
    if pair:
        found = [o for o, _ in pair_off if o is not None]
        print(f'\n  nearest {pair} (within 30 s): {len(found)} of {len(pair_off)} presses')
        bins = collections.Counter(int(math.floor(o / 2) * 2) for o in found)
        print('    offset (2 s bins): ' + ', '.join(f'{k:+d}:{v}' for k, v in sorted(bins.items())))


def main():
    if len(sys.argv) < 2:
        print(__doc__)
        return
    cmd, args = sys.argv[1], parse_args(sys.argv[2:])
    {'extract': cmd_extract, 'answers': cmd_answers, 'cooldowns': cmd_cooldowns, 'around': cmd_around,
     'dr': cmd_dr, 'stopped': cmd_stopped, 'timing': cmd_timing, 'ccverify': cmd_ccverify}[cmd](args)


if __name__ == '__main__':
    main()
