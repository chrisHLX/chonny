{{-- Your plays against one comp (PlaysService::against): what to press, which of their spells it answers, and how often
     stronger players manage it. The app's "This game" draws the same list as the gates open (ThisGamePage.cs). --}}
<style>
    .ag { display: grid; grid-template-columns: 40px minmax(0, 1fr) minmax(0, 1fr) 64px; gap: 6px 14px; align-items: center; padding: 11px 0; border-top: 1px solid #282828; }
    .ag > img { width: 40px; height: 40px; border-radius: 8px; }
    .ag b { display: block; font-size: 16px; }
    .ag .cues { display: flex; flex-wrap: wrap; gap: 8px 14px; }
    .ag .cue { display: flex; align-items: center; gap: 7px; font-size: 12.5px; font-weight: 600; }
    .ag .cue img { width: 28px; height: 28px; border-radius: 6px; }
    .ag .rate { text-align: right; font-size: 18px; font-weight: 800; }
    .ag.heads { border-top: 0; padding: 0 0 4px; font-size: 11.5px; color: #B3B3B3; }
    .ag.heads .rate { font-size: 11.5px; font-weight: 400; }
    @media (max-width: 560px) { .ag { grid-template-columns: 40px minmax(0, 1fr) 56px; } .ag .cues { grid-column: 2 / -1; grid-row: 2; } .ag.heads .cues { display: none; } }
</style>
<div class="section">
    <div class="label">@include('desktop.partials.icon', ['n' => 'target'])Your plays against them</div>
    <div class="box">
        <div class="ag heads"><span></span><span>You</span><span class="cues">They have</span><span class="rate">Stronger</span></div>
        @foreach ($plays as $p)
            <div class="ag">
                @if ($p['icon'])<img src="{{ $p['icon'] }}" alt="">@else<span></span>@endif
                <span><b>{{ $p['title'] }}</b><span class="muted small">{{ $p['how'] }}</span></span>
                <span class="cues">@foreach ($p['cues'] as $c)<span class="cue" style="color: {{ $c['color'] }}" title="{{ $c['spec'] }}">@if ($c['icon'])<img src="{{ $c['icon'] }}" alt="">@endif{{ $c['spell'] ?? $c['spec'] }}</span>@endforeach</span>
                <span class="rate">{{ \App\Http\Services\PlaysService::show($p['strong'], $p['unit']) }}</span>
            </div>
        @endforeach
        <div class="small muted" style="padding: 8px 0 2px">Stronger: how often Gladiators and 2400+ players of your spec make the play when they get the chance.</div>
    </div>
</div>
