{{-- The last session as dots, and the last five as columns against the stronger players' level. --}}
@php
    $s = $f['session'];
    $all = array_merge($f['sessions'], [$s]);
    $top = max(1, $f['strong'], ...array_column($all, 'value')) * 1.1;
    $short = fn ($d) => \Illuminate\Support\Carbon::parse($d)->format('j M');
    $show = fn ($v) => \App\Http\Services\PlaysService::show($v, $f['unit']);
@endphp
<div class="pl-ses">
    <div>
        <div class="pl-big">{{ $f['perMinute'] ? $show($s['value']) : $s['done'].' of '.$s['n'] }}</div>
        @if (! $f['perMinute'] && $s['n'] <= 60)<div class="pl-dots" style="margin-top: 8px" aria-hidden="true">@for ($i = 0; $i < $s['n']; $i++)<i @if ($i < $s['done']) class="on" @endif></i>@endfor</div>@endif
    </div>
    @if (count($all) > 1)
        <div class="pl-cols">
            @foreach ($all as $d)<div title="{{ $f['perMinute'] ? $show($d['value']) : $d['done'].' of '.$d['n'] }}"><u><i style="height: {{ round(100 * $d['value'] / $top) }}%"></i></u>{{ $short($d['day']) }}</div>@endforeach
            <em style="bottom: {{ round(20.5 + 56 * $f['strong'] / $top) }}px"></em>
        </div>
    @endif
</div>
