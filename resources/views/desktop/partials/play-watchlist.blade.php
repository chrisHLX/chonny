{{-- The moments worth watching, by game: the enemy team as icons, then a row a chance. --}}
@foreach ($f['games'] as $i => $g)
    <div class="pl-game">@foreach ($g['foes'] as $e)@if ($e['img'])<img loading="lazy" src="{{ $e['img'] }}" alt="{{ $e['spec'] }}" title="{{ $e['spec'] }}">@endif @endforeach<span>{{ \Illuminate\Support\Carbon::parse($g['at'])->format('j M, H:i') }}{{ $g['shuffle'] ? ', round '.($g['r'] + 1) : '' }}</span></div>
    @if ($i === 0 && $f['heads'])<div class="pl-r heads"><span></span>@foreach ($f['heads'] as $h)<span>{{ $h }}</span>@endforeach<span></span></div>@endif
    @if ($f['perMinute'])
        <div class="pl-r" style="grid-template-columns: 44px minmax(0, 1fr) 36px"><b>{{ \App\Http\Services\PlaysService::show($g['rate'], $f['unit']) }}</b><span class="pl-tr"><i style="width: {{ min(100, round(80 * $g['rate'] / $f['strong'])) }}%"></i><em style="left: 80%"></em></span>@include('desktop.partials.play-watch', ['url' => $watch ? "watch-{$g['lobby']}.html" : null, 'r' => $g['r'], 't' => 0])</div>
    @endif
    @foreach ($g['rows'] as $x)@include('desktop.partials.play-row', ['x' => $x + ['r' => $g['r']], 'url' => $watch ? "watch-{$g['lobby']}.html" : null])@endforeach
@endforeach
