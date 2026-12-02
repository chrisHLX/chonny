{{-- "Your games" (/wow/coach): every page about the player's own games in one place. See CoachController.
     Layout in its own <style>, not new Tailwind classes, so it never waits on an asset build. --}}
<x-app-layout>
@include('coach.partials.styles')

@php
    // The app's pages need something built; until then the Upload tab is where a player starts.
    $pageTabs = ['games' => 'Games', 'improve' => 'Improve', 'comps' => "Comps You've Faced", 'shuffle' => 'Shuffle', 'teammates' => 'Teammates', 'classes' => 'Classes'];
    $startTab = $newKey || ! $built ? 'upload' : 'games';
@endphp

<div class="min-h-full py-4 px-4 lg:px-6">
    <div class="mx-auto space-y-4" style="max-width: 1500px" x-data="{ tab: @js($startTab), file: @js($games[0]['file'] ?? null) }"
         x-init="if (location.hash === '#videos') tab = 'videos'; if (location.hash === '#upload') tab = 'upload'; if (location.hash === '#youtube') { tab = 'upload'; $nextTick(() => document.getElementById('youtube')?.scrollIntoView()) }
                 {{-- From the home page (2026-11-03): #game=FILE and #improve=FILE open that page. --}}
                 const m = location.hash.match(/^#(game|improve)=([\w.-]+\.html)$/); if (m) { tab = m[1] === 'game' ? 'games' : 'improve'; file = m[2] }">
        <div class="page-hero !py-6">
            <p class="page-eyebrow">Only you can see this page</p>
            <h1 class="page-title">Your Games</h1>
            <p class="text-[14px] text-ink-muted mt-3 max-w-3xl">Every game you've uploaded, where you stand against players of your spec, the comps you've played against and the best player of each spec you've met.</p>
            {{-- Nothing uploaded yet (2026-10-27): real games to open meanwhile, rather than a page that
                 reads as empty. --}}
            @unless ($built)
                <p class="text-[14px] text-ink mt-3 max-w-3xl">
                    Nothing uploaded yet. Meanwhile you can open
                    <a href="{{ route('wow.sample') }}" class="text-gold hover:text-gold-light underline underline-offset-2">an example game</a>,
                    or any comp's games on the
                    <a href="{{ route('leaderboards') }}" wire:navigate class="text-gold hover:text-gold-light underline underline-offset-2">Leaderboards</a>.
                </p>
            @endunless
        </div>

        <div class="flex flex-wrap gap-2">
            @foreach ($pageTabs + ['mirror' => 'Same spec'] + ($videos->isNotEmpty() || $youtube['configured'] ? ['videos' => 'Videos'] : []) + ['upload' => 'Upload'] as $key => $label)
                <button type="button" class="coach-tab" :class="tab === '{{ $key }}' && 'on'" @click="tab = '{{ $key }}'">{{ $label }}</button>
            @endforeach
        </div>

        {{-- The app's pages: a list on the left, the page in a frame on the right. --}}
        <div x-show="['games', 'improve', 'comps', 'shuffle', 'teammates', 'classes'].includes(tab)" x-cloak>
            @if (! $built)
                <div class="linear-card p-6">
                    <p class="text-[16px] text-ink font-bold">No games here yet</p>
                    <p class="text-[14px] text-ink-muted mt-1">
                        Upload a combat log on the <button type="button" class="text-gold hover:underline" @click="tab = 'upload'">Upload</button> tab,
                        or let the MindCollector app send your games as you play.
                    </p>
                </div>
            @else
                <div class="coach">
                    <div class="linear-card p-3 coach-list">
                        <div x-show="tab === 'games'">
                            @foreach ($games as $g)
                                <button type="button" class="coach-item" :class="file === '{{ $g['file'] }}' && 'on'" @click="file = '{{ $g['file'] }}'">
                                    {{ \Illuminate\Support\Carbon::parse($g['playedAt'])->format('D j M, H:i') }}
                                    @if (isset($g['record']))
                                        &middot; <span class="{{ $g['record'][0] > $g['record'][1] ? 'won' : 'lost' }}">{{ count($g['against'] ?? []) ? ($g['record'][0] ? 'Won' : 'Lost') : $g['record'][0].'-'.$g['record'][1] }}</span>
                                    @endif
                                    <span class="sub">@if (! empty($g['youtube']))<span class="text-gold">&#9654; Video</span> &middot; @endif{{ $g['you'] ?? '' }} &middot; {{ str_replace('Rated ', '', $g['bracket']) }}{{ ! empty($g['against']) ? ' vs '.implode(', ', $g['against']) : '' }}</span>
                                </button>
                            @endforeach
                        </div>
                        <div x-show="tab === 'improve'" x-cloak>
                            @foreach ($characters as $ch)
                                <button type="button" class="coach-item" :class="file === '{{ $ch['file'] }}' && 'on'" @click="file = '{{ $ch['file'] }}'">
                                    {{ $ch['name'] }} <span class="sub">{{ $ch['spec'] }} &middot; {{ $ch['games'] }} games</span>
                                </button>
                            @endforeach
                        </div>
                        @foreach (['comps' => $comps, 'shuffle' => $shuffle] as $key => $list)
                            <div x-show="tab === '{{ $key }}'" x-cloak>
                                @forelse ($list as $cp)
                                    <button type="button" class="coach-item" :class="file === '{{ $cp['file'] }}' && 'on'" @click="file = '{{ $cp['file'] }}'">
                                        {{ $cp['nick'] ? $cp['nick'].' · ' : '' }}{{ preg_replace('/^[^:]+:\s*/', '', $cp['name']) }}
                                        <span class="sub">{{ $cp['games'] }} game{{ $cp['games'] === 1 ? '' : 's' }} &middot; {{ $cp['won'] }}-{{ $cp['lost'] }}</span>
                                    </button>
                                @empty
                                    <p class="text-[12px] text-ink-subtle p-2">None yet.</p>
                                @endforelse
                            </div>
                        @endforeach
                        {{-- Who you queue with and your own comps (TeammatesService). --}}
                        <div x-show="tab === 'teammates'" x-cloak>
                            @forelse ($teammates as $mate)
                                <button type="button" class="coach-item" :class="file === '{{ $mate['file'] }}' && 'on'" @click="file = '{{ $mate['file'] }}'">
                                    <span style="color: {{ $mate['color'] ?? 'inherit' }}">{{ $mate['name'] }}</span>
                                    <span class="sub">{{ $mate['games'] }} game{{ $mate['games'] === 1 ? '' : 's' }} &middot; {{ $mate['won'] }}-{{ $mate['lost'] }}</span>
                                </button>
                            @empty
                                <p class="text-[12px] text-ink-subtle p-2">None yet.</p>
                            @endforelse
                        </div>
                        {{-- The strongest player of each spec you met, by class. --}}
                        <div x-show="tab === 'classes'" x-cloak>
                            @forelse ($classes as $class => $players)
                                <p class="text-[11px] uppercase tracking-wider text-ink-subtle px-2 pt-2">{{ $class }}</p>
                                @foreach ($players as $pl)
                                    <button type="button" class="coach-item" :class="file === '{{ $pl['file'] }}' && 'on'" @click="file = '{{ $pl['file'] }}'">
                                        <span style="color: {{ $pl['color'] }}">{{ $pl['name'] }}</span>
                                        <span class="sub">{{ $pl['spec'] }} &middot; {{ $pl['why'] }} &middot; {{ $pl['games'] }} round{{ $pl['games'] === 1 ? '' : 's' }}</span>
                                    </button>
                                @endforeach
                            @empty
                                <p class="text-[12px] text-ink-subtle p-2">None yet.</p>
                            @endforelse
                        </div>
                    </div>
                    <div>
                        <iframe class="coach-frame" :src="file ? '/wow/coach/page/' + file : 'about:blank'" title="The selected page"></iframe>

                        {{-- A note on the game you are looking at (CoachController::note). Only on
                             the Games tab: the other tabs are about a character or a comp, not one
                             game, so there is nothing for a note to attach to. The lobby id is the
                             card's filename without .html, which is what the index is keyed by. --}}
                        <div x-show="tab === 'games' && file" x-cloak class="linear-card p-4 mt-2">
                            @include('coach.partials.note')
                        </div>
                    </div>
                </div>
            @endif
        </div>


        {{-- Same spec: Game Review's lobby reviews (Solo Shuffle, you against the other player of
             your spec), each on its own page. --}}
        <div x-show="tab === 'mirror'" x-cloak class="linear-card p-4">
            <p class="text-[13px] text-ink-muted mb-3">Your Solo Shuffle lobbies, round by round: what every player did, and how you compared with the other player of your spec on talents, gear and stats.</p>
            @forelse ($mirrors as $m)
                <a href="{{ route('game-review', ['id' => $m['id']]) }}" wire:navigate class="coach-item">
                    {{ $m['playedAt'] ? \Illuminate\Support\Carbon::parse($m['playedAt'])->format('D j M, H:i') : '' }}
                    &middot; <span class="{{ $m['record']['won'] > $m['record']['lost'] ? 'won' : 'lost' }}">{{ $m['record']['won'] }}-{{ $m['record']['lost'] }}</span>
                    <span class="sub">{{ $m['you'] }}{{ $m['youSpec'] ? ' · '.$m['youSpec'] : '' }} &middot; {{ str_replace('Rated ', '', $m['bracket'] ?? '') }}</span>
                </a>
            @empty
                <p class="text-[13px] text-ink-subtle">No Solo Shuffle lobbies yet. They'll show up once you upload a log with one in it.</p>
            @endforelse
        </div>

        {{-- Videos (2026-10-28): the games the app uploaded to YouTube, who can watch each, its views,
             its page to share, and whether it is in the video library (VideoController). --}}
        <div x-show="tab === 'videos'" x-cloak class="space-y-2" id="videos">
            @include('coach.partials.videos')
        </div>

        {{-- Upload: in the browser (nothing to install), or from the desktop app with a key. --}}
        <div x-show="tab === 'upload'" x-cloak class="space-y-4">
            @include('coach.partials.upload')
        </div>
    </div>
</div>
</x-app-layout>
