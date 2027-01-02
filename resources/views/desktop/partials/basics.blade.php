{{--
    The Basics tab (GameBasicsService), drawn since 2027-01-02 the way Improve is: each side's goes a column each, what
    you could have kicked as icons, your numbers against the usual as bars. What each line rests on, measured across the
    whole archive, is folded under it in words.
--}}
@if ($b === null)
    <div class="box muted">The basics need this game measured at the latest version: run a sync with <b>--fresh</b>.</div>
@else
    @php
        $by = collect($b['sections'])->keyBy('key');
        $clock = fn ($t) => sprintf('%d:%02d', intdiv((int) $t, 60), (int) $t % 60);
        $tone = fn ($row) => ['good' => 't-good', 'warn' => 't-warn'][$row['tone']] ?? '';
        // A shuffle's columns stand for rounds; a game's for the clock.
        $rounds = ($b['rounds'] ?? 1) > 1;
        $shown = 12;
        $usual = fn ($x) => 'Usual '.$x['usualShow'].(! empty($x['less']) ? ', less is better' : '');
    @endphp
    <div class="ba">
        @if ($by->has('goes') || $by->has('answers'))
        <div class="grid2">
            @foreach (['goes' => ['swords', 'Your goes', 'Kill'], 'answers' => ['shield', 'Enemy goes', 'Death']] as $key => [$ico, $title, $end])
                @continue (! $by->has($key))
                @php $s = $by[$key]; $drawn = array_filter($s['rows'], fn ($r) => isset($r['cells'])); @endphp
                <div class="card">
                    <div class="kicker">@include('desktop.partials.icon', ['n' => $ico]){{ $title }}</div>
                    @foreach (array_chunk($s['cols'], $shown, true) as $part)
                        <div class="ba-g">
                            <span></span>
                            <span class="c">@foreach ($part as $i => $c)@php $head = ! $rounds ? $clock($c['t']) : ($i > 0 && isset($part[$i - 1]) && $part[$i - 1]['r'] === $c['r'] ? '·' : 'R'.($c['r'] + 1)); @endphp @if ($url)<a href="{{ $url }}#r={{ $c['r'] }}&amp;t={{ (int) $c['t'] }}" data-tip="Watch {{ $rounds ? 'round '.($c['r'] + 1).', ' : '' }}{{ $clock($c['t']) }}">{{ $head }}</a>@else<span class="small muted">{{ $head }}</span>@endif @endforeach</span>
                            <span></span>
                            @foreach ($drawn as $row)
                                <span data-tip="{{ $row['label'] }}">{{ $row['short'] }}</span>
                                <span class="c">@foreach (array_intersect_key($row['cells'], $part) as $v)<span>@if ($v === null)<s></s>@elseif (is_bool($v))<i @if ($v) class="on" @endif></i>@else<u class="{{ $v === 0 ? 'no' : ($v >= ($row['high'] ?? INF) ? 'hi' : '') }}">{{ $v }}</u>@endif</span>@endforeach</span>
                                <span class="ba-n {{ $tone($row) }}">{{ $loop->parent->last ? str_replace(' of ', '/', $row['value']) : '' }}</span>
                            @endforeach
                            <span>{{ $end }}</span>
                            <span class="c">@foreach ($part as $c)<span>@if ($c['kill'])@include('desktop.partials.icon', ['n' => 'skull'])@else<s></s>@endif</span>@endforeach</span>
                            <span class="ba-n">{{ $loop->last ? count(array_filter(array_column($s['cols'], 'kill'))).'/'.count($s['cols']) : '' }}</span>
                        </div>
                    @endforeach
                    @foreach ($s['rows'] as $row)
                        @continue (isset($row['cells']))
                        <div class="ba-say"><span data-tip="{{ $row['label'] }}">{{ $row['short'] }}</span><b class="ba-n {{ $tone($row) }}">{{ str_replace(' of ', '/', $row['value']) }}</b></div>
                    @endforeach
                </div>
            @endforeach
        </div>
        @endif

        @if ($by->has('output'))
            <div class="card">
                <div class="kicker">@include('desktop.partials.icon', ['n' => 'bolt'])You and the usual {{ $by['output']['who'] }}</div>
                <div class="tiles">
                    @foreach ($by['output']['rows'] as $row)
                        @foreach ($row['bars'] ?? (isset($row['bar']) ? [$row['bar']] : []) as $x)
                            @php $top = max($x['you'], $x['usual']) * 1.15 ?: 1; @endphp
                            <div class="tile">
                                <div class="k">@if (! empty($x['img']))<img src="{{ $x['img'] }}" alt="" data-sp="{{ $x['spell'] }}">@endif{{ isset($x['spell']) ? $x['spell'].' a minute' : $row['short'] }}</div>
                                <div class="v {{ $tone($row) }}">{{ $x['show'] }}</div>
                                <span class="pl-tr"><i style="width: {{ round(100 * $x['you'] / $top) }}%"></i><em style="left: {{ round(100 * $x['usual'] / $top) }}%"></em></span>
                                <div class="s">{{ $usual($x) }}</div>
                            </div>
                        @endforeach
                    @endforeach
                </div>
            </div>
        @endif

        @if ($by->has('control') || $by->has('place'))
        <div class="grid2">
            @foreach (['control' => ['lock', 'Control and kicks'], 'place' => ['ban', 'Presses that went nowhere']] as $key => [$ico, $title])
                @continue (! $by->has($key))
                <div class="card">
                    <div class="kicker">@include('desktop.partials.icon', ['n' => $ico]){{ $title }}</div>
                    @foreach ($by[$key]['rows'] as $row)
                        <div class="ba-r">
                            <div class="h"><span>{{ $row['short'] }}</span>@if (isset($row['dots']))<span class="pl-dots s" aria-hidden="true">@for ($i = 0; $i < min(16, $row['dots'][1]); $i++)<i @if ($i < $row['dots'][0]) class="on" @endif></i>@endfor</span><b class="{{ $tone($row) }}">{{ $row['dots'][0] }}/{{ $row['dots'][1] }}</b>@elseif (! isset($row['split']))<b class="{{ $tone($row) }}">{{ str_replace(' of ', '/', $row['value']) }}</b>@endif</div>
                            @if (isset($row['split']))
                                <div class="ba-split">@foreach (array_filter($row['split']) as $on => $n)<span style="flex: {{ $n }} 1 0; --c: {{ ['Healer' => '#E8B84B', 'Kill target' => '#FFFFFF'][$on] ?? '#6F6F6F' }}"><b>{{ $n }}</b>{{ $on }}</span>@endforeach</div>
                            @endif
                            @if (! empty($row['counts']))
                                <div class="pl-ic">@foreach ($row['counts'] as $x)<span class="pl-s" data-sp="{{ $x['spell'] }}">@if ($x['img'])<img loading="lazy" src="{{ $x['img'] }}" alt="{{ $x['spell'] }}">@else<i>{{ mb_substr($x['spell'], 0, 2) }}</i>@endif<b>{{ $x['n'] }}&times;</b></span>@endforeach</div>
                            @endif
                            @if (! empty($row['usual']))<div class="ba-sub">Most {{ $row['usual'][1] }}s stop {{ $row['usual'][0] }}% of the big ones</div>@endif
                            @if (! empty($row['macro']))<div class="ba-sub">Put it on your focus:</div><span class="ba-macro">#showtooltip<br>/cast [@focus] {{ $row['macro'] }}</span>@endif
                        </div>
                    @endforeach
                </div>
            @endforeach
        </div>
        @endif

        <div class="pl-key"><span><i style="background: #E8B84B; border-radius: 50%"></i>It happened</span><span><i style="background: #FFFFFF; width: 4px"></i>The usual for your spec</span><span class="t-warn">Yellow: work on this</span></div>

        <details class="ba-why">
            <summary>What these mean</summary>
            <dl>
                @foreach ($b['sections'] as $s)
                    @foreach ($s['rows'] as $row)
                        @if (trim((string) ($row['text'] ?? '')) !== '')<dt>{{ $row['short'] ?? $row['label'] }}: {{ $row['label'] }}</dt><dd>{{ $row['text'] }}</dd>@endif
                    @endforeach
                @endforeach
            </dl>
            <p class="small subtle">The percentages come from {{ number_format(\App\Http\Services\GameBasicsService::archiveGames()) }} games and every player in them. They show what tends to go with winning, which is different from what caused it.</p>
        </details>
    </div>
@endif
