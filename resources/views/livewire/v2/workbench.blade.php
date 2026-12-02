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
        .v2-tool.on { border-color: #C8952C; background: #1E170C; }
        .v2-tool.on .v2-ico { border-color: #E8B84B; box-shadow: 0 0 12px rgba(232,184,75,.35); }
        .v2-tag.ready { background: rgba(232,184,75,.12); color: #E8B84B; }
        /* The bench: action-bar slots. */
        .v2-bench { display: flex; flex-wrap: wrap; align-items: center; gap: 12px 18px; }
        .v2-bench .slot-group { display: flex; flex-direction: column; gap: 4px; }
        .v2-bench .slot-label { font-size: 11px; letter-spacing: .08em; text-transform: uppercase; color: #8A8A8A; }
        .v2-bench .slots { display: flex; gap: 6px; }
        .v2-bench .slot-sub { font-size: 12px; color: #8A8A8A; max-width: 380px; }
        .v2-bench .arrow { color: #6B4E1A; font-size: 22px; }
        .v2-bench button:disabled { opacity: .35; cursor: default; }
        .v2-slot { width: 52px; height: 52px; border-radius: 8px; border: 1px dashed #4A3A1A; background: #0F0F0F; padding: 0; overflow: hidden; }
        .v2-slot.full { border: 1px solid #E8B84B; box-shadow: 0 0 10px rgba(232,184,75,.3); animation: v2-snap .18s ease-out; }
        .v2-slot.full img { width: 100%; height: 100%; object-fit: cover; display: block; }
        .v2-slot.full:hover { opacity: .7; }
        @keyframes v2-snap { from { transform: scale(1.25); opacity: .3; } to { transform: scale(1); opacity: 1; } }
        .v2-gatherer { display: flex; gap: 10px; align-items: flex-start; padding: 10px 0; border-top: 1px solid #232323; font-size: 13.5px; color: #fff; }
        .v2-gatherer + .v2-sides { margin-top: 6px; }
        .v2-tool.empty .v2-ico { border-style: dashed; background: #121212; }
    </style>

    @if ($open === '')
        {{-- The shelf. --}}
        <div class="linear-card p-4 space-y-3">
            @php
                $T = \App\Livewire\V2\Workbench::TOOLS;
            @endphp
            {{-- The bench: gatherers snapped in order, then the reader, then Open. --}}
            <div class="v2-bench">
                <div class="slot-group">
                    <div class="slot-label">Gather</div>
                    <div class="slots">
                        @foreach ($gather as $g)
                            <button type="button" class="v2-slot full" wire:click="snap('{{ $g }}')" title="{{ $T[$g]['name'] }}: click to take it off">
                                <img src="/storage/spell-icons/{{ $T[$g]['icon'] }}" alt="{{ $T[$g]['name'] }}">
                            </button>
                        @endforeach
                        <div class="v2-slot"></div>
                    </div>
                    <div class="slot-sub">{{ $gather ? collect($gather)->map(fn ($g) => $T[$g]['name'])->join(', ', ' and ') : 'Every game, unless you snap a Gather tool here' }}</div>
                </div>
                <span class="arrow">&rarr;</span>
                <div class="slot-group">
                    <div class="slot-label">Read</div>
                    <div class="slots">
                        @if ($reader)
                            <button type="button" class="v2-slot full" wire:click="snap('{{ $reader }}')" title="{{ $T[$reader]['name'] }}: click to take it off">
                                <img src="/storage/spell-icons/{{ $T[$reader]['icon'] }}" alt="{{ $T[$reader]['name'] }}">
                            </button>
                        @else
                            <div class="v2-slot"></div>
                        @endif
                    </div>
                    <div class="slot-sub">{{ $reader ? $T[$reader]['name'] : 'Snap a Read tool here' }}</div>
                </div>
                <span class="arrow">&rarr;</span>
                <button type="button" class="btn-primary text-[13px]" wire:click="openBench" @disabled(! $reader)>Open</button>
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

        @foreach (['gather' => ['Gather games', 'Narrow the games a tool reads; snap as many as you like'], 'read' => ['Read games', 'Run on what the gatherers kept; snap one']] as $k => [$title, $sub])
            @if (isset($tools[$k]))
                <div class="v2-shelf-head"><b>{{ $title }}</b><span>{{ $sub }}</span></div>
                <div class="v2-shelf">
                    @foreach ($tools[$k] as $t)
                        @php
                            $on = in_array($t['key'], $gather, true) || $reader === $t['key'];
                        @endphp
                        @if ($t['built'])
                            <button type="button" class="v2-tool ready {{ $on ? 'on' : '' }}" wire:click="snap('{{ $t['key'] }}')">
                        @else
                            <div class="v2-tool soon">
                        @endif
                            <img class="v2-ico" src="/storage/spell-icons/{{ $t['icon'] }}" alt="">
                            <div>
                                <div class="name">{{ $t['name'] }}</div>
                                <div class="what">{{ $t['what'] }}</div>
                                <div class="foot">
                                    @if (! $t['built'])
                                        <span class="v2-tag soon">Not built yet</span>
                                    @elseif ($on)
                                        <span class="v2-tag open">On the bench</span>
                                    @else
                                        <span class="v2-tag ready">Click to snap on</span>
                                    @endif
                                    @if (! empty($t['note']))<span>{{ $t['note'] }}</span>@endif
                                </div>
                            </div>
                        @if ($t['built'])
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

        @php
            $T = \App\Livewire\V2\Workbench::TOOLS;
        @endphp
        <div class="flex flex-wrap items-center gap-2">
            <button type="button" class="text-[13px] text-gold hover:underline mr-2" wire:click="shelf">&larr; All tools</button>
            @foreach ($gather as $g)
                <img class="v2-ico sm" src="/storage/spell-icons/{{ $T[$g]['icon'] }}" alt="" title="{{ $T[$g]['name'] }}">
            @endforeach
            @if ($gather)<span class="text-[#6B4E1A]">&rarr;</span>@endif
            <img class="v2-ico sm" src="/storage/spell-icons/{{ $T['compare']['icon'] }}" alt="">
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
            <div class="v2-step"><span class="num {{ $sides ? '' : 'off' }}">2</span><span class="name">Which games</span><span class="hint">What the gatherers kept; untick a round to leave it out</span></div>
            @if (! $sides)
                <p class="text-[13px] text-ink-subtle">Pick who to compare first.</p>
            @else
                <div class="flex flex-wrap gap-2 mb-3">
                    @foreach (['3v3' => '3v3', '2v2' => '2v2', 'shuffle' => 'Solo Shuffle', '' => 'Any'] as $key => $label)
                        <button type="button" class="v2-chip {{ $bracket === $key ? 'on' : '' }}" wire:click="$set('bracket', '{{ $key }}')">{{ $label }}</button>
                    @endforeach
                </div>
                @if (! $gather)
                    <p class="text-[12.5px] text-ink-subtle mb-3">Every game in this bracket. Snap a Gather tool on the shelf to narrow them.</p>
                @endif
                @foreach ($gather as $g)
                    <div class="v2-gatherer">
                        <img class="v2-ico sm" src="/storage/spell-icons/{{ $T[$g]['icon'] }}" alt="">
                        <div class="flex-1 min-w-0">
                            <div class="flex items-center gap-2"><b>{{ $T[$g]['name'] }}</b>
                                <button type="button" class="text-[12px] text-ink-subtle hover:text-ink" wire:click="snap('{{ $g }}')">Take off</button></div>
                            @if ($g === 'comp')
                                <div class="flex flex-wrap gap-2 mt-1.5">
                                    @forelse ($settings['comp']['comps'] ?? [] as $c)
                                        <button type="button" class="v2-chip {{ $comp === $c['key'] ? 'on' : '' }}" wire:click="$set('comp', '{{ $comp === $c['key'] ? '' : $c['key'] }}')">
                                            {{ $c['name'] }} <span class="font-normal opacity-70">{{ $c['a'] }} and {{ $c['b'] }}</span>
                                        </button>
                                    @empty
                                        <span class="text-[12.5px] text-ink-subtle">No comp both of them met in these games.</span>
                                    @endforelse
                                </div>
                                <p class="text-[12px] text-ink-subtle mt-1">{{ $comp === '' ? 'Pick a comp. Until then this keeps every game.' : 'Their DPS, with any healer.' }}</p>
                            @elseif ($g === 'rating')
                                <div class="flex flex-wrap items-center gap-2 mt-1.5">
                                    @foreach (\App\Livewire\V2\Workbench::BANDS as $b)
                                        <button type="button" class="v2-chip {{ $band === $b ? 'on' : '' }}" wire:click="$set('band', {{ $b }})">Within {{ $b }}</button>
                                    @endforeach
                                    <span class="text-[12.5px] text-ink-muted">
                                        @if ($settings['rating']['median'] ?? null)
                                            of your median {{ $settings['rating']['median'] }} team MMR: {{ $settings['rating']['min'] }} to {{ $settings['rating']['max'] }}
                                        @else
                                            Your games here have no team MMR, so this keeps every game.
                                        @endif
                                    </span>
                                </div>
                            @elseif ($g === 'situation')
                                <div class="flex flex-wrap items-center gap-2 mt-1.5">
                                    @foreach (['teammate-classes' => 'Same teammate classes', 'opponent-dps' => 'Same opponents'] as $k => $label)
                                        <button type="button" class="v2-chip {{ in_array($k, $match, true) ? 'on' : '' }}" wire:click="toggleMatch('{{ $k }}')">{{ $label }}</button>
                                    @endforeach
                                    @if (isset($settings['situation']))
                                        <span class="text-[12.5px] text-ink-muted">
                                            {{ $settings['situation']['kept'] }} pair{{ $settings['situation']['kept'] === 1 ? '' : 's' }} in {{ $settings['situation']['situations'] }} situation{{ $settings['situation']['situations'] === 1 ? '' : 's' }}{{ $settings['situation']['gap'] !== null ? ', a median '.$settings['situation']['gap'].' MMR apart' : '' }}
                                        </span>
                                    @endif
                                </div>
                            @endif
                        </div>
                    </div>
                @endforeach
                <div class="v2-sides">
                    @foreach ($sides as $i => $side)
                        <details>
                            <summary>
                                <b>{{ $side['name'] }}</b>: {{ $side['in'] }} round{{ $side['in'] === 1 ? '' : 's' }}
                                @if ($side['gathered'] > $side['in'])<span class="text-ink-subtle"> of {{ $side['gathered'] }} gathered</span>@endif
                            </summary>
                            <div class="list">
                                @forelse ($side['rounds'] as $r)
                                    <label class="v2-round {{ $r['left'] || $r['unpaired'] ? 'dim' : '' }}" wire:key="r-{{ $i }}-{{ $r['round'] }}">
                                        <input type="checkbox" @checked(! $r['left']) wire:click="toggleRound({{ $r['round'] }})">
                                        <span>{{ \Illuminate\Support\Carbon::parse($r['played'])->format('j M') }}</span>
                                        <span class="{{ $r['won'] ? 'won' : 'lost' }}">{{ $r['won'] === null ? '?' : ($r['won'] ? 'Won' : 'Lost') }}</span>
                                        <span>{{ $r['mmr'] ?? '' }}</span>
                                        <span class="sub">with {{ $r['with'] }} against {{ $r['against'] }}{{ $r['unpaired'] && ! $r['left'] ? ', no pair' : '' }}</span>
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
