{{-- StarCraft II replay reviews (/sc2/review). The page is drawn by resources/js/sc2/page.js, in the browser. --}}
<x-app-layout title="StarCraft II Replay Reviews: What to Practise Next | MindCollector" description="Drop in your StarCraft II replays and see which habit to practise next, every fight and supply block on one timeline, and when the game turned. Your replays stay on your computer.">
<div class="max-w-4xl mx-auto px-4 py-6 sm:py-10">
    <section class="page-hero mb-7" style="background: radial-gradient(circle at 90% 0%, {{ $color }}2e, transparent 55%)">
        <p class="page-eyebrow" style="color: {{ $color }}">StarCraft II</p>
        <h1 class="page-title">Replay Reviews</h1>
        <p class="text-[15px] text-ink-muted mt-4 max-w-2xl">See which habit to practise next, with the times in your own games to look at.</p>
    </section>
    <div class="scroll-mt-20" x-data="sc2Review({ sample: @js(asset('sc2-sample-games.json')) })" wire:ignore>
        <p class="text-[13.5px] text-ink-muted">Loading&hellip;</p>
        <noscript>This page needs JavaScript, because your replays are read in your browser.</noscript>
    </div>
</div>
</x-app-layout>
