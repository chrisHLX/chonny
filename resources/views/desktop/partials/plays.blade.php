{{-- Improve (PlaysService::model()): one play to practise, the last session, the moments to watch, the rest. --}}
@php
    use App\Http\Services\PlaysService as P;
    $f = $p['focus'];
    $top = max($f['you'], $f['strong'], $f['weaker'] ?? 0) * 1.05;
@endphp
<div class="pl">
    <div class="grid2">
        <div class="side-stack">
            <div class="card">
                <div class="kicker">@include('desktop.partials.icon', ['n' => 'target']){{ ['next' => 'Practise next', 'level' => 'Level with stronger players', 'ahead' => 'Ahead of stronger players'][$f['status']] }}</div>
                <div class="pl-name">@if ($f['icon']['img'])<img data-sp="{{ $f['icon']['spell'] }}" src="{{ $f['icon']['img'] }}" alt="">@endif<div><h2>{{ $f['title'] }}</h2><p class="pl-how">{{ $f['how'] }}</p></div></div>
                @include('desktop.partials.play-picture')
                <div class="pl-bars">
                    {{-- No weaker bar where the study has too few of them. --}}
                    @foreach (array_filter(['mine' => ['You', $f['you']], 'strong' => ['Stronger', $f['strong']], 'weak' => ['Weaker', $f['weaker']]], fn ($x) => $x[1] !== null) as $cls => [$name, $v])
                        <div class="pl-bar {{ $cls }}"><span>{{ $name }}</span><span><i style="width: {{ round(100 * $v / $top, 1) }}%"></i></span><b>{{ P::show($v, $f['unit']) }}</b></div>
                    @endforeach
                </div>
            </div>
            <div class="card">
                <div class="kicker">@include('desktop.partials.icon', ['n' => 'chart'])Last session</div>
                @include('desktop.partials.play-session')
            </div>
        </div>
        <div class="card">
            <div class="kicker">@include('desktop.partials.icon', ['n' => 'play'])Watch these</div>
            @include('desktop.partials.play-watchlist')
        </div>
    </div>

    @if ($p['others'])
        <div class="card">
            <div class="kicker">@include('desktop.partials.icon', ['n' => 'swords'])Other plays</div>
            @foreach ($p['others'] as $o)
                @php $w = max($o['you'], $o['strong']) * 1.2; @endphp
                <details class="pl-o">
                    <summary>
                        @if ($o['icon']['img'])<img data-sp="{{ $o['icon']['spell'] }}" src="{{ $o['icon']['img'] }}" alt="">@else<span></span>@endif
                        <span>{{ $o['title'] }}@if ($o['status'] === 'next') <span class="chip warn" title="Well under stronger players">Behind</span>@elseif ($o['status'] === 'few') <span class="chip neutral">Too few</span>@endif</span>
                        <span class="pl-tr"><i style="width: {{ round(100 * $o['you'] / $w, 1) }}%"></i><em style="left: {{ round(100 * $o['strong'] / $w, 1) }}%"></em></span>
                        <span class="pl-n">{{ P::show($o['you'], $o['unit']) }} <small>/ {{ P::show($o['strong'], $o['unit']) }}</small></span>
                    </summary>
                    <div class="grid2">
                        <div><p class="pl-how" style="margin-bottom: 14px">{{ $o['how'] }}</p>@include('desktop.partials.play-picture', ['f' => $o])<div style="margin-top: 18px">@include('desktop.partials.play-session', ['f' => $o])</div></div>
                        <div>@include('desktop.partials.play-watchlist', ['f' => $o])</div>
                    </div>
                </details>
            @endforeach
        </div>
    @endif
    <div class="pl-key"><span><i style="background: #E8B84B"></i>You</span><span><i style="background: #FFFFFF"></i>Stronger: Gladiator or 2400+</span><span><i style="box-shadow: inset 0 0 0 2px #E8B84B"></i>You did it</span><span><i style="background: #4A4A4A"></i>You didn't</span></div>
</div>
