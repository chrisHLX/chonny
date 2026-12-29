{{--
    One game's card for the MindCollector Logs desktop app (tools/log-manager), built by
    GameCardService. Shown in the app (WebView2) and on the site; the layout uses grid and flex since
    2026-10-29 (desktop.partials.styles). Colours are the site's tokens written out (tailwind.config.js).
--}}
<!doctype html>
<html>
<head>
<meta charset="utf-8">
<meta http-equiv="X-UA-Compatible" content="IE=edge">
{{-- A phone renders a page with no viewport at ~980px and scales it down, which inside /wow/coach's frame
     made every number too small to read. IE11 in the desktop app ignores this tag. --}}
<meta name="viewport" content="width=device-width, initial-scale=1">
@include('desktop.partials.styles')
@include('desktop.partials.plays-styles')
<script>
    // Tabs. The app reads the open tab from the title and opens the same one on the next card.
    function showTab(name) {
        var tabs = document.getElementsByClassName('tab'), found = false, i;
        for (i = 0; i < tabs.length; i++) { if (tabs[i].id === 't-' + name) { found = true; } }
        if (!found && tabs.length) { name = tabs[0].id.substring(2); }
        for (i = 0; i < tabs.length; i++) {
            var id = tabs[i].id.substring(2), b = document.getElementById('b-' + id);
            tabs[i].style.display = id === name ? '' : 'none';
            if (b) { b.className = id === name ? 'on' : ''; }
        }
        document.title = 'tab:' + name;
    }
    // What gets used (2026-12-02): the card says when it's opened, which tab is pressed and when the
    // timeline is opened (TrackController::card), in the app and on the site. Only the player's own
    // card carries its game; a pooled card, a card read from disk and IE11 send nothing.
    var CARD_GAME = @json($g['lobby'] ?? null);
    function seen(what, tab) {
        try {
            if (!CARD_GAME || !navigator.sendBeacon || location.protocol === 'file:') { return; }
            navigator.sendBeacon('/api/coach/seen', new URLSearchParams({ lobby: CARD_GAME, what: what, tab: tab || '' }));
        } catch (e) { }
    }
    // A tab pressed: shown, and counted. showTab alone is the app reopening the last tab, not a press.
    function clickTab(name) { showTab(name); seen('tab', name); }
    // The Kill targets box: your team's goes or the enemy's. A shuffle has one box a round.
    function ktShow(link, side) {
        var box = link.closest('.kt'), sides = box.querySelectorAll('.kt-side'), seg = link.parentNode.children, i;
        for (i = 0; i < sides.length; i++) { sides[i].style.display = sides[i].getAttribute('data-side') === side ? '' : 'none'; }
        for (i = 0; i < seg.length; i++) { seg[i].className = seg[i] === link ? 'on' : ''; }
    }
    // The death chart: the whole go or its last ten seconds, every lane moving together.
    function dtZoom(link, z) {
        var dt = link.closest('.dt'), seg = link.parentNode.children, i;
        dt.style.setProperty('--z', z);
        dt.classList.toggle('zoomed', z > 1);
        for (i = 0; i < seg.length; i++) { seg[i].className = seg[i] === link ? 'on' : ''; }
    }
    // One tip for everything drawn: a hit, a span, a kit icon. A tap reaches it as a hover does.
    document.addEventListener('mouseover', function (e) {
        var el = e.target.closest ? e.target.closest('[data-tip]') : null, tip = document.getElementById('dt-tip');
        if (!el) { if (tip) { tip.style.display = 'none'; } return; }
        if (!tip) { tip = document.createElement('div'); tip.id = 'dt-tip'; document.body.appendChild(tip); }
        tip.textContent = el.getAttribute('data-tip');
        tip.style.display = 'block';
        var r = el.getBoundingClientRect(), w = tip.offsetWidth, h = tip.offsetHeight;
        tip.style.left = Math.max(6, Math.min(window.innerWidth - w - 6, r.left + r.width / 2 - w / 2)) + 'px';
        tip.style.top = (r.top - h - 8 < 4 ? r.bottom + 8 : r.top - h - 8) + 'px';
    });
</script>
</head>
{{-- Improve opens first (2026-12-29, Chriso): few players pressed a tab, so the one worth reading is the one
     already open. A game with nothing in it for Improve, and a pooled card, open on the Summary. --}}
@php $opens = empty($g['pool']) && (! empty($g['plays']) || ! empty($g['moments'])) ? 'moments' : 'summary'; @endphp
<body onload="showTab('{{ $opens }}'); seen('open')">

