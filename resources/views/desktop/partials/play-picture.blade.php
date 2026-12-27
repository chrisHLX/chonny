{{-- When to press it, drawn: seconds left to right, the right time in gold (data/plays/*.json `picture`). --}}
@if ($p = $f['picture'])
    @php $x = fn ($t) => round(100 * ($t - $p['start']) / ($p['end'] - $p['start']), 1); @endphp
    <div class="pl-pic up" aria-hidden="true">
        <i class="b"></i><i class="z" style="left: {{ $x($p['zone'][0]) }}%; width: {{ $x($p['zone'][1]) - $x($p['zone'][0]) }}%"></i>
        @foreach ($p['marks'] as $m)@if ($m['img'])<img src="{{ $m['img'] }}" alt="" style="left: {{ $x($m['at']) }}%">@endif @endforeach
        @if ($p['left'])<span style="left: 0">{{ $p['left'] }}</span>@endif
        <span class="g" style="left: {{ $x(($p['zone'][0] + $p['zone'][1]) / 2) }}%">{{ $p['right'] }}</span>
    </div>
@endif
@if ($f['keepFor'])<div class="pl-keep">@foreach ($f['keepFor'] as $s)@if ($s['img'])<img loading="lazy" src="{{ $s['img'] }}" alt="{{ $s['spell'] }}" title="{{ $s['spell'] }}">@endif @endforeach</div>@endif
