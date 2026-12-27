"""
Control the app does not recognise (2026-12-28): auras in the raw logs that share a crowd control's name but
whose id the spell data does not tag, with how often the target casts through each. Under about 0.42 casts a
second it locks its target out (free players cast 0.87), and belongs in
data/arena-logs/spell-classification/control-auras.json; above it, it only shares the name (Rake's bleed).

  python tools/match-review/ccvariants.py      (after mechanics.py extract and mechanics-export.php)
"""
import sys,collections,csv,bisect;sys.path.insert(0,'tools/match-review')
import mechanics as M
sp={r['spell_id']:r for r in csv.DictReader(open(M.OUT+'/spells.tsv',encoding='utf8'),delimiter='\t')}
L={'Stun','Silence','Disorient','Incapacitate'}
kind={};
for r in sp.values():
    if r['cc_kind']:kind.setdefault(r['name'],set()).add(r['cc_kind'])
for r in M.load_cache().values():
    for i,n in r['names'].items():
        q=sp.get(str(i))
        if q and q['cc_kind']:kind.setdefault(n,set()).add(q['cc_kind'])
st=collections.defaultdict(lambda:[0,0.0,0,collections.Counter()]);dur=collections.defaultdict(list)
for r in M.load_cache().values():
    nm={str(k):v for k,v in r['names'].items()};cs=collections.defaultdict(list)
    for x in r['casts']:cs[x[1]].append(x[0])
    team={g:(p.get('team') if isinstance(p,dict) else p) for g,p in r['players'].items()}
    op={}
    for x in sorted(r['auras'],key=lambda x:x[0]):
        t,c,s,d,i,buff=x[:6];i=str(i);n=nm.get(i)
        if n not in kind or not d.startswith('Player-') or s==d:continue
        k=(i,d,s)
        if c=='A':op[k]=t
        elif c=='R' and k in op:
            f=op.pop(k);z=st[(n,i)];z[0]+=1;z[1]+=t-f;v=cs[d];z[2]+=bisect.bisect_left(v,t-.05)-bisect.bisect_right(v,f+.15);dur[(n,i)].append(t-f)
out=[]
for (n,i),(c,s,k,_) in st.items():
    listed=bool((sp.get(i) or {}).get('cc_kind'))
    out.append((listed,n,i,c,sorted(dur[(n,i)])[c//2],k/max(s,.1),kind[n]))
print('UNLISTED ids sharing a control name (count, median s, casts/s while on; free players cast ~0.87/s, locked <=0.42)')
for o in sorted([o for o in out if not o[0] and o[5]<=.42 and o[2+2]>=.3],key=lambda o:(-o[3])):print(f'  {o[1]:26s}{o[2]:>8s} n{o[3]:5d} {o[4]:5.1f}s {o[5]:.2f}/s {o[6]}')
print('listed for scale');[print(f'  {o[1]:26s}{o[2]:>8s} n{o[3]:5d} {o[4]:5.1f}s {o[5]:.2f}/s') for o in out if o[0] and o[1] in('Polymorph','Hex')]
