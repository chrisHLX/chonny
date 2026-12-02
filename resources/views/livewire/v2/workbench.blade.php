<div class="space-y-3">
    <style>
        .v2-step { display: flex; align-items: baseline; gap: 10px; margin-bottom: 10px; }
        .v2-step .num { width: 24px; height: 24px; border-radius: 9999px; background: #E8B84B; color: #000; font-weight: 800; font-size: 13px; display: inline-flex; align-items: center; justify-content: center; flex-shrink: 0; transform: translateY(-2px); }
        .v2-step .num.off { background: #2A2A2A; color: #8A8A8A; }
        .v2-step .name { font-size: 16px; font-weight: 700; color: #fff; }
        .v2-step .hint { font-size: 12.5px; color: #8A8A8A; }
        .v2-chip { padding: 5px 12px; border-radius: 9999px; font-size: 12.5px; font-weight: 600; color: #fff; background: rgba(255,255,255,.07); }
        .v2-chip.on { color: #000; background: #E8B84B; }
        .v2-input { background: #121212; border: 1px solid #282828; border-radius: 8px; color: #fff; padding: 8px 10px; font-size: 13.5px; width: 100%; }
        .v2-input:focus { outline: none; border-color: #6B4E1A; }
        .v2-who { display: grid; gap: 8px; grid-template-columns: 1fr; align-items: center; }
        @media (min-width: 760px) { .v2-who { grid-template-columns: 1fr auto 1fr; } }
        .v2-who .vs { color: #8A8A8A; font-size: 13px; text-align: center; }
        .v2-sides { display: grid; gap: 8px; grid-template-columns: 1fr; }
        @media (min-width: 760px) { .v2-sides { grid-template-columns: 1fr 1fr; } }
        .v2-sides details { background: #121212; border-radius: 8px; padding: 8px 10px; }
        .v2-sides summary { cursor: pointer; font-size: 13.5px; color: #fff; }
        .v2-sides .list { max-height: 320px; overflow-y: auto; margin-top: 6px; }
        .v2-round { display: flex; gap: 8px; align-items: baseline; font-size: 12.5px; padding: 4px 2px; border-bottom: 1px solid #1f1f1f; color: #E6E6E6; }
        .v2-round.dim { opacity: .4; }
        .v2-round .sub { color: #8A8A8A; }
        .v2-wide { overflow-x: auto; }
        .v2-table { width: 100%; max-width: 760px; font-size: 13px; border-collapse: collapse; }
        .v2-table td, .v2-table th { padding: 6px 8px; border-bottom: 1px solid #232323; text-align: left; }
        .v2-table th { color: #8A8A8A; font-weight: 600; font-size: 11.5px; }
        .v2-table th.n, .v2-table td.n { text-align: right; font-variant-numeric: tabular-nums; white-space: nowrap; }
        .v2-table td.hi { color: #fff; font-weight: 700; }
        .v2-table td.lo { color: #8A8A8A; }
        .v2-label { font-size: 11px; letter-spacing: .08em; text-transform: uppercase; color: #8A8A8A; margin-bottom: 4px; }
        .v2-more > summary { cursor: pointer; font-size: 13.5px; font-weight: 600; color: #E8B84B; }
        .won { color: #6EE7B7; } .lost { color: #FCA5A5; }
        /* The shelf: tools as spellbook entries. Built ones lit and bordered in gold, the rest grey like an unlearned spell. */
        .v2-flow { display: flex; flex-wrap: wrap; align-items: center; gap: 10px 14px; }
        .v2-flow .stage { display: flex; align-items: center; gap: 10px; }
        .v2-flow .stage b { display: block; font-size: 14px; color: #fff; }
        .v2-flow .stage span { display: block; font-size: 12.5px; color: #8A8A8A; }
        .v2-flow .arrow { color: #6B4E1A; font-size: 20px; }
        .v2-ico { width: 52px; height: 52px; border-radius: 8px; border: 1px solid #6B4E1A; box-shadow: inset 0 0 0 1px rgba(0,0,0,.6), 0 2px 8px rgba(0,0,0,.5); object-fit: cover; flex-shrink: 0; }
        .v2-ico.sm { width: 36px; height: 36px; }
        .v2-shelf-head { display: flex; align-items: baseline; gap: 10px; margin: 18px 0 8px; }
        .v2-shelf-head b { font-size: 15px; color: #fff; }
        .v2-shelf-head span { font-size: 12.5px; color: #8A8A8A; }
        .v2-shelf { display: grid; gap: 10px; grid-template-columns: repeat(auto-fill, minmax(290px, 1fr)); }
        .v2-tool { display: flex; gap: 12px; text-align: left; padding: 12px; border-radius: 10px; background: #181818; border: 1px solid #262626; }
        .v2-tool.ready { cursor: pointer; }
        .v2-tool.ready:hover { border-color: #C8952C; background: #1E170C; }
        .v2-tool.ready:hover .v2-ico { border-color: #E8B84B; box-shadow: 0 0 12px rgba(232,184,75,.35); }
        .v2-tool.soon { cursor: default; }
        .v2-tool.soon .v2-ico { filter: grayscale(1) brightness(.55); border-color: #333; }
        .v2-tool.soon .name { color: #B3B3B3; }
        .v2-tool .name { font-size: 14.5px; font-weight: 700; color: #fff; }
        .v2-tool .what { font-size: 12.5px; color: #8A8A8A; line-height: 1.45; margin-top: 3px; }
        .v2-tool .foot { margin-top: 8px; display: flex; gap: 8px; align-items: center; font-size: 11.5px; color: #6B6B6B; }
        .v2-tag { padding: 2px 8px; border-radius: 9999px; font-weight: 700; font-size: 11px; }
        .v2-tag.open { background: #E8B84B; color: #000; }
        .v2-tag.soon { background: #262626; color: #8A8A8A; }
        .v2-tool.empty { border-style: dashed; background: transparent; }
        .v2-tool.empty .v2-ico { border-style: dashed; background: #121212; }
    </style>

    @if ($open === '')
        {{-- The shelf. --}}
        <div class="linear-card p-4 space-y-3">
            <div class="v2-flow">
                <div class="stage"><img class="v2-ico sm" src="/storage/spell-icons/ability_hunter_markedshot.jpg" alt=""><div><b>Gather games</b><span>Yours, a player's, a comp's, a rating's</span></div></div>
                <span class="arrow">&rarr;</span>
                <div class="stage"><img class="v2-ico sm" src="/storage/spell-icons/spell_holy_mindvision.jpg" alt=""><div><b>Read them</b><span>A tool runs on the games you gathered</span></div></div>
                <span class="arrow">&rarr;</span>
                <div class="stage"><img class="v2-ico sm" src="/storage/spell-icons/inv_misc_scrollrolled03d.jpg" alt=""><div><b>See what's different</b><span>And which games show it</span></div></div>
            </div>
            <p class="text-[12.5px] text-ink-muted border-t border-line pt-3">
                <span class="text-ink">You've recorded {{ number_format($recorded) }} games.</span>
                Every tool is free on games you recorded. On other players' games a read will cost credits, paid to whoever recorded them. Credits aren't live yet.
            </p>
        </div>

        <div class="flex flex-wrap gap-2">
            @foreach (['' => 'All tools', 'gather' => 'Gather games', 'read' => 'Read games'] as $key => $label)
                <button type="button" class="v2-chip {{ $kind === $key ? 'on' : '' }}" wire:click="$set('kind', '{{ $key }}')">{{ $label }}</button>
            @endforeach
        </div>

        @foreach (['gather' => ['Gather games', 'Build the set a tool reads'], 'read' => ['Read games', 'Run on the sets you gathered']] as $k => [$title, $sub])
            @if (isset($tools[$k]))
                <div class="v2-shelf-head"><b>{{ $title }}</b><span>{{ $sub }}</span></div>
                <div class="v2-shelf">
                    @foreach ($tools[$k] as $t)
                        @if ($t['open'])
                            <button type="button" class="v2-tool ready" wire:click="openTool('{{ $t['open'] }}')">
                        @else
                            <div class="v2-tool soon">
                        @endif
                            <img class="v2-ico" src="/storage/spell-icons/{{ $t['icon'] }}" alt="">
                            <div>
                                <div class="name">{{ $t['name'] }}</div>
                                <div class="what">{{ $t['what'] }}</div>
                                <div class="foot">
                                    <span class="v2-tag {{ $t['open'] ? 'open' : 'soon' }}">{{ $t['open'] ? 'Open' : 'Not built yet' }}</span>
                                    @if (! empty($t['note']))<span>{{ $t['note'] }}</span>@endif
                                </div>
                            </div>
                        @if ($t['open'])
                            </button>
                        @else
                            </div>
                        @endif
                    @endforeach
                </div>
            @endif
        @endforeach

        @if ($kind === '')
            <div class="v2-shelf-head"><b>Made by players</b><span>Anyone will be able to build a tool</span></div>
            <div class="v2-shelf">
                <div class="v2-tool empty">
                    <div class="v2-ico"></div>
                    <div>
                        <div class="name text-ink-muted">Your tool here</div>
                        <div class="what">Tools players build will sit on this shelf beside ours. Each reads only the games people share, and shows what it read before its answer.</div>
                    </div>
                </div>
            </div>
        @endif
    @elseif (! $own)
        <div class="linear-card p-5">
            <p class="text-[14px] text-ink">Compare needs one of your characters with a spec on record. Upload a game and it shows up here.</p>
        </div>
    @else
        @php
            $short = fn (string $c) => explode('-', $c)[0];
            $pretty = fn (string $l) => str_starts_with($l, 'Presses a free minute: ') ? substr($l, 23).' pressed a free minute' : $l;
            $bracketName = ['3v3' => '3v3', '2v2' => '2v2', 'shuffle' => 'Solo Shuffle', '' => 'any bracket'][$bracket] ?? $bracket;
        @endphp

        <div class="flex items-center gap-3">
            <button type="button" class="text-[13px] text-gold hover:underline" wire:click="openTool('')">&larr; All tools</button>
            <img class="v2-ico sm" src="/storage/spell-icons/spell_holy_mindvision.jpg" alt="">
            <span class="text-[16px] font-bold text-ink">Compare two players</span>
        </div>

        {{-- 1. Who. --}}
        <div class="linear-card p-4">
            <div class="v2-step"><span class="num">1</span><span class="name">Who</span><span class="hint">One of your characters, and another player of its spec</span></div>
            <div class="v2-who">
                <select class="v2-input" wire:model.live="yours">
                    @foreach ($mine as $i => $c)
                        <option value="{{ $i }}">{{ $c['name'] }}, {{ $c['spec'] }}</option>
                    @endforeach
                </select>
                <span class="vs">against</span>
                <input class="v2-input" list="v2-them" wire:model.live.debounce.600ms="them" placeholder="Another {{ $own['spec'] }}, by name">
            </div>
            <datalist id="v2-them">
                @foreach ($players as $p)
                    <option value="{{ $p['character'] }}">{{ $p['rounds'] }} rounds{{ $p['best'] ? ', up to '.$p['best'].' team MMR' : '' }}</option>
                @endforeach
            </datalist>
        </div>

        {{-- 2. Which games. --}}
        <div class="linear-card p-4">
            <div class="v2-step"><span class="num {{ $sides ? '' : 'off' }}">2</span><span class="name">Which games</span><span class="hint">Untick a round to leave it out</span></div>
            @if (! $sides)
                <p class="text-[13px] text-ink-subtle">Pick who to compare first.</p>
            @else
                <div class="flex flex-wrap gap-2 mb-3">
                    @foreach (['3v3' => '3v3', '2v2' => '2v2', 'shuffle' => 'Solo Shuffle', '' => 'Any'] as $key => $label)
                        <button type="button" class="v2-chip {{ $bracket === $key ? 'on' : '' }}" wire:click="$set('bracket', '{{ $key }}')">{{ $label }}</button>
                    @endforeach
                </div>
                <div class="v2-sides">
                    @foreach ($sides as $i => $side)
                        <details>
                            <summary>
                                <b>{{ $side['name'] }}</b>: {{ $side['in'] }} round{{ $side['in'] === 1 ? '' : 's' }}
                                @if (count($side['rounds']) > $side['in'])<span class="text-ink-subtle">, {{ count($side['rounds']) - $side['in'] }} left out</span>@endif
                            </summary>
                            <div class="list">
                                @forelse ($side['rounds'] as $r)
                                    <label class="v2-round {{ $r['left'] ? 'dim' : '' }}" wire:key="r-{{ $i }}-{{ $r['round'] }}">
                                        <input type="checkbox" @checked(! $r['left']) wire:click="toggleRound({{ $r['round'] }})">
                                        <span>{{ \Illuminate\Support\Carbon::parse($r['played'])->format('j M') }}</span>
                                        <span class="{{ $r['won'] ? 'won' : 'lost' }}">{{ $r['won'] === null ? '?' : ($r['won'] ? 'Won' : 'Lost') }}</span>
                                        <span>{{ $r['mmr'] ?? '' }}</span>
                                        <span class="sub">with {{ $r['with'] }} against {{ $r['against'] }}</span>
                                    </label>
                                @empty
                                    <p class="text-[12.5px] text-ink-subtle py-1">No {{ $own['spec'] }} rounds in {{ $bracketName }}.</p>
                                @endforelse
                            </div>
                        </details>
                    @endforeach
                </div>
                <div class="flex flex-wrap items-center gap-3 mt-3">
                    <button type="button" class="btn-primary text-[13px]" wire:click="run" wire:loading.attr="disabled" wire:target="run" @disabled(! $sides[0]['in'] || ! $sides[1]['in'])>
                        {{ $ran ? 'Compare again' : 'Compare' }}
                    </button>
                    <span wire:loading wire:target="run" class="text-[12.5px] text-ink-muted">Reading the games, a few seconds&hellip;</span>
                    @if ($stale)
                        <span class="text-[12.5px] text-gold" wire:loading.remove wire:target="run">Changed since you compared.</span>
                    @endif
                </div>
            @endif
        </div>

        {{-- 3. What's different. --}}
        <div class="linear-card p-4" wire:loading.class="opacity-50" wire:target="run">
            <div class="v2-step"><span class="num {{ $result ? '' : 'off' }}">3</span><span class="name">What's different</span></div>
            @if (! $result)
                <p class="text-[13px] text-ink-subtle">Press Compare to read the games.</p>
            @else
                @php
                    [$sa, $sb] = $result['sides'];
                    [$na, $nb] = [$short($sa['character']), $short($sb['character'])];
                    $rows = collect($holds['rows']);
                    $held = $rows->where('verdict', 'holds');
                    $flips = $rows->where('verdict', 'flips');
                    $isPress = fn ($r) => str_starts_with($r['label'], 'Presses a free minute: ');
                    // Measures first, then presses under one heading, so "a free minute" is said once.
                    $heldGroups = array_filter(['' => $held->reject($isPress), 'Pressed a free minute' => $held->filter($isPress)], fn ($g) => $g->isNotEmpty());
                    $brief = fn ($r) => $isPress($r) ? substr($r['label'], 23).' presses' : str_replace(' a free minute', '', $r['label']);
                @endphp

                @if ($result['cautions'])
                    <ul class="text-[12.5px] text-ink-muted space-y-1 mb-3">
                        @foreach ($result['cautions'] as $c)
                            <li>{{ str_replace([$sa['character'], $sb['character']], [$na, $nb], $c) }}</li>
                        @endforeach
                    </ul>
                @endif

                @if ($held->isEmpty())
                    <p class="text-[13.5px] text-ink">No difference holds in every fair match of these games.</p>
                @else
                    <p class="text-[13px] text-ink-muted mb-2">
                        These hold whoever they played with or against: in all their games, with the same teammates, against the same opponents, and both.
                        They show where to look in the games; the games show why.
                    </p>
                    <div class="v2-wide">
                        <table class="v2-table">
                            <tr><th></th><th class="n">{{ $na }}</th><th class="n">{{ $nb }}</th></tr>
                            @foreach ($heldGroups as $heading => $group)
                                @if ($heading)
                                    <tr><th colspan="3" style="padding-top: 14px">{{ $heading }}</th></tr>
                                @endif
                                @foreach ($group as $row)
                                @php
                                    [$va, $vb] = $row['by']['Every game'] ?? [null, null];
                                @endphp
                                <tr>
                                    <td>{{ $isPress($row) ? substr($row['label'], 23) : $row['label'] }}</td>
                                    <td class="n {{ $row['ahead'] === 0 ? 'hi' : 'lo' }}">{{ \App\Tools\CompareTool::format($va, $row['format']) }}</td>
                                    <td class="n {{ $row['ahead'] === 1 ? 'hi' : 'lo' }}">{{ \App\Tools\CompareTool::format($vb, $row['format']) }}</td>
                                </tr>
                                @endforeach
                            @endforeach
                        </table>
                    </div>
                @endif
                @if ($flips->isNotEmpty())
                    <p class="text-[12.5px] text-ink-muted mt-3">
                        <span class="text-ink">Depends on the games:</span> {{ $flips->map($brief)->implode(', ') }}.
                        Each player is ahead in some matches and behind in others, so the comp decides these more than the player.
                    </p>
                @endif

                <details class="v2-more mt-4">
                    <summary>Everything measured</summary>
                    <div class="space-y-5 mt-3">
                        <div class="v2-wide">
                            <table class="v2-table">
                                <tr><th></th><th class="n">{{ $na }}</th><th class="n">{{ $nb }}</th></tr>
                                <tr><td>Rounds</td><td class="n">{{ $sa['rounds'] }}</td><td class="n">{{ $sb['rounds'] }}</td></tr>
                                <tr><td>Recorded by their own log</td><td class="n">{{ $sa['recordedByThem'] }}</td><td class="n">{{ $sb['recordedByThem'] }}</td></tr>
                                @foreach ($result['measures'] as $m)
                                    <tr><td>{{ $m['label'] }}</td><td class="n">{{ \App\Tools\CompareTool::format($m['a'], $m['format']) }}</td><td class="n">{{ \App\Tools\CompareTool::format($m['b'], $m['format']) }}</td></tr>
                                @endforeach
                            </table>
                        </div>

                        <div>
                            <div class="v2-label">Each match</div>
                            <p class="text-[12px] text-ink-subtle mb-1">
                                {{ $na }} / {{ $nb }} in each. A match with under {{ \App\Tools\WhatHolds::MIN_ROUNDS }} rounds a side doesn't count.
                            </p>
                            <div class="v2-wide">
                                <table class="v2-table" style="max-width: 1000px">
                                    <tr><th></th>
                                        @foreach ($holds['runs'] as $label => $run)
                                            <th class="n">{{ $label }}<br><span class="font-normal">{{ $run['rounds'][0] }} and {{ $run['rounds'][1] }} rounds{{ $run['votes'] ? '' : ', too few' }}</span></th>
                                        @endforeach
                                    </tr>
                                    @foreach ($held->concat($flips) as $row)
                                        <tr><td>{{ $pretty($row['label']) }}</td>
                                            @foreach ($holds['runs'] as $label => $run)
                                                @php $v = $row['by'][$label] ?? null; @endphp
                                                <td class="n">{{ $v ? \App\Tools\CompareTool::format($v[0], $row['format']).' / '.\App\Tools\CompareTool::format($v[1], $row['format']) : '-' }}</td>
                                            @endforeach
                                        </tr>
                                    @endforeach
                                </table>
                            </div>
                        </div>

                        <div>
                            <div class="v2-label">Presses a free minute</div>
                            <div class="v2-wide">
                                <table class="v2-table">
                                    <tr><th></th><th class="n">{{ $na }}</th><th class="n">{{ $nb }}</th></tr>
                                    @foreach (array_slice($result['presses'], 0, 20) as $p)
                                        <tr><td>{{ $p['spell'] }}</td><td class="n">{{ number_format($p['a'], 2) }}</td><td class="n">{{ number_format($p['b'], 2) }}</td></tr>
                                    @endforeach
                                </table>
                            </div>
                            @foreach ($result['merged'] as $spell)
                                <p class="text-[12px] text-ink-subtle mt-1">{{ $spell }} is counted as {{ \App\Tools\CompareTool::SAME_BUTTON[$spell] }}, the same button upgraded.</p>
                            @endforeach
                        </div>

                        @foreach (['healing' => 'Healing and absorbs, by spell', 'damage' => 'Damage, by spell'] as $k => $title)
                            <div>
                                <div class="v2-label">{{ $title }}</div>
                                @foreach ([$na, $nb] as $i => $n)
                                    <p class="text-[12.5px] text-ink-muted"><b class="text-ink">{{ $n }}</b>: {{ collect($result['shares'][$k][$i])->map(fn ($v, $sp) => $sp.' '.round($v * 100).'%')->implode(', ') }}</p>
                                @endforeach
                            </div>
                        @endforeach

                        <div>
                            <div class="v2-label">Defensives, by spell</div>
                            <p class="text-[12px] text-ink-subtle mb-1">Pressed a round, then how many presses came when it was needed, and median health when pressed.</p>
                            @foreach ([$na, $nb] as $i => $n)
                                <p class="text-[12.5px] text-ink-muted"><b class="text-ink">{{ $n }}</b>:
                                    {{ collect($result['defensives'][$i])->map(fn ($d) => $d['spell'].' '.number_format($d['perRound'], 2).' ('.$d['needed'].' of '.$d['pressed'].' needed, '.($d['health'] === null ? '?' : round($d['health']).'%').')')->implode(', ') }}</p>
                            @endforeach
                        </div>

                        <div>
                            <div class="v2-label">PvP talents, share of rounds</div>
                            @foreach ([$sa, $sb] as $i => $s)
                                <p class="text-[12.5px] text-ink-muted"><b class="text-ink">{{ [$na, $nb][$i] }}</b>: {{ collect($s['pvpTalents'])->map(fn ($v, $k) => $k.' '.round($v * 100).'%')->implode(', ') }}</p>
                            @endforeach
                        </div>
                    </div>
                </details>
            @endif
        </div>
    @endif
</div>
