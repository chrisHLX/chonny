{{-- Latest updates (/wow/updates): each spell-data import's changes, by class (GameUpdatesService). --}}
<x-app-layout title="Latest WoW Updates: Spell and Class Changes" description="What changed in World of Warcraft's spells and classes with each game update: cooldowns, damage and healing numbers, buffs and nerfs, by class.">
<div class="max-w-4xl mx-auto px-4 py-6 sm:py-10">

    <section class="page-hero">
        <p class="page-eyebrow">World of Warcraft · Updates</p>
        <h1 class="page-title">Latest updates</h1>
        <p class="text-[16px] text-ink-muted mt-4 max-w-2xl leading-relaxed">
            What changed in the game's spells with each update, read straight from the game's data:
            cooldowns, charges, durations, and the damage and healing numbers behind each ability.
            <span class="text-emerald-400">Green</span> made a spell stronger, <span class="text-red-400">red</span> weaker.
        </p>
    </section>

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
