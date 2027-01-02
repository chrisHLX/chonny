{{--
    A game card's Improve tab (2026-12-28; it was Moments): the Improve page's plays in this one game, drawn like
    the Summary. Plays about one cooldown share a table: a row a press, a column a play. The older moments are
    folded under them; a spec with no plays yet still shows its moments.
--}}
@if ($p || ! empty($missed))
    @php
        $p ??= [];
        $url = $watch;
        $during = collect($p)->where('perMinute', false)->whereNotNull('during')->groupBy('during');
        $single = collect($p)->where('perMinute', false)->whereNull('during');
        $rates = collect($p)->where('perMinute', true);
        $clock = fn ($t) => sprintf('%d:%02d', intdiv((int) $t, 60), (int) $t % 60);
    @endphp
    <div class="pl">
        @foreach ($missed['cooldowns'] ?? [] as $x)
            {{-- Your main cooldown never pressed: the line the plays under it can't draw, having no press to stand on. --}}
            <div class="card pl-not">
                @include('desktop.partials.play-spell', ['s' => $x['you'], 'cls' => 'off'])
                <div><h3>{{ $x['round'] ? $x['round'].': ' : '' }}{{ $x['you']['spell'] }} never pressed</h3><p>You were alive for {{ $clock($x['alive']) }}.@if ($x['tried']) You tried it {{ $x['tried'] === 1 ? 'once' : $x['tried'].' times' }} while you couldn't act.@endif</p></div>
            </div>
        @endforeach
        @foreach ($during as $cooldown => $plays)
            @php
                $presses = $plays->flatMap(fn ($f) => $f['rows'])->unique(fn ($x) => $x['r'].'|'.$x['t'])->sortBy(fn ($x) => $x['r'] * 10000 + $x['t']);
                $at = fn ($f, $x) => collect($f['rows'])->first(fn ($y) => $y['r'] === $x['r'] && $y['t'] === $x['t']);
            @endphp
            <div class="card">
                <div class="kicker">@include('desktop.partials.icon', ['n' => 'swords']){{ $cooldown }}</div>
                {{-- The misses in words, since the icons alone took some working out. --}}
                @php $said = $plays->filter(fn ($f) => $f['missed'] && $f['done'] < $f['n'])->map(fn ($f) => $f['missed'].' in '.($f['n'] - $f['done']).' of '.$f['n'])->implode('. '); @endphp
                @if ($said)<div class="pl-said">{{ $said }}.</div>@endif
                <div class="pl-m heads" style="--n: {{ $plays->count() }}"><span></span>@foreach ($plays as $f)<span><b>{{ $f['done'] }}/{{ $f['n'] }}</b>{{ $f['title'] }}</span>@endforeach<span class="pl-hp">Lowest</span><span></span></div>
                @foreach ($presses as $x)
                    <div class="pl-m" style="--n: {{ $plays->count() }}">
                        <time>{{ $clock($x['t']) }}@if ($x['round'])<small style="display: block">R{{ $x['r'] + 1 }}</small>@endif</time>
                        @foreach ($plays as $f)
                            <span class="pl-ic">@if ($y = $at($f, $x))@foreach ($y['you'] as $s)@include('desktop.partials.play-spell', ['cls' => $s['lit'] ? 'lit' : 'off', 'say' => ! $y['done'] && $loop->first ? $f['missed'] : null])@endforeach @endif</span>
                        @endforeach
                        @include('desktop.partials.play-hp', ['hp' => $x['hp']])
                        @include('desktop.partials.play-watch', ['r' => $x['r'], 't' => $x['t']])
                    </div>
                @endforeach
            </div>
        @endforeach

        @if (! empty($missed['deaths']))
            {{-- What you had when you died (PlaysService::missed). --}}
            <div class="card">
                <div class="kicker">@include('desktop.partials.icon', ['n' => 'shield'])When you died</div>
                @foreach ($missed['deaths'] as $x)
                    <div class="pl-d">
                        <time>{{ $clock($x['t']) }}@if ($x['round'])<small style="display: block">R{{ $x['r'] + 1 }}</small>@endif</time>
                        <span class="pl-ic">@foreach ($x['pressed'] as $s)@include('desktop.partials.play-spell', ['cls' => 'lit', 'say' => null])@endforeach @foreach ($x['ready'] as $s)@include('desktop.partials.play-spell', ['cls' => 'off', 'say' => 'Ready'])@endforeach</span>
                        <span class="small muted">@if ($x['locked'] >= 1)Crowd controlled for {{ rtrim(rtrim(number_format($x['locked'], 1), '0'), '.') }}s of the last 10 @endif</span>
                        @include('desktop.partials.play-watch', ['r' => $x['r'], 't' => max(0, $x['t'] - 10)])
                    </div>
                @endforeach
            </div>
        @endif

        @if ($single->isNotEmpty())
            <div class="pl-flow">
                @foreach ($single as $f)
                    @php
                        // The missed chances that cost most stay in view; the rest fold away.
                        $keep = collect($f['rows'])->sortBy([['done', 'asc'], ['cost', 'desc']])->take(count($f['rows']) > 4 ? 3 : 4)->map(fn ($x) => $x['r'].'|'.$x['t'])->all();
                        [$show, $rest] = collect($f['rows'])->partition(fn ($x) => in_array($x['r'].'|'.$x['t'], $keep, true));
                    @endphp
                    <div class="card">
                        <div class="pl-h">@if ($f['icon']['img'])<img src="{{ $f['icon']['img'] }}" alt="" data-sp="{{ $f['icon']['spell'] }}">@endif<span>{{ $f['title'] }}</span>
                            <span class="pl-dots s" aria-hidden="true">@for ($i = 0; $i < min(20, $f['n']); $i++)<i @if ($i < $f['done']) class="on" @endif></i>@endfor</span><b>{{ $f['done'] }}/{{ $f['n'] }}</b></div>
                        @if ($f['heads'])<div class="pl-r heads"><span></span>@foreach ($f['heads'] as $h)<span>{{ $h }}</span>@endforeach<span></span></div>@endif
                        @foreach ($show as $x)@include('desktop.partials.play-row')@endforeach
                        @if ($rest->isNotEmpty())<details class="pl-all"><summary>{{ $rest->count() }} more</summary>@foreach ($rest as $x)@include('desktop.partials.play-row')@endforeach</details>@endif
                    </div>
                @endforeach
            </div>
        @endif

        @if ($rates->isNotEmpty())
            <div class="card">
                <div class="kicker">@include('desktop.partials.icon', ['n' => 'bolt'])A minute you were free to act</div>
                <div class="tiles">
                    @foreach ($rates as $f)
                        <div class="tile"><div class="k">@if ($f['icon']['img'])<img src="{{ $f['icon']['img'] }}" alt="">@endif{{ $f['title'] }}</div><div class="v">{{ \App\Http\Services\PlaysService::show($f['you'], $f['unit']) }}</div>
                            <span class="pl-tr" style="display: block; margin-top: 12px"><i style="width: {{ min(100, round(75 * $f['you'] / $f['strong'])) }}%"></i><em style="left: 75%"></em></span><div class="s" style="margin-top: 10px; color: #B3B3B3">Stronger {{ \App\Http\Services\PlaysService::show($f['strong'], $f['unit']) }}</div>
                            @if ($f['lost'])<div class="s pl-lost">@foreach ($f['lost'] as $why => $n)<span><b>{{ $n }}</b> {{ lcfirst($why) }}</span>@endforeach</div>@endif</div>
                    @endforeach
                </div>
            </div>
        @endif

        <div class="pl-key"><span><i style="box-shadow: inset 0 0 0 2px #E8B84B"></i>You did it</span><span><i style="background: #4A4A4A"></i>You didn't</span></div>
    </div>
    @if ($m)
        <details class="pl-more"><summary>More moments ({{ count($m) }})</summary>@include('desktop.partials.moments')</details>
    @endif
@else
    @include('desktop.partials.moments')
@endif
