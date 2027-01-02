{{-- Every measure against the players of your spec in your own games (ImprovementService). The whole Improve
     page for a spec with no plays yet, and folded away under the plays for one that has them. --}}
@php
    $chip = [
        'behind' => ['bad', 'Behind other '.$m['spec'].'s'],
        'ahead' => ['good', 'Ahead of other '.$m['spec'].'s'],
        'level' => ['neutral', 'About the same as other '.$m['spec'].'s'],
        'lead' => ['warn', 'A lead: under 10 games on one side'],
        'none' => ['neutral', 'Not measured yet'],
    ];
@endphp
@if ($m['byDifficulty'])
    <div class="small" style="margin: -4px 0 14px">
        <span class="muted">Your record against teams that were</span>
        @foreach ($m['byDifficulty'] as $label => $wl)
            &nbsp;<span class="chip {{ $label === 'Harder' ? 'bad' : ($label === 'Easier' ? 'good' : 'neutral') }}">{{ strtolower($label) }}</span> <b>{{ $wl[0] }}-{{ $wl[1] }}</b>
        @endforeach
        <span class="subtle">&nbsp;Harder: enemy MMR 50+ above yours or 3+ more Gladiator seasons.</span>
    </div>
@endif

@if (empty($m['plays']))
{{-- ============================== the one focus --}}
@php $f = $m['focus']; @endphp
<div class="box" style="border-color: #6B4E1A; background: #1E150A; margin-bottom: 16px">
    <div class="label" style="color: #E8B84B">Your focus</div>
    @if ($f)
        <table class="focus" style="width: 100%"><tr>
        <td style="vertical-align: top">
            <div><span class="ht" style="font-size: 17px">{{ $f['title'] }}</span>
                <span class="muted">&nbsp;you {{ $f['you'] }} against {{ $f['others'] }} for other {{ $m['spec'] }}s</span></div>
            <div class="small" style="margin-top: 4px">{{ $f['what'] }}</div>
            @if ($s = $f['session'])
                <div class="line">
                    Last session ({{ $s['day'] }}, {{ $s['n'] }} game{{ $s['n'] === 1 ? '' : 's' }}): <b>{{ $s['value'] }}</b>.
                    @if ($s['moved'])
                        Your {{ $s['sessions'] }} sessions of 3+ games before it ran {{ $s['range'][0] }} to {{ $s['range'][1] }}.
                        <span class="chip {{ ['best' => 'good', 'worst' => 'bad', 'within' => 'neutral'][$s['moved']] }}">{{ ['best' => 'your best session yet', 'worst' => 'your worst session yet', 'within' => 'within your usual range'][$s['moved']] }}</span>
                    @elseif ($s['range'])
                        Your sessions before it ran {{ $s['range'][0] }} to {{ $s['range'][1] }}; under 3 games is too few to read on its own.
                    @else
                        Against {{ $s['before'] }} before it: too few sessions of 3+ games yet to say whether it stands out.
                    @endif
                </div>
            @endif
            <div class="small muted" style="margin-top: 6px">One thing at a time: of what decides games most ({{ $m['healer'] ? 'defensives, crowd control, then healing' : 'damage, defensives, then crowd control' }}), the first where you are behind the players you meet, on 10+ games on both sides. The detail is below.</div>
        </td>
        @if ($f['chartWide'])
            <td class="chartcol" style="width: 310px; vertical-align: top; padding-left: 12px">
                <div class="small subtle" style="margin-bottom: 2px">By session, {{ $f['chartWide']['from'] }} to {{ $f['chartWide']['to'] }}</div>
                @include('desktop.partials.spark', ['s' => $f['chartWide']])
                <div class="small subtle" style="margin-top: 2px">Dashed: other {{ $m['spec'] }}s</div>
            </td>
        @endif
        </tr></table>
    @else
        @if (! empty($m['smallerBehind']))
            <div class="small">On what decides games most ({{ $m['healer'] ? 'defensives, crowd control and healing' : 'damage, defensives and crowd control' }}), you are level with or ahead of other {{ $m['spec'] }}s on 10 or more games.
                Smaller gaps, lower down: {{ implode(', ', $m['smallerBehind']) }}.</div>
        @else
            <div class="small">Nothing measured puts you behind other {{ $m['spec'] }}s on 10 or more games. Keep playing: the habits below say where you stand.</div>
        @endif
    @endif
</div>
@endif

<div class="label">@include('desktop.partials.icon', ['n' => 'target'])Where you stand <span class="aside">your games against {{ $m['others'] }} other {{ $m['spec'] }}{{ $m['others'] === 1 ? '' : 's' }} in them ({{ $m['otherGames'] }} games, both teams). What decides games first: {{ $m['healer'] ? 'defensives, crowd control, then healing' : 'damage, defensives, then crowd control' }}.</span></div>

@if ($m['v6'] < $m['games'])
    <div class="box small muted" style="margin-bottom: 4px">
        Dispels and big defensives are measured from games synced since 3 Oct: {{ $m['v6'] }} of your {{ $m['games'] }} so far.
        To measure the rest, run <span class="gold">php artisan wow:sync --skip-ingest --fresh</span> once.
    </div>
@endif

