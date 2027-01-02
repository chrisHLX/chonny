{{--
    "What to work on" for one character, for the MindCollector Logs desktop app's Improve page,
    built by ImprovementService. Shown in Windows' built-in browser control (IE11), like the game
    card: tables only, no CSS variables, grid or flex gaps.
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
@include('desktop.partials.tips')
<style>
    .habit { margin-top: 12px; }
    .habit .ht { font-size: 15px; font-weight: 600; margin-right: 8px; vertical-align: middle; }
    .habit .what { margin: 4px 0 8px; }
    .nums { width: 100%; }
    .nums td { width: 22%; vertical-align: top; padding: 2px 0; }
    .nums td.chart { width: 34%; }
    .nums .v { font-size: 20px; font-weight: 600; }
    .nums .k { font-size: 11px; font-weight: 700; letter-spacing: .09em; text-transform: uppercase; color: #B3B3B3; }
    .habit .caveat { margin-top: 8px; color: #6A6A6A; font-size: 11.5px; }
    .habit .why { margin-top: 8px; padding: 8px 10px; background: #1E150A; }
    .rot td { padding: 3px 14px 3px 0; }
    .habit .list { margin-top: 8px; }
    .habit .list .def { color: #FFFFFF; }
    .habit .list .def span { color: #B3B3B3; margin-left: 4px; }

    /* Phones: the five numbers go two across instead of five, and the session chart drops below
       the text rather than holding a 310px column open against it. See partials/styles. */
    @media (max-width: 560px) {
        .nums td, .nums td.chart { display: inline-block; width: 48%; vertical-align: top; padding: 4px 0; }
        .focus tr { display: block; }
        .focus td, .focus td.chartcol { display: block; width: auto; padding-left: 0; }
        .focus td.chartcol { padding-top: 10px; }
        svg { max-width: 100%; }
    }
</style>
</head>
<body>

@php $date = fn ($d) => \Illuminate\Support\Carbon::parse($d)->format('j M'); @endphp
<div class="head">
    <span class="title" style="color: {{ $m['color'] }}">{{ $m['name'] }}</span>
    @if (! empty($m['plays']))<span class="when muted">{{ $m['spec'] }}, {{ $m['games'] }} games, {{ $date($m['from']) }} to {{ $date($m['to']) }}</span>@else<span class="when muted">{{ $m['spec'] }} &nbsp;&middot;&nbsp; {{ $m['games'] }} game{{ $m['games'] === 1 ? '' : 's' }} measured ({{ $m['record'][0] }}-{{ $m['record'][1] }}; a Solo Shuffle round counts as one) &nbsp;&middot;&nbsp; {{ $m['from'] }} to {{ $m['to'] }}</span>@endif
</div>

@if (! empty($m['plays']))
    @include('desktop.partials.plays', ['p' => $m['plays'], 'watch' => $m['watch'] ?? false])
    <details class="pl-more">
        <summary>All your measures</summary>
        @include('desktop.partials.improve-measures')
    </details>
@else
    @include('desktop.partials.improve-measures')
@endif

@if (empty($m['plays']))
<div class="foot">
    Every number is from your own games and the players in them. "Other {{ $m['spec'] }}s" are everyone of your spec you played with or against, so they share your rating range.
    With under 10 games on either side, treat a difference as an early sign. The log can't see positioning, line of sight or calls.
</div>
@endif

</body>
</html>