{{-- ============================== header. A game (2026-10-30, Chriso: "the first thing you see is actually
     the layout of the red box"): one line with the result, both MMRs, how hard it was and the buttons, then
     both teams side by side, each player with their Gladiator seasons, exp and title. Before, a line-up
     and an Opponents box said the same as the teams panel further down. A Solo Shuffle keeps your line-up
     and its record, its opponents changing every round. --}}
@php
    $lineup = $g['kind'] === 'game' ? $g['teams']['us'] : array_values(array_filter($g['roster'], fn ($p) => $p['you']));
    $lead = collect($lineup)->firstWhere('you', true) ?? ($lineup[0] ?? null);
    $hasButtons = ! empty($g['watch']) || ! empty($g['youtube']);
@endphp
<div class="head {{ $g['won'] ? 'head-won' : 'head-lost' }}">
<div class="hero">
    <div class="hero-main">
        @if ($lead && $lead['icon'])<img loading="lazy" class="hero-ic" src="{{ $lead['icon'] }}" alt="">@endif
        <div style="min-width: 0">
            <div class="eyebrow">{{ $g['playedAt'] }}@if ($g['kind'] === 'game') &nbsp;&middot;&nbsp; {{ $g['duration'] }}@endif</div>
            <div style="margin-top: 2px">
                <span class="title">{{ $g['bracket'] }}</span>
                @if ($g['kind'] === 'shuffle')
                    <span class="chip {{ $g['won'] ? 'won' : 'lost' }}">{{ $g['record'][0] }}-{{ $g['record'][1] }}</span>
                @else
                    <span class="chip {{ $g['won'] ? 'won' : 'lost' }}">{{ $g['won'] ? 'WON' : 'LOST' }}</span>
                @endif
                @if ($g['kind'] === 'game' && (($g['mmr']['us'] ?? null) || ($g['mmr']['them'] ?? null)))
                    <span class="big">{{ $g['mmr']['us'] ?? '?' }} <span class="small muted" style="font-weight: 400; letter-spacing: 0">vs</span> {{ $g['mmr']['them'] ?? '?' }}<span class="small muted" style="font-weight: 400; letter-spacing: 0">MMR</span></span>
                @endif
            </div>
            @if ($g['kind'] === 'game' && ! empty($g['difficulty']))
                <div class="small" style="margin-top: 6px"><span class="chip {{ $g['difficulty']['tone'] }}">{{ $g['difficulty']['label'] }}</span> <span class="muted">&nbsp;{{ $g['difficulty']['text'] }}</span></div>
            @endif
            @if ($g['kind'] === 'shuffle' && $lineup)
                <div class="lineup">
                    @foreach ($lineup as $p)
                        <span class="p">@if ($p['icon'])<img loading="lazy" src="{{ $p['icon'] }}" alt="">@endif<span class="name" style="color: {{ $p['color'] }}">{{ $p['name'] }}</span>@if ($p['you'])<span class="you">YOU</span>@endif @if ($p['spec'] !== $p['name'])<span class="muted">&nbsp;{{ $p['spec'] }}</span>@endif</span>
                    @endforeach
                </div>
            @endif
            @if (! empty($g['pool']))
                {{-- The website's comp board (GameCardService::pooled()): someone else's game, no one named. --}}
                <div class="small muted" style="margin-top: 6px">Read as <b style="color: #FFFFFF">{{ $g['pool']['us'] }}</b>, against {{ $g['pool']['them'] }}: "your team" is {{ $g['pool']['us'] }}. No player is named.</div>
            @endif
        </div>
    </div>
    @if ($g['kind'] === 'shuffle' || $hasButtons)
        <div class="hero-side">
            @if ($g['kind'] === 'shuffle')
                <div class="opp">
                    <div class="k">Solo Shuffle</div>
                    <div class="v">{{ $g['record'][0] }} won, {{ $g['record'][1] }} lost</div>
                </div>
            @endif
            @if ($hasButtons)
                <div class="actions">
                    @if (! empty($g['watch']))
                        <a class="primary" href="{{ $g['watch'] }}" onclick="seen('timeline')">@include('desktop.partials.icon', ['n' => 'play']) {{ ! empty($g['youtube']) ? 'Watch the video' : 'Replay' }}</a>
                    @endif
                    @if (! empty($g['youtube']))
                        {{-- Uploaded from the app (2026-10-28): the Watch button plays it with the timeline under it,
                             and its public page (VideoController, names hidden) is the one to send to people. --}}
                        <a class="plain" href="https://mindcollector.com/wow/videos/{{ $g['youtube'] }}" target="_blank" rel="noopener">Page to share &#8599;</a>
                        <a class="plain" href="https://youtu.be/{{ $g['youtube'] }}" target="_blank" rel="noopener">YouTube &#8599;</a>
                    @endif
                </div>
            @endif
        </div>
    @endif
</div>
@if ($g['kind'] === 'game')
    {{-- Both teams, yours first: each player's Gladiator seasons, exp and title (2026-10-30, Chriso: "the
         glad xp of the opponents needs to be one of the primary things people see"). --}}
    <div class="grid2 head-teams">
        @foreach (['us' => 'Your team', 'them' => 'Enemy team'] as $side => $title)
            <div class="card">
                <div class="kicker">@include('desktop.partials.icon', ['n' => 'users']){{ $title }} <span style="text-transform: none; letter-spacing: 0; font-weight: 400">&nbsp;&middot; {{ $g['glad'][$side] }} Gladiator season{{ $g['glad'][$side] === 1 ? '' : 's' }}@if ($g['mmr'][$side] ?? null) &middot; {{ $g['mmr'][$side] }} MMR @endif</span></div>
                @include('desktop.partials.roster', ['players' => $g['teams'][$side], 'showCc' => true])
            </div>
        @endforeach
    </div>
@endif
</div>

@if ($g['kind'] === 'game')

    @php $noteCount = count($g['notes']) + count($g['gameNotes']); @endphp
    <div class="tabs">
        {{-- Basics, Improve and Notes are about the uploader's own play: not on a pooled card. --}}
        @if (empty($g['pool']))<a id="b-moments" onclick="clickTab('moments')">Improve</a>@endif
        <a id="b-summary" onclick="clickTab('summary')">Summary</a>
        @if (empty($g['pool']))<a id="b-basics" onclick="clickTab('basics')">Basics</a>@endif
        <a id="b-damage" onclick="clickTab('damage')">Damage &amp; healing</a>
        <a id="b-numbers" onclick="clickTab('numbers')">Numbers</a>
        @if (! empty($g['map']))<a id="b-map" onclick="clickTab('map')">Map</a>@endif
        @if (empty($g['pool']))<a id="b-notes" onclick="clickTab('notes')">Notes @if ($noteCount)<span class="cnt">{{ $noteCount }}</span>@endif</a>@endif
    </div>

    <div class="tab" id="t-summary">
    {{-- The Summary as panels (2026-10-29, the dashboard layout): how it ended and the numbers first, the
         teams, the game on one line of time, then every death in full. Every figure is one the other
         tabs already show; this is where the eye lands. --}}
    @php $first = $g['deaths'][0] ?? null; @endphp
    <div class="grid2 lead">
        <div class="card headline">
            <div class="kicker">@include('desktop.partials.icon', ['n' => 'skull'])How it ended</div>
            @if ($first)
                <div class="t"><span style="color: {{ $first['color'] }}">{{ $first['name'] }}</span> died at {{ $first['clock'] }}</div>
                <div class="line small">
                    @if ($first['killingBlow'])Killing blow @if ($first['killingBlow']['icon'])<img loading="lazy" class="spell-ic" src="{{ $first['killingBlow']['icon'] }}" alt="">@endif<b style="color: #FFFFFF">{{ $first['killingBlow']['spell'] }}</b>. @endif
                    @if ($first['healer']){{ $first['healer']['whose'] }} <span class="chip {{ $first['healer']['tone'] }}">{{ $first['healer']['label'] }}</span>, {{ lcfirst($first['healer']['medallion']) }}. @endif
                    @if ($first['goStartedAgo'] !== null){{ $first['goWhose'] }} go had been running {{ $first['goStartedAgo'] }}s.@endif
                </div>
                <div class="line"><a href="#deaths" onclick="document.getElementById('deaths').scrollIntoView(); return false">Read {{ count($g['deaths']) === 1 ? 'the death' : 'every death' }} &#8595;</a></div>
            @else
                <div class="t">No one died</div>
                <div class="line small">The game ended another way.</div>
            @endif
        </div>
        <div class="card">
            <div class="kicker">@include('desktop.partials.icon', ['n' => 'chart'])The game in numbers</div>
            <div class="tiles">
                @foreach ($g['tiles'] ?? [] as $t)
                    <div class="tile">
                        <div class="k">@include('desktop.partials.icon', ['n' => $t['icon']]){{ $t['label'] }}</div>
                        <div class="v">{{ $t['value'] }}</div>
                        @if ($t['sub'])<div class="s">{{ $t['sub'] }}</div>@endif
                    </div>
                @endforeach
            </div>
        </div>
    </div>

    @if (! empty($g['killTargets']))
        <div class="card kt-card">@include('desktop.partials.kill-targets', ['kt' => $g['killTargets']] + (empty($g['pool']) ? [] : ['teams' => $g['pool']]))</div>
    @endif

    {{-- ============================== the game on one line of time, and the checks beside it, with what
         broke crowd control under them: Key events runs long and Checks stops short (Chriso, 2026-11-02). --}}
    <div class="grid2 top">
        {{-- A pooled card has no Checks, so Key events takes the row unless something broke crowd control. --}}
        <div class="card" @if (! empty($g['pool']) && empty($g['ccBreaks'])) style="grid-column: 1 / -1" @endif>
            <div class="kicker">@include('desktop.partials.icon', ['n' => 'clock'])Key events</div>
            <div class="events">
                @forelse ($g['events'] ?? [] as $e)
                    <div class="ev {{ $e['kind'] }} {{ $e['ours'] ? 'ours' : 'theirs' }}">
                        <span class="t">{{ $e['clock'] }}</span>
                        <span class="dot">@if ($e['icon'])<img loading="lazy" src="{{ $e['icon'] }}" alt="">@else @include('desktop.partials.icon', ['n' => ['go' => 'swords', 'kill' => 'swords', 'death' => 'skull', 'end' => 'trophy', 'medallion' => 'shield'][$e['kind']] ?? 'bolt'])@endif</span>
                        <span class="x">{{ $e['text'] }}</span>
                    </div>
                @empty
                    <div class="small muted">Nothing measured for this game.</div>
                @endforelse
            </div>
        </div>
        @if (empty($g['pool']))
            <div class="side-stack">
                <div class="card">
                    <div class="kicker">@include('desktop.partials.icon', ['n' => 'target'])Checks <span style="text-transform: none; letter-spacing: 0; font-weight: 400">&nbsp;&middot; what the log shows by itself, for your team</span></div>
                    @include('desktop.partials.checks', ['checks' => $g['checks']])
                </div>
                @if (! empty($g['ccBreaks']))
                    <div class="card">@include('desktop.partials.cc-breaks', ['cb' => $g['ccBreaks']])</div>
                @endif
            </div>
        @elseif (! empty($g['ccBreaks']))
            <div class="side-stack">
                <div class="card">@include('desktop.partials.cc-breaks', ['cb' => $g['ccBreaks'], 'teams' => $g['pool']])</div>
            </div>
        @endif
    </div>

    {{-- ============================== deaths --}}
    <div class="section" id="deaths">
        <div class="label">@include('desktop.partials.icon', ['n' => 'skull']){{ count($g['deaths']) === 1 ? 'The death' : 'Every death' }}</div>
        @forelse ($g['deaths'] as $d)
            <div class="box death">@include('desktop.partials.death', ['d' => $d])</div>
        @empty
            <div class="box muted">No one died; the game ended another way.</div>
        @endforelse
    </div>
    </div>

    @if (empty($g['pool']))
    <div class="tab" id="t-basics">
        @include('desktop.partials.basics', ['b' => $g['basics'] ?? null])
    </div>

    <div class="tab" id="t-moments">
        @include('desktop.partials.game-plays', ['p' => $g['plays'] ?? null, 'watch' => $g['watch'] ?? null, 'm' => $g['moments'] ?? null])
    </div>
    @endif

    <div class="tab" id="t-damage">
        @include('desktop.partials.breakdown', ['b' => $g['breakdown']])
    </div>

    @if (! empty($g['map']))
    <div class="tab" id="t-map">
        @include('desktop.partials.map', ['map' => $g['map']])
    </div>
    @endif

    <div class="tab" id="t-numbers">
    {{-- ============================== stats --}}
    <div class="section">
        <div class="label">The game in numbers</div>
        <div class="box">
            <table class="stats">
                <tr><td class="small muted"></td><td class="n small muted">You</td><td class="n small muted">Enemy</td></tr>
                @foreach ($g['stats'] as [$label, $us, $them, $moreIsBetter])
                    @php
                        // Green where you came out ahead, red where they did; neutral rows stay plain.
                        $usClass = '';
                        if ($moreIsBetter !== null && $us !== $them) {
                            $usClass = ($moreIsBetter ? $us > $them : $us < $them) ? 'better' : 'worse';
                        }
                    @endphp
                    <tr><td>{{ $label }}</td><td class="n {{ $usClass }}">{{ $us }}</td><td class="n">{{ $them }}</td></tr>
                @endforeach
            </table>
        </div>
    </div>

    @if ($g['look'] !== null)
        <div class="section">
            <div class="label">Worth a look <span class="aside">estimated from the log</span></div>
            <div class="box">@include('desktop.partials.look', ['items' => $g['look']])</div>
        </div>
    @endif

    </div>

    @if (empty($g['pool']))
    <div class="tab" id="t-notes">
        @include('desktop.partials.game-notes', ['notes' => $g['gameNotes']])
        @include('desktop.partials.notes', ['notes' => $g['notes']])
    </div>
    @endif

@else

    {{-- ============================== a shuffle lobby --}}
    @php $noteCount = count($g['gameNotes']) + collect($g['rounds'])->sum(fn ($r) => count($r['notes'])); @endphp
    <div class="tabs">
        <a id="b-moments" onclick="clickTab('moments')">Improve</a>
        <a id="b-summary" onclick="clickTab('summary')">Rounds</a>
        <a id="b-basics" onclick="clickTab('basics')">Basics</a>
        <a id="b-damage" onclick="clickTab('damage')">Damage &amp; healing</a>
        @if (collect($g['rounds'])->contains(fn ($r) => ! empty($r['map'])))<a id="b-map" onclick="clickTab('map')">Map</a>@endif
        <a id="b-notes" onclick="clickTab('notes')">Notes @if ($noteCount)<span class="cnt">{{ $noteCount }}</span>@endif</a>
    </div>

    @if (collect($g['rounds'])->contains(fn ($r) => ! empty($r['map'])))
    <div class="tab" id="t-map">
        <div class="tabs" style="margin-top:0">
            @foreach ($g['rounds'] as $r)
                <a id="mr-{{ $r['n'] }}" onclick="mapRound({{ $r['n'] }})" class="{{ $loop->first ? 'on' : '' }}">Round {{ $r['n'] }} {!! $r['won'] ? '<span style="color:#48bb78">won</span>' : '<span style="color:#e05252">lost</span>' !!}</a>
            @endforeach
        </div>
        @foreach ($g['rounds'] as $r)
            <div class="map-round" id="map-round-{{ $r['n'] }}" style="{{ $loop->first ? '' : 'display:none' }}">
                @include('desktop.partials.map', ['map' => $r['map']])
            </div>
        @endforeach
        <script>
            function mapRound(n) {
                document.querySelectorAll('.map-round').forEach(function (el) { el.style.display = el.id === 'map-round-' + n ? '' : 'none'; });
                document.querySelectorAll('[id^="mr-"]').forEach(function (el) { el.className = el.id === 'mr-' + n ? 'on' : ''; });
            }
        </script>
    </div>
    @endif

    <div class="tab" id="t-summary">
    <div class="label">Players <span class="aside">teams are re-dealt every round</span></div>
    <div class="box">
        <table class="teams"><tr>
            @foreach (array_chunk($g['roster'], 3) as $i => $half)
                <td class="col {{ $i === 0 ? 'left' : 'right' }}">@include('desktop.partials.roster', ['players' => $half, 'showCc' => false])</td>
            @endforeach
        </tr></table>
    </div>

    @foreach ($g['rounds'] as $r)
        <div class="box round">
            <div class="rh">
                <b>Round {{ $r['n'] }}</b>
                <span class="chip {{ $r['won'] ? 'won' : 'lost' }}">{{ $r['won'] ? 'WON' : 'LOST' }}</span>
                <span class="muted">&nbsp;{{ $r['duration'] }}</span>
            </div>
            <div class="small">
                <span class="muted">with</span>
                @forelse ($r['with'] as $p)
                    <span class="name" style="color: {{ $p['color'] }}">{{ $p['name'] }}</span>@if (! $loop->last), @endif
                @empty
                    <span class="muted">no one</span>
                @endforelse
                <span class="muted">&nbsp;against</span>
                @foreach ($r['against'] as $p)
                    <span class="name" style="color: {{ $p['color'] }}">{{ $p['name'] }}</span>@if (! $loop->last), @endif
                @endforeach
            </div>
            @if (! empty($r['talents']))
                <div class="small" style="margin-top: 4px">
                    <span class="muted">Talents changed since their last round:</span>
                    @foreach ($r['talents'] as $c)
                        <span class="name" style="color: {{ $c['color'] }}">{{ $c['name'] }}</span>
                        @if ($c['took'])took {{ implode(', ', $c['took']) }}@endif{{ $c['took'] && $c['dropped'] ? ',' : '' }}
                        @if ($c['dropped'])dropped {{ implode(', ', $c['dropped']) }}@endif{{ $loop->last ? '' : ';' }}
                    @endforeach
                </div>
            @endif
            @if ($r['death'])
                <div class="line">@include('desktop.partials.death', ['d' => $r['death']])</div>
            @endif
            @if ($r['killTargets'])
                <div class="kt-round">@include('desktop.partials.kill-targets', ['kt' => $r['killTargets']])</div>
            @endif
            @if ($r['ccBreaks'])
                <div class="kt-round">@include('desktop.partials.cc-breaks', ['cb' => $r['ccBreaks']])</div>
            @endif
            @if ($r['look'] || $r['checks'])
                <details class="more">
                <summary>Your buttons this round</summary>
                @if ($r['look'])
                    <div class="line"><div class="label" style="margin-top:8px">Your buttons <span class="aside">estimated from the log</span></div>
                    @include('desktop.partials.look', ['items' => $r['look']])</div>
                @endif
                @if ($r['checks'])
                    <div class="line"><div class="label" style="margin-top:8px">Checks <span class="aside">your buttons, from the log alone</span></div>
                    @include('desktop.partials.checks', ['checks' => $r['checks']])</div>
                @endif
                </details>
            @endif
            @if ($r['notes'])
                <div class="line small gold">{{ count($r['notes']) }} note{{ count($r['notes']) === 1 ? '' : 's' }} on this round, under Notes</div>
            @endif
        </div>
    @endforeach

    </div>

    <div class="tab" id="t-basics">
        @include('desktop.partials.basics', ['b' => $g['basics'] ?? null])
    </div>

    <div class="tab" id="t-moments">
        @include('desktop.partials.game-plays', ['p' => $g['plays'] ?? null, 'watch' => $g['watch'] ?? null, 'm' => $g['moments'] ?? null])
    </div>

    <div class="tab" id="t-damage">
        @if (! empty($g['byRound']))
            <div class="section">
                <div class="label">By round <span class="aside">damage, then healing with absorbs; shaded where they were on your team</span></div>
                <div class="box">
                    <table class="stats">
                        <tr class="small muted">
                            <td></td>
                            @foreach ($g['byRound']['rounds'] as $c)
                                <td class="n">Round {{ $c['n'] }} <span style="color: {{ $c['won'] ? '#86efac' : '#F28B82' }}">{{ $c['won'] ? 'W' : 'L' }}</span></td>
                            @endforeach
                        </tr>
                        @foreach ($g['byRound']['players'] as $p)
                            <tr>
                                <td><span class="name" style="color: {{ $p['color'] }}">{{ $p['name'] }}</span>@if ($p['you'])<span class="you">YOU</span>@endif</td>
                                @foreach ($p['cells'] as $cell)
                                    <td class="n" style="{{ $cell && $cell['with'] ? 'background: #232323;' : '' }} padding: 3px 6px">
                                        @if ($cell)
                                            {{ $cell['damage'] }}<br><span class="small muted">{{ $cell['healing'] }}</span>
                                        @else
                                            <span class="muted">&ndash;</span>
                                        @endif
                                    </td>
                                @endforeach
                            </tr>
                        @endforeach
                    </table>
                </div>
            </div>
        @endif
        @include('desktop.partials.breakdown', ['b' => $g['breakdown']])
    </div>

    <div class="tab" id="t-notes">
        @include('desktop.partials.game-notes', ['notes' => $g['gameNotes']])
        @foreach ($g['rounds'] as $r)
            @if ($r['notes'])
                <div class="section"><div class="label">Round {{ $r['n'] }}</div>
                <div class="box">@include('desktop.partials.note-rows', ['notes' => $r['notes']])</div></div>
            @endif
        @endforeach
        @if (! $noteCount)
            <div class="box muted">No notes on this lobby. Write one in the box below the card.</div>
        @endif
    </div>

@endif

<div class="foot">Experience is each character as it is now; Gladiator seasons count across their whole account.
@if ($g['kind'] === 'game' && $g['missingXp'] > 0) {{ $g['missingXp'] }} player(s) have no experience on file and count as none.@endif</div>

</body>
</html>