@foreach ($m['habits'] as $h)
    <div class="box habit">
        <div>
            <span class="ht">{{ $h['title'] }}</span>
            {{-- Measured for you with nothing to set it against (your own failed casts: WoW logs no one
                 else's) reads against your own sessions, not as "not measured". --}}
            @php $c = $h['status'] === 'none' && $h['youN'] > 0 && $h['othersN'] === 0 ? ['neutral', 'Yours only: read it against your sessions'] : $chip[$h['status']]; @endphp
            <span class="chip {{ $c[0] }}">{{ $c[1] }}</span>
        </div>
        <div class="what muted">{{ $h['what'] }}</div>
        @if (! empty($h['evidence']))
            <div class="small subtle" style="margin-top: 2px">Across the archive: {{ $h['evidence'] }}</div>
        @endif
        <table class="nums"><tr>
            <td><div class="k">You</div><div class="v">{{ $h['you'] }}</div><div class="small subtle">{{ $h['youN'] }} game{{ $h['youN'] === 1 ? '' : 's' }}</div></td>
            <td><div class="k">Other {{ $m['spec'] }}s</div><div class="v muted">{{ $h['others'] }}</div><div class="small subtle">{{ $h['othersN'] }} game{{ $h['othersN'] === 1 ? '' : 's' }}</div></td>
            <td>
                @if ($h['trend'])
                    <div class="k">Your last {{ $h['trend']['n'] }}</div><div class="v">{{ $h['trend']['recent'] }}</div><div class="small subtle">{{ $h['trend']['earlier'] }} before that</div>
                @endif
            </td>
            <td class="chart">
                @if ($h['chart'])
                    <div class="k">By session</div>
                    @include('desktop.partials.spark', ['s' => $h['chart']])
                    <div class="small subtle">{{ $h['chart']['from'] }} to {{ $h['chart']['to'] }} &middot; dashed: others</div>
                @endif
            </td>
        </tr></table>
        @foreach ($h['lines'] as $line)
            <div class="line">{{ $line }}</div>
        @endforeach
        @if ($s = $h['session'])
            <div class="line small muted">{{ $s['line'] }}
                @if ($s['moved'] === 'best' || $s['moved'] === 'worst')
                    <span class="chip {{ $s['moved'] === 'best' ? 'good' : 'bad' }}">{{ $s['moved'] === 'best' ? 'your best session yet' : 'your worst session yet' }}</span>
                @endif
            </div>
        @endif
        @if (! empty($h['why']))
            <div class="why">
                <div class="small" style="color: #E8B84B; font-weight: 600">Why yours is lower</div>
                @foreach ($h['why'] as $w)
                    <div class="line">{{ $w }}</div>
                @endforeach
            </div>
        @endif
        @if ($h['list'])
            <div class="list">
                <span class="small muted">{{ $h['list']['label'] }}:</span><br>
                @foreach ($h['list']['rows'] as $r)
                    <span class="def">@if ($r['icon'])<img loading="lazy" class="spell-ic" data-sp="{{ $r['spell'] }}" src="{{ $r['icon'] }}" alt="">@else<span class="ph-s"></span>@endif{{ $r['spell'] }}<span>{{ $r['value'] }}</span></span>
                @endforeach
            </div>
        @endif
        <div class="caveat">{{ $h['caveat'] }}</div>
    </div>
@endforeach
@if ($m['archiveGames'] ?? null)
<div class="small subtle" style="margin: 4px 0 12px">"Across the archive" lines are every player in {{ number_format($m['archiveGames'] ?? 0) }} recorded games, each set against the middle of their own spec. They show what goes with winning, not what causes it: a team that is winning also has more room to deal damage.</div>
@endif

@if (! empty($m['rotation']['rows']))
    <div class="label" style="margin-top: 18px">Your rotation <span class="aside">presses per minute you were free to act, against the other {{ $m['spec'] }}s in your games and the middle {{ $m['spec'] }} of every game measured</span></div>
    <div class="box">
        <table class="stats rot">
            <tr><td></td><td class="small muted">You</td><td class="small muted">In your games</td><td class="small muted">Every {{ $m['spec'] }}</td><td></td></tr>
            @foreach ($m['rotation']['rows'] as $r)
                <tr>
                    <td>@if ($r['icon'])<img loading="lazy" class="spell-ic" data-sp="{{ $r['spell'] }}" src="{{ $r['icon'] }}" alt="" style="margin-right: 5px">@endif{{ $r['spell'] }}</td>
                    <td><b>{{ $r['you'] }}</b></td>
                    <td class="muted">{{ $r['others'] }}</td>
                    <td class="muted">{{ $r['norm'] ?? '-' }}</td>
                    <td>@if ($r['mark'])<span class="chip {{ $r['mark'] === 'less' ? 'warn' : 'neutral' }}">{{ $r['mark'] === 'less' ? 'you press it less' : 'you press it more' }}</span>@endif</td>
                </tr>
            @endforeach
        </table>
        @if (! $m['rotation']['enough'])
            <div class="small subtle" style="margin-top: 6px">Under 10 games on either side, so nothing is marked yet.</div>
        @endif
    </div>
    @if ($o = $m['rotation']['opening'])
        <div class="label" style="margin-top: 14px">The start of enemy goes <span class="aside">what you pressed in the first 4 seconds of enemy goes, per go: {{ $o['goes'] }} of yours, {{ $o['theirGoes'] }} for the others</span></div>
        <div class="box">
            <table class="stats rot">
                <tr><td></td><td class="small muted">You</td><td class="small muted">Other {{ $m['spec'] }}s</td></tr>
                @foreach ($o['rows'] as $r)
                    <tr>
                        <td>@if ($r['icon'])<img loading="lazy" class="spell-ic" data-sp="{{ $r['spell'] }}" src="{{ $r['icon'] }}" alt="" style="margin-right: 5px">@endif{{ $r['spell'] }}</td>
                        <td><b>{{ $r['you'] }}</b></td>
                        <td class="muted">{{ $r['others'] ?? '-' }}</td>
                    </tr>
                @endforeach
            </table>
            <div class="small subtle" style="margin-top: 6px">A press counts once per go. Over 100% means more than one press of it per go. Each game's Improve tab shows these goes one by one.</div>
        </div>
    @endif
@endif
