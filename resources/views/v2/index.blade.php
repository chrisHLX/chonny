{{-- V2 of Your Games (docs/tools.md, "V2"), on Chriso's PC only: the same pages as /wow/coach in three
     tabs instead of nine. Your games holds the games, the comps faced, uploading and settings; Players
     holds you, your teammates and everyone met (Improve, Teammates and Classes on the current site);
     Tools holds the tools that read games. CoachController picks this view only when V2::on(). --}}
<x-app-layout>
@include('coach.partials.styles')
<style>
    .v2-top { display: flex; align-items: center; gap: 6px; flex-wrap: wrap; }
    .v2-tab { padding: 9px 20px; border-radius: 9999px; font-size: 15px; font-weight: 700; color: #FFFFFF; background: rgba(255,255,255,.07); }
    .v2-tab:hover { background: rgba(255,255,255,.12); }
    .v2-tab.on { color: #000000; background: #FFFFFF; }
    .v2-local { margin-left: auto; font-size: 11px; letter-spacing: .08em; text-transform: uppercase; color: #6B6B6B; }
    .v2-view { display: flex; gap: 4px; margin-bottom: 8px; }
    .v2-view button { padding: 4px 12px; border-radius: 9999px; font-size: 12.5px; font-weight: 600; color: #B3B3B3; }
    .v2-view button:hover { color: #FFFFFF; }
    .v2-view button.on { color: #000000; background: #E8B84B; }
    .v2-group { font-size: 11px; letter-spacing: .08em; text-transform: uppercase; color: #6B6B6B; padding: 10px 10px 4px; }
    .v2-search { width: 100%; background: #121212; border: 1px solid #282828; border-radius: 8px; color: #FFFFFF; padding: 7px 10px; font-size: 13px; margin-bottom: 8px; }
    .v2-search:focus { outline: none; border-color: #6B4E1A; }
    .v2-realm { font-weight: 400; color: #8A8A8A; font-size: 12.5px; }
    .v2-head { display: flex; flex-wrap: wrap; align-items: center; gap: 10px 16px; margin-bottom: 8px; }
    .v2-head.linear-card { padding: 12px 14px; }
    .v2-head .who { font-size: 18px; font-weight: 700; }
    .v2-head .lines { font-size: 13px; color: #B3B3B3; margin-top: 2px; }
    .v2-head .acts { margin-left: auto; display: flex; flex-wrap: wrap; gap: 6px; }
    .v2-bar { display: flex; flex-wrap: wrap; align-items: center; gap: 8px 16px; padding: 10px 14px; margin-top: 8px; font-size: 13px; }
    /* No hero above the tabs, so the list and the page get the screen. */
    .coach-list { max-height: calc(100vh - 140px); }
    .coach-frame { height: calc(100vh - 140px); }
    .coach-frame.v2-short { height: calc(100vh - 190px); }
    @media (max-width: 900px) {
        .coach-list { max-height: 34vh; }
        .coach-frame, .coach-frame.v2-short { height: 72vh; }
    }
</style>

@php
    $bracketOf = fn (string $key) => match (true) { str_starts_with($key, 'shuffle:') => 'Solo Shuffle', str_starts_with($key, '2v2:') => '2v2', default => '3v3' };
    $compGroups = collect($allComps)->groupBy(fn ($c) => $bracketOf($c['key']))->sortBy(fn ($g, $b) => array_search($b, ['3v3', '2v2', 'Solo Shuffle']));
    $start = $newKey || ! $built ? 'upload' : 'games';
@endphp

<script>window.v2People = @json($people);</script>

<div class="min-h-full py-4 px-4 lg:px-6">
    <div class="mx-auto space-y-3" style="max-width: 1500px"
         x-data="{
             tab: 'games', view: @js($start), file: @js($games[0]['file'] ?? null),
             people: window.v2People, q: '', who: @js($people[0]['key'] ?? null), list: [], more: 0,
             // Filtered once per keystroke, with each group's first row marked for its heading: worked out
             // per row instead, 150 rows each filtering 505 people froze the tab.
             filter() {
                 const q = this.q.trim().toLowerCase();
                 const all = this.people.filter(p => ! q || (p.name + ' ' + p.realm + ' ' + p.lines.join(' ')).toLowerCase().includes(q));
                 this.more = Math.max(0, all.length - 150);
                 this.list = all.slice(0, 150).map((p, i, a) => ({ ...p, head: i === 0 || a[i - 1].group !== p.group }));
             },
             person() { return this.people.find(p => p.key === this.who) ?? null },
         }"
         x-init="filter(); $watch('q', () => filter());
                 const h = location.hash;
                 if (['#upload', '#videos', '#youtube'].includes(h)) view = 'upload';
                 const m = h.match(/^#(game|improve)=([\w.-]+\.html)$/);
                 if (m && m[1] === 'game') { view = 'games'; file = m[2] }
                 if (m && m[1] === 'improve') { tab = 'players'; who = people.find(p => p.file === m[2])?.key ?? who }">

        <div class="v2-top">
            @foreach (['games' => 'Your games', 'players' => 'Players', 'tools' => 'Tools'] as $key => $label)
                <button type="button" class="v2-tab" :class="tab === '{{ $key }}' && 'on'" @click="tab = '{{ $key }}'">{{ $label }}</button>
            @endforeach
            <span class="v2-local">V2 &middot; this PC only</span>
        </div>

        {{-- 1. Your games: the games and the comps you faced on the left, the page on the right. Uploading
             and settings open in the same place. --}}
        <div x-show="tab === 'games'" x-cloak>
            <div class="coach">
                <div class="linear-card p-3 coach-list">
                    <div class="v2-view">
                        <button type="button" :class="view === 'games' && 'on'" @click="view = 'games'">Games</button>
                        <button type="button" :class="view === 'comps' && 'on'" @click="view = 'comps'">Comps faced</button>
                        <button type="button" :class="view === 'upload' && 'on'" @click="view = 'upload'" style="margin-left: auto">Upload</button>
                    </div>
                    <div x-show="view !== 'comps'">
                        @forelse ($games as $g)
                            <button type="button" class="coach-item" :class="view === 'games' && file === '{{ $g['file'] }}' && 'on'" @click="view = 'games'; file = '{{ $g['file'] }}'">
                                {{ \Illuminate\Support\Carbon::parse($g['playedAt'])->format('D j M, H:i') }}
                                @if (isset($g['record']))
                                    &middot; <span class="{{ $g['record'][0] > $g['record'][1] ? 'won' : 'lost' }}">{{ count($g['against'] ?? []) ? ($g['record'][0] ? 'Won' : 'Lost') : $g['record'][0].'-'.$g['record'][1] }}</span>
                                @endif
                                <span class="sub">@if (! empty($g['youtube']))<span class="text-gold">&#9654; Video</span> &middot; @endif{{ $g['you'] ?? '' }} &middot; {{ str_replace('Rated ', '', $g['bracket']) }}{{ ! empty($g['against']) ? ' vs '.implode(', ', $g['against']) : '' }}</span>
                            </button>
                        @empty
                            <p class="text-[13px] text-ink-subtle p-2">No games yet. Upload a combat log, or let the app send your games as you play.</p>
                        @endforelse
                    </div>
                    <div x-show="view === 'comps'" x-cloak>
                        @forelse ($compGroups as $bracket => $list)
                            <p class="v2-group">{{ $bracket }}</p>
                            @foreach ($list as $cp)
                                <button type="button" class="coach-item" :class="file === '{{ $cp['file'] }}' && 'on'" @click="file = '{{ $cp['file'] }}'">
                                    {{ $cp['nick'] ? $cp['nick'].' · ' : '' }}{{ preg_replace('/^[^:]+:\s*/', '', $cp['name']) }}
                                    <span class="sub">{{ $cp['games'] }} game{{ $cp['games'] === 1 ? '' : 's' }} &middot; {{ $cp['won'] }}-{{ $cp['lost'] }}</span>
                                </button>
                            @endforeach
                        @empty
                            <p class="text-[13px] text-ink-subtle p-2">None yet.</p>
                        @endforelse
                    </div>
                </div>

                <div>
                    <div x-show="view !== 'upload'">
                        <iframe class="coach-frame" :class="view === 'games' && 'v2-short'" :src="file ? '/wow/coach/page/' + file : 'about:blank'" title="The selected page"></iframe>
                        {{-- Under a game: the same-spec review (the Same spec tab on the current site) and a note. --}}
                        <div x-show="view === 'games' && file" x-data="{ noting: false, sameSpec: @js($sameSpec) }" class="linear-card v2-bar">
                            <a x-show="file && sameSpec[file.replace('.html', '')] !== undefined" :href="file ? '/game-review/' + file.replace('.html', '') : '#'" target="_blank" class="text-gold hover:underline">You against the other player of your spec &#8599;</a>
                            <button type="button" class="text-gold hover:underline" @click="noting = ! noting" x-text="noting ? 'Close the note' : 'Write a note on this game'"></button>
                            @if (session('note_status'))<span class="text-[12.5px] text-emerald-300">{{ session('note_status') }}</span>@endif
                            <div x-show="noting" x-cloak class="w-full">@include('coach.partials.note')</div>
                        </div>
                    </div>
                    <div x-show="view === 'upload'" x-cloak class="space-y-4">
                        @include('coach.partials.upload')
                        @if ($videos->isNotEmpty() || $youtube['configured'])
                            <div class="space-y-2" id="videos">
                                <p class="v2-group !px-0">Your videos</p>
                                @include('coach.partials.videos')
                            </div>
                        @endif
                    </div>
                </div>
            </div>
        </div>

        {{-- 2. Players: you, your teammates and everyone you met, one row a person; their page on the right. --}}
        <div x-show="tab === 'players'" x-cloak>
            <div class="coach">
                <div class="linear-card p-3 coach-list">
                    <input type="search" class="v2-search" x-model="q" placeholder="Find a player or a spec">
                    <template x-for="p in list" :key="p.key">
                        <div>
                            <p class="v2-group" x-show="p.head" x-text="{ you: 'You', mate: 'Your teammates', met: 'Everyone else' }[p.group]"></p>
                            <button type="button" class="coach-item" :class="who === p.key && 'on'" @click="who = p.key">
                                <span :style="'color: ' + p.color" x-text="p.name"></span> <span class="v2-realm" x-text="p.realm"></span>
                                <span class="sub" x-text="p.lines[0] ?? ''"></span>
                            </button>
                        </div>
                    </template>
                    <p x-show="more" class="text-[12.5px] text-ink-subtle p-2" x-text="'And ' + more + ' more. Search to find them.'"></p>
                    <p x-show="list.length === 0" class="text-[12.5px] text-ink-subtle p-2">Nobody by that name in your games.</p>
                </div>

                <div x-show="person()">
                    {{-- Their page names them already, so above a page this is only the Compare button. --}}
                    <div class="v2-head" :class="! person()?.file && 'linear-card'" x-show="person()?.compare.length || ! person()?.file">
                        <div x-show="! person()?.file">
                            <div class="who"><span :style="'color: ' + person()?.color" x-text="person()?.name"></span> <span class="v2-realm" x-text="person()?.realm"></span></div>
                            <div class="lines" x-text="person()?.lines.join(' · ')"></div>
                        </div>
                        <div class="acts">
                            <template x-for="c in person()?.compare ?? []" :key="c.spec">
                                <button type="button" class="btn-primary text-[13px]"
                                        @click="tab = 'tools'; Livewire.dispatch('v2-pick', { character: c.character, spec: c.spec })"
                                        x-text="'Compare with ' + c.yours + (person().compare.length > 1 ? ', ' + c.label : '')"></button>
                            </template>
                        </div>
                    </div>
                    <iframe x-show="person()?.file" class="coach-frame v2-short" :src="person()?.file ? '/wow/coach/page/' + person().file : 'about:blank'" title="The selected player's page"></iframe>
                    <div x-show="person() && ! person().file" class="linear-card p-5">
                        <p class="text-[14px] text-ink" x-text="person()?.name + ' has no page of their own yet.'"></p>
                        <p class="text-[13px] text-ink-muted mt-1" x-show="person()?.best" x-text="'Highest team MMR in your games: ' + person()?.best + '. Last seen ' + person()?.last + '.'"></p>
                    </div>
                </div>
            </div>
        </div>

        {{-- 3. Tools: the tools that read games. --}}
        <div x-show="tab === 'tools'" x-cloak>
            <livewire:v2.workbench :characters="$mine" />
        </div>
    </div>
</div>
</x-app-layout>
