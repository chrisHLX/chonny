{{-- One chance ($x) as icons: when, who and what they did, your answer, whose health paid, watch it. --}}
<div class="pl-r">
    <time>{{ sprintf('%d:%02d', intdiv((int) $x['t'], 60), (int) $x['t'] % 60) }}@if (! empty($x['round']))<small>R{{ $x['r'] + 1 }}</small>@endif</time>
    <span class="pl-ic"><span class="pl-s" data-tip="{{ $x['who']['spec'] }}">@if ($x['who']['img'])<img loading="lazy" src="{{ $x['who']['img'] }}" alt="{{ $x['who']['spec'] }}">@else<i>{{ mb_substr($x['who']['spec'], 0, 2) }}</i>@endif</span>@foreach ($x['cue'] as $s)@include('desktop.partials.play-spell', ['cls' => ''])@endforeach</span>
    <span class="pl-ic">@foreach ($x['you'] as $s)@include('desktop.partials.play-spell', ['cls' => $s['lit'] ? 'lit' : 'off'])@endforeach</span>
    @include('desktop.partials.play-hp', ['hp' => $x['hp']])
    @include('desktop.partials.play-watch', ['r' => $x['r'], 't' => $x['t']])
</div>
