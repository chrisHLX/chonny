{{-- Latest updates (/wow/updates): Blizzard's posts as context entries (ContextLibrary, docs/context.md), then
     each spell-data import's changes, by class (GameUpdatesService). --}}
<x-app-layout title="Latest WoW Updates: Blizzard Posts, Spell and Class Changes" description="What changed in World of Warcraft and WoW: Forever: Blizzard's hotfixes and class tuning, and the spell changes in the game's own data, by class.">
<div class="max-w-4xl mx-auto px-4 py-6 sm:py-10">

    <section class="page-hero">
        <p class="page-eyebrow">World of Warcraft · Updates</p>
        <h1 class="page-title">Latest updates</h1>
        <p class="text-[16px] text-ink-muted mt-4 max-w-2xl leading-relaxed">
            What Blizzard announced and changed, retail and WoW: Forever, and what changed in the game's own spell data.
            <span class="text-emerald-400">Green</span> made something stronger, <span class="text-red-400">red</span> weaker.
        </p>
    </section>

    @php
        $aboutLabels = ['class' => 'Classes', 'pvp' => 'PvP', 'item' => 'Items', 'profession' => 'Professions', 'raid' => 'Raids',
            'dungeon' => 'Dungeons', 'economy' => 'Economy', 'event' => 'Events', 'system' => 'Systems'];
        $gameLabels = ['retail' => 'Retail', 'forever' => 'Forever', 'both' => 'Retail and Forever'];
        $changeLabels = ['buff' => 'stronger', 'nerf' => 'weaker', 'new' => 'new', 'removed' => 'removed', 'fix' => 'fix'];
    @endphp

    <section id="blizzard" class="mt-10" x-data="{ game: 'all' }">
        <div class="flex items-baseline gap-4 flex-wrap">
            <h2 class="font-display text-[24px] text-ink">From Blizzard</h2>
            <div class="flex gap-1.5 text-[13px]">
                @foreach (['all' => 'All', 'retail' => 'Retail', 'forever' => 'Forever'] as $key => $label)
                    <button type="button" class="px-2.5 py-1 rounded border border-line" :class="game === '{{ $key }}' ? 'text-gold border-gold' : 'text-ink-muted'" @click="game = '{{ $key }}'">{{ $label }}</button>
                @endforeach
            </div>
        </div>
        <p class="text-[13px] text-ink-subtle mt-2 max-w-2xl leading-relaxed">
            Blizzard's posts, checked every few days and read for what changes for players. Each line is a summary of the
            post; the post itself, linked, is the authority.
        </p>

        @forelse ($posts as $post)
            @php
                $groups = [];
                foreach ($post['facts'] as $fact) {
                    $group = $fact['class'] ?: ($aboutLabels[$fact['about']] ?? 'Other');
                    $groups[$group][] = $fact;
                }
                $show = "game === 'all' || game === '".$post['game']."' || '".$post['game']."' === 'both'";
                $open = $loop->index < 3 ? 'true' : 'false';
            @endphp
            <article class="mt-5 linear-card p-5 sm:p-6" id="post-{{ $post['id'] }}" x-show="{{ $show }}" x-data="{ open: {{ $open }} }">
                <button type="button" class="w-full text-left" @click="open = !open">
                    <p class="text-[12px] text-ink-subtle">
                        {{ \Illuminate\Support\Carbon::parse($post['published'])->format('j M Y') }}
                        &middot; {{ $gameLabels[$post['game']] ?? $post['game'] }}
                        &middot; {{ str_replace('-', ' ', $post['kind']) }}
                        @if ($post['update'] ?? false) &middot; added to an earlier post @endif
                    </p>
                    <h3 class="font-display text-[19px] text-ink mt-1 leading-snug flex items-baseline gap-3">
                        <span>{{ $post['title'] }}</span>
                        <span class="text-[13px] text-ink-subtle ml-auto shrink-0" x-text="open ? 'Hide' : 'Show'"></span>
                    </h3>
                </button>
                <p class="text-[14px] text-ink-muted mt-2 leading-relaxed">{{ $post['summary'] }}</p>

                <div x-show="open" x-cloak class="mt-4 space-y-5">
                    @foreach ($groups as $group => $facts)
                        <div>
                            <h4 class="text-[13.5px] font-semibold text-ink border-b border-line pb-1">{{ $group }}</h4>
                            <ul class="mt-2 space-y-1.5">
                                @foreach ($facts as $fact)
                                    @php
                                        $tone = ['buff' => 'text-emerald-400', 'nerf' => 'text-red-400'][$fact['change']] ?? 'text-ink-subtle';
                                        $linked = $fact['spells'] ?? [];
                                    @endphp
                                    <li class="text-[13px] text-ink-muted leading-relaxed flex gap-2">
                                        @if ($linked !== [])
                                            @php $first = reset($linked); @endphp
                                            @if ($first['icon'])
                                                <img src="/storage/spell-icons/{{ $first['icon'] }}" alt="" loading="lazy" class="w-5 h-5 rounded border border-line shrink-0 mt-0.5">
                                            @endif
                                        @endif
                                        <span>
                                            @if (($fact['date'] ?? null) && $fact['date'] !== substr($post['published'], 0, 10))
                                                <span class="text-ink-subtle text-[11.5px] mr-1">{{ \Illuminate\Support\Carbon::parse($fact['date'])->format('j M') }}</span>
                                            @endif
                                            @if (isset($changeLabels[$fact['change']]))
                                                <span class="{{ $tone }} text-[11.5px] uppercase tracking-wide mr-1">{{ $changeLabels[$fact['change']] }}</span>
                                            @endif
                                            {{ $fact['text'] }}
                                            @foreach ($linked as $name => $spell)
                                                <a href="{{ route('spell.show', $spell['id']) }}" class="text-[12px] text-gold hover:underline ml-1">{{ $name }}</a>
                                            @endforeach
                                        </span>
                                    </li>
                                @endforeach
                            </ul>
                        </div>
                    @endforeach
                    <p class="text-[12.5px]">
                        <a href="{{ $post['source']['url'] }}" class="text-gold hover:underline" target="_blank" rel="noopener">Read Blizzard's post &rarr;</a>
                        <span class="text-ink-subtle">by {{ $post['source']['author'] }}</span>
                    </p>
                </div>
            </article>
        @empty
            <div class="mt-5 linear-card p-6 text-[14px] text-ink-muted">No Blizzard posts read yet.</div>
        @endforelse
    </section>

    <h2 class="font-display text-[24px] text-ink mt-12" id="data">In the game's data</h2>
    <p class="text-[13px] text-ink-subtle mt-2 max-w-2xl leading-relaxed">
        What changed in the game's spells with each update, read straight from the game's data: cooldowns, charges,
        durations, and the damage and healing numbers behind each ability.
    </p>

    @forelse ($updates as $u)
        @php $id = 'update-'.$u['update']->id; @endphp
        <section class="mt-8 linear-card p-5 sm:p-6" id="{{ $id }}" x-data="{ open: {{ $loop->first ? 'true' : 'false' }} }">
            <button type="button" class="w-full text-left" @click="open = !open">
                <p class="text-[12px] text-ink-subtle">
                    {{ $u['update']->created_at->format('j M Y') }}
                    @if ($u['update']->build_version) &middot; build {{ $u['update']->build_version }} @endif
                </p>
                <h2 class="font-display text-[21px] text-ink mt-1 leading-snug flex items-baseline gap-3 flex-wrap">
                    <span>{{ $u['spells'] }} {{ Str::plural('spell', $u['spells']) }} changed</span>
                    @if ($u['buffs']) <span class="text-[14px] text-emerald-400">{{ $u['buffs'] }} stronger</span> @endif
                    @if ($u['nerfs']) <span class="text-[14px] text-red-400">{{ $u['nerfs'] }} weaker</span> @endif
                    <span class="text-[13px] text-ink-subtle ml-auto" x-text="open ? 'Hide' : 'Show'"></span>
                </h2>
            </button>

            <div x-show="open" x-cloak class="mt-4 space-y-6">
                @foreach ($u['classes'] as $class)
                    <div>
                        <h3 class="text-[14px] font-semibold text-ink border-b border-line pb-1.5 flex gap-3">
                            {{ $class['name'] }}
                            <span class="font-normal text-ink-subtle">
                                {{ count($class['spells']) }} {{ Str::plural('spell', count($class['spells'])) }}@if ($class['buffs']) · <span class="text-emerald-400">{{ $class['buffs'] }} stronger</span>@endif @if ($class['nerfs']) · <span class="text-red-400">{{ $class['nerfs'] }} weaker</span>@endif
                            </span>
                        </h3>
                        <div class="mt-2 space-y-2.5">
                            @foreach ($class['spells'] as $entry)
                                <div class="flex gap-2.5">
                                    <x-spell-icon :spell="$entry['spell']" size="w-6 h-6"/>
                                    <div class="min-w-0">
                                        <a href="{{ route('spell.show', $entry['spell']->id) }}" class="text-[13.5px] text-ink hover:text-gold">{{ $entry['spell']->display_name }}</a>
                                        <ul class="text-[12.5px] text-ink-muted mt-0.5 space-y-0.5">
                                            @foreach ($entry['rows'] as $row)
                                                <li>
                                                    {{ $row['label'] }}
                                                    <span class="tabular-nums">{{ $row['old'] }}</span> &rarr;
                                                    <span class="tabular-nums {{ $row['buff'] === true ? 'text-emerald-400' : ($row['buff'] === false ? 'text-red-400' : 'text-gold') }}">{{ $row['new'] }}</span>
                                                    @if ($row['pct']) <span class="text-ink-subtle">({{ $row['pct'] }})</span> @endif
                                                </li>
                                            @endforeach
                                        </ul>
                                    </div>
                                </div>
                            @endforeach
                        </div>
                    </div>
                @endforeach

                @if ($u['reworded'])
                    <p class="text-[12.5px] text-ink-subtle">Tooltip wording changed on {{ $u['reworded'] }} more {{ Str::plural('spell', $u['reworded']) }}, with no number changing.</p>
                @endif
            </div>
        </section>
    @empty
        <div class="mt-8 linear-card p-6 text-[14px] text-ink-muted">No game updates recorded yet.</div>
    @endforelse

    <p class="text-[12.5px] text-ink-subtle mt-8 leading-relaxed">
        Checked every week against SimulationCraft's copy of the game data. A number that moved in a tooltip is listed
        as it reads in the game; the spell's own page has the full text.
    </p>
</div>
</x-app-layout>
