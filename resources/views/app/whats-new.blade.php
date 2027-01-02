{{-- What the newest version of the app does (/wow/whats-new, 0.7, 2026-12-28). The app's What's New page links
     here. Specs and rates come from data/plays (PlaysService::catalogue), the same figures the app uses.
     Wording approved in the 0.7 review: plain sentences, no slogans. --}}
@php
    $start = collect($specs)->search(fn ($s) => $s['name'] === 'Discipline Priest') ?: 0;
    $fade = collect($specs[$start]['plays'] ?? [])->firstWhere('title', 'Crowd control avoided with Fade');
@endphp
<x-app-layout title="What's New in MindCollector 0.7: Practise What Better Players Do" description="The new Improve page compares your WoW arena games with Gladiators and 2400+ players on your spec, picks something to practise and shows you the times you missed it." og-image="/images/app/improve.webp">
<div class="max-w-5xl mx-auto px-4 py-6 sm:py-10">

    <section class="page-hero">
        <p class="page-eyebrow">New in 0.7</p>
        <h1 class="page-title">See What Better Players of Your Spec Do That You Don't</h1>
        <p class="text-[16px] text-ink-muted mt-4 max-w-2xl leading-relaxed">
            The new Improve page compares your arena games with Gladiators and 2400+ players on the same spec. It
            picks something for you to practise, and you can watch the times you missed it.
        </p>
        <div class="flex flex-col sm:flex-row sm:items-center gap-3 mt-7">
            <a href="#plays" class="btn-primary !px-8 !py-3 !text-[15px]">See your spec's plays</a>
            @if ($available)
                <a href="{{ route('coach.app') }}" download class="btn-secondary !px-5 !py-3 !text-[14px]">Download for Windows</a>
                <span class="text-[13px] text-ink-subtle">Already have the app? It updates itself after you close WoW.</span>
            @endif
        </div>
    </section>

    {{-- The Fade timing, to try: a three second cast, and the last second counts --}}
    <section class="linear-card p-5 sm:p-7 mt-8" x-data="fadeTry()">
        <h2 class="text-[22px] font-bold text-ink">Try it: Fade the Polymorph</h2>
        @if ($fade)
            <p class="text-[14px] text-ink-muted mt-1">Gladiator and 2400+ Discipline Priests manage this on {{ $fade['strong'] }}% of their chances.</p>
        @endif
        <div class="relative h-4 rounded-full bg-surface-3 mt-20 mb-14 mr-6">
            <div class="absolute inset-y-0 right-0 w-1/3 rounded-r-full bg-gold"></div>
            <div class="absolute -top-2 w-1 h-8 rounded-full bg-white" :style="'left:' + at + '%'" style="left:0"></div>
            <img src="/storage/spell-icons/spell_magic_lesserinvisibilty.jpg" alt="Fade" class="absolute -top-14 w-11 h-11 rounded-lg -translate-x-1/2" style="left:83%">
            <img src="/storage/spell-icons/spell_nature_polymorph.jpg" alt="Polymorph lands" class="absolute -top-14 w-11 h-11 rounded-lg -translate-x-1/2" style="left:100%">
            <span class="absolute top-6 left-0 text-[14px] text-ink-muted">Too early</span>
            <span class="absolute top-6 left-2/3 text-[14px] text-gold">In time</span>
        </div>
        <button type="button" @click="press()" class="btn-primary w-full !py-4 !text-[17px] justify-center touch-manipulation" x-text="label">Start the cast</button>
        <p class="mt-3 min-h-[26px] font-semibold text-ink" aria-live="polite" x-text="say">Press Fade in the last second of the cast.</p>
        <div class="flex gap-2 mt-2 h-4" aria-hidden="true">
            <template x-for="(hit, k) in tries" :key="k"><span class="w-4 h-4 rounded-full" :class="hit ? 'bg-gold' : 'bg-surface-3'"></span></template>
        </div>
    </section>

    <section class="mt-12 grid md:grid-cols-2 gap-8 items-center">
        <img src="/images/app/improve.webp" width="1600" height="1045" loading="lazy" class="rounded-xl ring-1 ring-white/10 w-full h-auto"
            alt="The new Improve page: Crowd control avoided with Fade, 17% against 23% for stronger players, with moments to watch">
        <div>
            <h2 class="text-[22px] font-bold text-ink">How it works</h2>
            <p class="text-[15px] text-ink-muted mt-3">We go through your games and count how often you had the chance to make a play, like using Fade on a Polymorph, and how often you made it. Then we show the same figure for players of your spec who have a Gladiator season or have reached 2400 in 3v3.</p>
            <ul class="mt-4 space-y-2 text-[15px] text-ink-muted list-disc pl-5 marker:text-gold">
                <li>A gold ring means you made the play. Grey means you missed it.</li>
                <li>The bar shows how far that player's health fell afterwards.</li>
                <li>Press play on a row to watch that part of the game.</li>
            </ul>
        </div>
    </section>

    <section id="plays" class="mt-12 scroll-mt-24" x-data="{ cur: {{ $start }}, specs: @js($specs) }">
        <h2 class="text-[22px] font-bold text-ink">Plays for {{ count($specs) }} specs</h2>
        <p class="text-[15px] text-ink-muted mt-1">Pick your spec to see what it gets measured on. The app uses these same figures.</p>
        <div class="flex flex-wrap gap-2 mt-5">
            @foreach ($specs as $k => $spec)
                <button type="button" @click="cur = {{ $k }}" title="{{ $spec['name'] }}" aria-label="{{ $spec['name'] }}" :aria-pressed="cur === {{ $k }}"
                    class="w-11 h-11 rounded-lg overflow-hidden transition hover:opacity-100" :class="cur === {{ $k }} ? 'ring-2 ring-gold' : 'opacity-60'">
                    @if ($spec['icon'])
                        <img src="{{ $spec['icon'] }}" alt="" class="w-full h-full object-cover">
                    @else
                        <span class="flex w-full h-full items-center justify-center bg-surface-2 text-[13px] font-bold text-ink">{{ Str::substr($spec['name'], 0, 2) }}</span>
                    @endif
                </button>
            @endforeach
        </div>
        <div class="linear-card p-5 sm:p-6 mt-5">
            <h3 class="text-[18px] font-bold text-ink" x-text="specs[cur]?.name" aria-live="polite">{{ $specs[$start]['name'] ?? '' }}</h3>
            <template x-for="p in specs[cur]?.plays ?? []" :key="specs[cur].name + p.title">
                <div class="grid sm:grid-cols-2 gap-x-8 gap-y-3 items-center py-4 border-t border-white/10 first-of-type:mt-3">
                    <div class="flex gap-4 items-center">
                        <img x-show="p.icon" :src="p.icon" alt="" class="w-11 h-11 rounded-lg shrink-0">
                        <div class="min-w-0">
                            <p class="text-[16px] font-bold text-ink" x-text="p.title"></p>
                            <p class="text-[14px] text-ink-muted" x-text="p.how + (p.unit === '%' ? '' : ' Shown per minute.')"></p>
                        </div>
                    </div>
                    <div class="space-y-1.5">
                        <template x-for="[who, rate] in [['Stronger', p.strong], ['Weaker', p.weaker]].filter(r => r[1] !== null)" :key="who">
                            <div class="grid grid-cols-[72px_minmax(0,1fr)_48px] gap-3 items-center text-[14px]">
                                <span class="text-ink-muted" x-text="who"></span>
                                <span class="block h-2.5 rounded-full" :class="who === 'Stronger' ? 'bg-white' : 'bg-ink-subtle'"
                                    :style="'width:' + Math.min(100, rate / (p.unit === '%' ? 100 : Math.max(p.strong, p.weaker ?? 0) * 1.25) * 100) + '%'"></span>
                                <span class="text-right font-bold text-ink" x-text="rate + (p.unit === '%' ? '%' : '')"></span>
                            </div>
                        </template>
                    </div>
                </div>
            </template>
        </div>
        <p class="text-[14px] text-ink-muted mt-4 max-w-3xl">Outlaw Rogue, Augmentation Evoker and the tank specs don't have plays yet because we don't have enough of their games. If there's no "Weaker" bar, we don't have enough of those players either. Combat logs don't record range or line of sight, so some of the chances we count weren't really possible. Don't expect to reach 100%.</p>
    </section>

    <section class="mt-12 grid md:grid-cols-2 gap-8 items-center">
        <div>
            <h2 class="text-[22px] font-bold text-ink">It's on each game as well</h2>
            <p class="text-[15px] text-ink-muted mt-3">Open a game and its Improve tab lists the chances you had in that game. The old Moments tab has moved in here too, under "More moments".</p>
        </div>
        <img src="/images/app/plays.webp" width="1600" height="1045" loading="lazy" class="rounded-xl ring-1 ring-white/10 w-full h-auto" alt="The Improve tab of one 3v3 game">
    </section>

    <section class="mt-12">
        <h2 class="text-[22px] font-bold text-ink mb-4">Also in this version</h2>
        <div class="grid sm:grid-cols-2 gap-4">
            @foreach ([
                ['Your plays against each team', 'When the gates open, This game lists what to look for against the team you\'re facing, like Polymorph to Fade. The same list is on every comp\'s page.'],
                ['Settings in five sections', 'Arena games, recording and WoW Forever each have their own page, and changes save as you make them.'],
                ['Longer WoW Forever clips', 'When a fight carried on after its clip was saved, the longer clip sometimes failed. We found the cause and fixed it.'],
                ['Quieter offline', 'If your internet drops, the app says so once and tries again by itself.'],
            ] as [$head, $text])
                <div class="linear-card p-5">
                    <p class="text-[16px] font-bold text-ink">{{ $head }}</p>
                    <p class="text-[14px] text-ink-muted mt-1">{{ $text }}</p>
                </div>
            @endforeach
        </div>
    </section>
</div>

<script>
    function fadeTry() {
        const CAST = 3000;
        let began = 0;
        return {
            at: 0, label: 'Start the cast', say: 'Press Fade in the last second of the cast.', tries: [],
            press() {
                if (began) {
                    const left = (CAST - (performance.now() - began)) / 1000;
                    return left <= 1
                        ? this.end(true, `Faded with ${Math.max(0, left).toFixed(1)}s to go. It doesn't land.`)
                        : this.end(false, `Too early by ${(left - 1).toFixed(1)}s. It still lands.`);
                }
                began = performance.now();
                this.label = 'Fade';
                this.say = "They're casting…";
                this.tick();
            },
            tick() {
                if (! began || ! this.$root.isConnected) return;
                const done = (performance.now() - began) / CAST;
                this.at = Math.min(done, 1) * 100;
                done >= 1 ? this.end(false, 'Polymorphed. No Fade in time.') : requestAnimationFrame(() => this.tick());
            },
            end(hit, text) {
                began = 0;
                this.tries = [...this.tries, hit].slice(-10);
                this.say = text;
                this.label = 'Go again';
            },
        };
    }
</script>
</x-app-layout>
