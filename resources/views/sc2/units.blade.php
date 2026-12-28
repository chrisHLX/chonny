{{-- Every StarCraft II unit and building of one race (/sc2/units/{race}). See Sc2UnitsController. --}}
@php
    $clock = fn (int $s) => intdiv($s, 60).':'.str_pad((string) ($s % 60), 2, '0', STR_PAD_LEFT);
    $hits = ['ground' => 'Hits ground', 'air' => 'Hits air', 'both' => 'Hits ground and air'];
@endphp
<x-app-layout title="{{ $races[$race] }} Units and Buildings: Cost, Build Time and Tech Path | StarCraft II" description="Every {{ $races[$race] }} unit and building in StarCraft II with its cost, supply and build time, and the quickest way to get to it from your first base.">
<div class="max-w-4xl mx-auto px-4 py-6 sm:py-10" x-data="{ q: '', show(name) { return name.includes(this.q.trim().toLowerCase()) } }">

    <section class="page-hero" style="background: radial-gradient(circle at 90% 0%, {{ $color }}2e, transparent 55%)">
        <p class="page-eyebrow" style="color: {{ $color }}">StarCraft II, patch {{ $gameVersion }}</p>
        <h1 class="page-title">{{ $races[$race] }} Units and Buildings</h1>
        <p class="text-[15px] text-ink-muted mt-4 max-w-2xl">What everything costs and how long it takes. Open one to see the quickest way to get to it from your first base.</p>
    </section>

    <div class="flex flex-wrap items-center gap-2 mt-6">
        @foreach ($races as $slug => $name)
            <a href="{{ route('sc2-units', ['race' => $slug]) }}" wire:navigate class="chip {{ $slug === $race ? 'chip-on' : '' }}" @if ($slug === $race) aria-current="page" @endif>{{ $name }}</a>
        @endforeach
        <input type="search" x-model="q" placeholder="Find a unit" aria-label="Find a unit" class="form-input w-full sm:w-56 sm:ml-auto">
    </div>

    @foreach ($groups as $group => $rows)
        <h2 class="text-[22px] font-bold text-ink mt-8 mb-3">{{ $group }}</h2>
        <div class="linear-card divide-y divide-white/5 overflow-hidden">
            @foreach ($rows as ['unit' => $u, 'path' => $path])
                @php
                    $last = end($path);
                    $whole = max(1, ...array_map(fn ($s) => $s['end'] ?? $s['start'], $path));
                @endphp
                <details x-show="show(@js(mb_strtolower($u->label)))" class="group">
                    <summary class="flex flex-wrap items-center gap-x-5 gap-y-1 px-5 py-3.5 cursor-pointer list-none hover:bg-white/[.03]">
                        <span class="w-full sm:w-44 text-[15px] font-bold text-ink">{{ $u->label }}</span>
                        <span class="flex items-center gap-1.5 w-14 text-[14px] text-ink" title="Minerals"><span class="w-2.5 h-2.5 rounded-sm bg-sky-400"></span>{{ $u->minerals }}</span>
                        <span class="flex items-center gap-1.5 w-14 text-[14px] {{ $u->gas ? 'text-ink' : 'text-ink-subtle' }}" title="Gas"><span class="w-2.5 h-2.5 rounded-full bg-emerald-400"></span>{{ $u->gas }}</span>
                        <span class="w-12 text-[14px] text-ink" title="Build time">{{ $u->seconds !== null ? $u->seconds.'s' : '' }}</span>
                        <span class="text-[14px] text-ink-muted">{{ $u->supply !== null ? $u->supply.' supply' : ($u->supplyProvided ? '+'.$u->supplyProvided.' supply' : '') }}</span>
                        <svg class="w-4 h-4 ml-auto text-ink-subtle transition-transform group-open:rotate-90" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M9 5l7 7-7 7"/></svg>
                    </summary>
                    <div class="px-5 pb-5 pt-1">
                        <div class="flex flex-wrap gap-2 mb-4 text-[12.5px] text-ink-muted">
                            @foreach (array_filter([$u->targets ? $hits[$u->targets] : null, ...$u->attributes, $u->madeAt ? 'From '.$u->madeAt : null, $u->morphsFrom ? 'Morphs from '.$u->morphsFrom : null]) as $tag)
                                <span class="rounded-full bg-surface-2 px-3 py-1">{{ $tag }}</span>
                            @endforeach
                        </div>
                        <p class="text-[14px] text-ink font-semibold mb-2">
                            @if ($last['end'] === null)
                                What you need first
                            @elseif (count($path) === 1)
                                You can make this from the start
                            @else
                                {{ $clock($last['end']) }} at the earliest
                            @endif
                        </p>
                        <div class="space-y-1.5">
                            @foreach ($path as $s)
                                @php $end = $s['end'] ?? $whole; @endphp
                                <div class="grid grid-cols-[112px_minmax(0,1fr)_40px] sm:grid-cols-[150px_minmax(0,1fr)_44px] gap-3 items-center text-[13px]">
                                    <span class="truncate {{ $loop->last ? 'text-ink font-semibold' : 'text-ink-muted' }}">{{ $s['unit']->label }}</span>
                                    <span class="relative h-2.5 rounded-full bg-surface-2">
                                        @if ($s['end'] !== null)
                                            <span class="absolute inset-y-0 rounded-full" style="left: {{ round($s['start'] / $whole * 100, 1) }}%; width: {{ max(1.5, round(($end - $s['start']) / $whole * 100, 1)) }}%; background: {{ $loop->last ? $color : '#8a8a8a' }}"></span>
                                        @endif
                                    </span>
                                    <span class="text-right text-ink-muted">{{ $s['end'] !== null ? $clock($s['end']) : '' }}</span>
                                </div>
                            @endforeach
                        </div>
                    </div>
                </details>
            @endforeach
        </div>
    @endforeach

    <p class="text-[14px] text-ink-muted mt-6 max-w-3xl">The earliest time counts building time only, starting with one base. In a game you also have to mine the money, so you'll get there later. A morph's price is what you pay on top of the unit it starts from.@if ($race === 'protoss') High Templar and Dark Templar have no build time here because Blizzard's notes don't settle it.@endif</p>
    <p class="text-[14px] mt-3"><a href="{{ route('sc2-quiz', ['race' => $race]) }}" wire:navigate class="text-gold hover:underline">Test yourself on {{ $races[$race] }}</a></p>
</div>
</x-app-layout>
