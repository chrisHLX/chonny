{{-- "How do you play?" (App\Livewire\Quizzes\PlaystylePlay). The browser asks the questions; the site works out the result. --}}
<div class="max-w-2xl mx-auto px-4 py-6 sm:py-8" style="--c: {{ $info['color'] }}">

    <a href="{{ route($info['route']) }}" wire:navigate class="flex items-center gap-2.5 mb-5 group w-fit">
        <x-mc-icon :name="$info['icon']" class="w-8 h-8 shrink-0" style="color: var(--c)"/>
        <span>
            <span class="block text-[13px] text-ink group-hover:text-gold transition-colors">{{ $info['name'] }}</span>
            <span class="block text-[11.5px] text-ink-subtle">How do you play?</span>
        </span>
    </a>

    @if (! $result)
        <div wire:key="ask" x-data="playstyleQuiz({ questions: @js($questions), contact: {{ \App\Quiz\Playstyle::CONTACT }}, seconds: 12 })">

            {{-- The race or role --}}
            <div x-show="! role">
                <h1 class="font-display text-3xl text-ink">{{ $data['pick'] }}</h1>
                <p class="text-[14px] text-ink-muted mt-1.5 mb-5">Ten questions, about two minutes. Pick what you'd really do, or write your own. There are no right answers.</p>
                @php $pictures = isset(reset($data['roles'])['image']); @endphp
                <div class="grid {{ $pictures ? 'grid-cols-2 sm:grid-cols-5' : 'sm:grid-cols-3' }} gap-3">
                    @foreach ($data['roles'] as $key => $role)
                        <button type="button" @click="start('{{ $key }}')"
                                class="linear-card relative overflow-hidden text-left transition-transform hover:-translate-y-0.5 {{ $pictures ? 'aspect-[3/4] last:col-span-2 last:aspect-[3/2] sm:last:col-span-1 sm:last:aspect-[3/4]' : 'p-6' }}"
                                @unless ($pictures) style="background: linear-gradient(160deg, {{ $info['color'] }}26, transparent 70%)" @endunless>
                            @if ($pictures)
                                <img src="{{ $role['image'] }}" alt="" class="absolute inset-0 w-full h-full object-cover object-top">
                                <span class="absolute inset-x-0 bottom-0 pt-8 pb-2.5 text-center text-[14px] font-semibold text-white bg-gradient-to-t from-black/90 to-transparent">{{ $role['name'] }}</span>
                            @else
                                <span class="font-display text-2xl text-ink">{{ $role['name'] }}</span>
                            @endif
                        </button>
                    @endforeach
                </div>
            </div>

            {{-- The questions --}}
            <template x-if="role">
                <div>
                    <div class="flex items-center gap-3 mb-5">
                        <button type="button" @click="back()" class="text-[13px] text-ink-muted hover:text-ink py-1.5 pr-2">&larr; Back</button>
                        <div class="flex-1 flex gap-1" aria-hidden="true">
                            <template x-for="n in list.length" :key="n">
                                <span class="h-1 flex-1 rounded-full transition-colors" :style="'background:' + (n <= i + 1 ? 'var(--c)' : '#2A2A2A')"></span>
                            </template>
                        </div>
                        <span class="text-[12.5px] text-ink-muted tabular-nums"><span x-text="i + 1"></span> / <span x-text="list.length"></span></span>
                    </div>
                    <h2 class="text-[19px] sm:text-[21px] font-semibold text-ink leading-snug mb-4" x-text="q.q"></h2>

                    <div x-show="clock !== 'off'" class="mb-4">
                        <div class="h-1.5 rounded-full bg-surface-3 overflow-hidden"><div class="h-full rounded-full origin-left" :class="clock === 'on' && 'quiz-clock'" :style="'background: var(--c); animation-duration: 12s;' + (clock === 'out' ? 'transform: scaleX(0)' : '')"></div></div>
                        <p class="text-[12px] text-ink-muted mt-1.5" x-text="clock === 'on' ? 'First thought. Go.' : 'Time\'s up. Your answer still counts.'"></p>
                    </div>

                    <div class="space-y-2.5">
                        {{-- One question at a time, keyed, so each arrives fresh --}}
                        <template x-for="now in [q]" :key="now.id">
                            <div class="quiz-in">
                                <template x-if="kind === 'map'">
                                    <div class="relative w-full max-w-[440px] mx-auto aspect-square rounded-xl overflow-hidden bg-[#161616] select-none touch-none cursor-pointer"
                                         @pointerdown="grab($event)" @pointermove="drag($event)" @pointerup="drop()" @pointercancel="dragging = null">
                                        @foreach ($game === 'sc2' ? ['bases'] : ['rift', 'lane'] as $scene)
                                            <div x-show="now.play.scene === '{{ $scene }}'" class="absolute inset-0">@include('livewire.quizzes.scenes.'.$scene)</div>
                                        @endforeach
                                        <template x-for="m in now.play.marks ?? []" :key="m[1] + '-' + m[2]">
                                            <span class="absolute -translate-x-1/2 -translate-y-[7px] flex flex-col items-center gap-0.5 pointer-events-none" :style="`left:${m[1]}%;top:${m[2]}%`">
                                                <span class="w-3.5 h-3.5 border-2 border-black/40" :class="m[0] === 'goal' ? 'rounded-sm rotate-45 bg-gold animate-pulse' : (m[0] === 'enemy' ? 'rounded-full bg-[#E5534B]' : 'rounded-full bg-white')"></span>
                                                <span x-show="m[3]" x-text="m[3]" class="text-[10.5px] leading-tight whitespace-nowrap" :class="m[0] === 'enemy' ? 'text-[#FF8F88]' : (m[0] === 'goal' ? 'text-gold' : 'text-ink')"></span>
                                            </span>
                                        </template>
                                        <template x-for="(s, n) in now.play.spots" :key="n">
                                            <button type="button" @click="choose(n)" :disabled="sending" :aria-label="now.options[n]" :aria-pressed="chosen === n"
                                                    class="absolute -translate-x-1/2 -translate-y-[13px] flex flex-col items-center gap-1 rounded-lg focus-visible:outline focus-visible:outline-2 focus-visible:outline-white" :style="`left:${s[0]}%;top:${s[1]}%`">
                                                <span class="w-[26px] h-[26px] rounded-full border-2 border-dashed transition-colors" :style="'border-color:' + (chosen === n ? 'transparent' : '#ffffffaa') + ';background:#00000055'"></span>
                                                <span class="px-1.5 py-0.5 rounded text-[11.5px] sm:text-[12.5px] font-semibold leading-tight whitespace-nowrap" :style="chosen === n ? 'background: var(--c); color: #000' : 'background: #000000b3; color: #fff'" x-text="s[2]"></span>
                                            </button>
                                        </template>
                                        <span class="absolute w-6 h-6 -ml-3 -mt-3 rounded-full border-[3px] border-white shadow-lg pointer-events-none" :class="! dragging && 'transition-all duration-500 ease-out'"
                                              :style="`background:var(--c);left:${token[0]}%;top:${token[1]}%`"></span>
                                    </div>
                                </template>

                                <template x-if="kind === 'slider'">
                                    <div class="rounded-xl bg-surface-1 px-5 py-6">
                                        <input type="range" min="0" max="3" step="any" x-model.number="slide" @input="slid(false)" @change="slid(true)" :disabled="sending"
                                               @keydown.arrow-left.prevent="slide = chosen === null ? 1 : Math.max(0, Math.round(slide) - 1); slid(true)" @keydown.arrow-right.prevent="slide = chosen === null ? 2 : Math.min(3, Math.round(slide) + 1); slid(true)"
                                               class="quiz-slider w-full" :aria-label="now.play.ends.join(' to ')" :aria-valuetext="chosen === null ? 'Not set' : now.options[chosen]">
                                        <div class="flex justify-between text-[12.5px] text-ink-muted mt-2"><span x-text="now.play.ends[0]"></span><span x-text="now.play.ends[1]"></span></div>
                                    </div>
                                </template>

                                {{-- What the spot or the slider stands for, before it's final --}}
                                <template x-if="kind === 'map' || kind === 'slider'">
                                    <div x-show="! own" class="flex items-center gap-3 mt-3 min-h-[52px]">
                                        <p class="flex-1 text-[14.5px]" :class="chosen === null ? 'text-ink-subtle' : 'text-ink'" aria-live="polite"
                                           x-text="chosen === null ? (kind === 'map' ? 'Tap a spot, or drag your marker.' : 'Drag it to where you\'d be.') : now.options[chosen]"></p>
                                        <button type="button" x-show="chosen !== null" @click="pick(chosen)" :disabled="sending" class="btn-primary text-[13px] shrink-0" x-text="last ? 'Finish' : 'Next'"></button>
                                    </div>
                                </template>

                                <template x-if="kind === 'list' || kind === 'clock'">
                                    <div class="space-y-2.5">
                                        <template x-for="n in order" :key="n">
                                            <button type="button" @click="pick(n)" :disabled="sending"
                                                    class="w-full text-left px-4 py-3.5 rounded-xl bg-surface-1 border text-[14.5px] text-ink transition-[background-color,transform] hover:bg-surface-2 active:scale-[.98] disabled:opacity-60"
                                                    :style="'border-color:' + (picked[i] === n ? 'var(--c)' : '#282828')" x-text="now.options[n]"></button>
                                        </template>
                                    </div>
                                </template>
                            </div>
                        </template>
                        <button type="button" x-show="! own && written < {{ \App\Quiz\Playstyle::OWN_MOST }}" @click="openOwn()" :disabled="sending"
                                class="w-full text-left px-4 py-3.5 rounded-xl border border-dashed border-line-strong text-[14.5px] text-ink-muted hover:text-ink transition-colors disabled:opacity-60">Something else&hellip;</button>
                        <form x-show="own" x-cloak @submit.prevent="write()" class="rounded-xl bg-surface-1 border p-3" style="border-color: var(--c)">
                            <label for="own-words" class="sr-only">Your own answer</label>
                            <textarea id="own-words" x-model="text" @input="problem = ''" @keydown.enter.prevent="write()" :disabled="sending" rows="2" maxlength="{{ \App\Quiz\Playstyle::OWN_LENGTH }}" placeholder="What would you do?"
                                      class="w-full resize-none bg-transparent border-0 p-1 text-[16px] text-ink placeholder:text-ink-subtle focus:ring-0 focus:outline-none"></textarea>
                            <div class="flex items-center gap-3 mt-1">
                                <p class="flex-1 text-[11.5px] text-ink-subtle" x-text="problem || 'An AI reads this to score it. Leave out personal details.'" :class="problem && '!text-gold'"></p>
                                <span class="text-[11.5px] text-ink-subtle tabular-nums" x-text="{{ \App\Quiz\Playstyle::OWN_LENGTH }} - text.length"></span>
                                <button type="submit" :disabled="sending" class="btn-primary text-[13px]" x-text="last ? 'Finish' : 'Next'"></button>
                            </div>
                        </form>
                    </div>
                    <p x-show="sending" x-cloak class="text-[13px] text-ink-muted mt-4">Working out your result&hellip;</p>
                    <p x-show="failed" x-cloak class="text-[13px] text-ink-muted mt-4">That didn't send. <button type="button" @click="send()" class="text-gold hover:underline">Try again</button></p>
                </div>
            </template>
        </div>
    @else
        @php
            $s = $result->scales;
            $ends = $data['ends'];
            $corners = ['wait_plan', 'force_plan', 'wait_read', 'force_read'];
            $middle = collect(['tempo', 'plan'])->filter(fn ($k) => abs($s[$k]) < \App\Quiz\Playstyle::MIDDLE)->values();
            $at = fn ($v) => \App\Quiz\Playstyle::spread($v);
            $card = [
                'game' => $info['name'], 'role' => $data['roles'][$result->role]['name'], 'name' => $style['name'], 'line' => $style['line'], 'color' => $info['color'],
                'corners' => array_map(fn ($c) => [$c, $data['styles'][$c]['name']], $corners), 'style' => $result->style, 'ends' => $ends,
                'address' => "mindcollector.com/{$game}/diagnostic", 'notice' => $game === 'lol' ? "MindCollector isn't endorsed by Riot Games." : null,
            ];
        @endphp
        <div wire:key="result-{{ $result->id }}" class="space-y-3">
            <div wire:key="map-{{ md5(json_encode($path)) }}" x-data="playstyleResult({ path: @js($path), fresh: @js($fresh), card: @js($card) })" @click="hidden && finish()" class="linear-card p-5 sm:p-7" style="background: linear-gradient(160deg, {{ $info['color'] }}26, transparent 60%)">
                <p class="text-[12.5px] font-semibold" style="color: var(--c)">{{ $data['roles'][$result->role]['name'] }}</p>
                <div class="relative">
                <p x-show="hidden" x-cloak class="absolute inset-x-0 top-1 font-display text-4xl text-ink-subtle" aria-hidden="true">You are&hellip;</p>
                <div class="transition-all duration-500" :class="hidden && 'opacity-0 translate-y-2'">
                <h1 class="font-display text-4xl text-ink mt-1">{{ $style['name'] }}</h1>
                <p class="text-[15px] text-ink-muted mt-2">{{ $style['line'] }}</p>
                @if ($middle->isNotEmpty())
                    <p class="text-[13px] text-ink-muted mt-2">You were close to the middle{{ $middle->count() === 2 ? '' : ' between '.mb_strtolower($ends[$middle[0]][0]).' and '.mb_strtolower($ends[$middle[0]][1]) }}, so {{ $middle->count() === 2 ? 'you have a bit of all four' : 'you have some of both' }}.</p>
                @endif
                </div>
                </div>

                {{-- The four styles, and where the answers landed --}}
                <div class="mt-6 max-w-[420px] mx-auto">
                    <p class="text-center text-[11.5px] text-ink-muted mb-1.5">{{ $ends['plan'][0] }}</p>
                    <div class="relative grid grid-cols-2 gap-1 aspect-[4/3]" role="img" aria-label="{{ $style['name'] }}">
                        @foreach ($corners as $corner)
                            <div class="flex {{ $loop->index < 2 ? 'items-start' : 'items-end' }} {{ $loop->odd ? 'justify-start text-left' : 'justify-end text-right' }} rounded-lg p-2.5 text-[12px] sm:text-[13px] transition-colors duration-500 {{ $corner === $result->style ? 'text-ink font-semibold' : 'text-ink-subtle' }}"
                                 @if ($corner === $result->style) style="background: {{ $info['color'] }}33" :style="{ background: hidden ? '#1f1f1f' : '{{ $info['color'] }}33' }" :class="hidden && '!text-ink-subtle !font-normal'" @else style="background: #1f1f1f" @endif>{{ $data['styles'][$corner]['name'] }}</div>
                        @endforeach
                        <svg class="absolute inset-0 w-full h-full pointer-events-none" viewBox="0 0 100 100" preserveAspectRatio="none" aria-hidden="true">
                            <polyline :points="trail" fill="none" stroke="{{ $info['color'] }}" stroke-opacity=".55" stroke-width="2" stroke-linejoin="round" vector-effect="non-scaling-stroke"/>
                        </svg>
                        <span class="absolute w-5 h-5 -ml-2.5 -mt-2.5 rounded-full ring-4 ring-black/50 transition-all duration-500" style="background: var(--c); left: {{ $at($s['tempo']) }}%; top: {{ $at($s['plan']) }}%" :style="{ left: at.x + '%', top: at.y + '%' }"></span>
                    </div>
                    <p class="text-center text-[11.5px] text-ink-muted mt-1.5">{{ $ends['plan'][1] }}</p>
                    <div class="flex justify-between text-[11.5px] text-ink-muted -mt-4"><span>&larr; {{ $ends['tempo'][0] }}</span><span>{{ $ends['tempo'][1] }} &rarr;</span></div>
                    <div class="flex items-center justify-center gap-5 mt-4 h-8 text-[13px]">
                        <span x-show="playing" x-cloak class="text-ink-muted tabular-nums" x-text="step ? `Answer ${step}` : 'Start'"></span>
                        <button type="button" x-show="! playing" @click="replay()" class="text-ink-muted hover:text-ink py-1.5">Replay</button>
                        <button type="button" x-show="! playing" @click="share()" :disabled="saving" class="text-gold hover:underline py-1.5" x-text="saving ? 'Making it…' : 'Share as a picture'">Share as a picture</button>
                    </div>
                </div>

                <div class="grid sm:grid-cols-2 gap-x-8 gap-y-5 mt-7">
                    @foreach (['risk', 'split'] as $scale)
                        <div>
                            <div class="relative h-1.5 rounded-full bg-surface-3">
                                <span class="absolute left-1/2 -top-1 w-px h-3.5 bg-line-strong"></span>
                                <span class="absolute -top-[5px] w-4 h-4 -ml-2 rounded-full" style="background: var(--c); left: {{ $at($s[$scale]) }}%"></span>
                            </div>
                            <div class="flex justify-between mt-2.5 text-[12px]">
                                <span class="{{ $s[$scale] < 0 ? 'text-ink' : 'text-ink-subtle' }}">{{ $ends[$scale][0] }}</span>
                                <span class="{{ $s[$scale] > 0 ? 'text-ink' : 'text-ink-subtle' }}">{{ $ends[$scale][1] }}</span>
                            </div>
                        </div>
                    @endforeach
                </div>
            </div>

            {{-- The AI's paragraph: comes after the page, and takes no room when there isn't one --}}
            <div wire:key="note-{{ md5(json_encode($result->readings)) }}" x-data="{ note: @js($result->note), waiting: @js($result->note === null) }"
                 x-init="if (waiting) $wire.note().then(t => note = t).catch(() => {}).finally(() => waiting = false)"
                 x-show="note || waiting" class="linear-card p-5">
                <p class="text-[13px] font-semibold text-ink mb-2">Your answers side by side</p>
                <p x-show="note" x-text="note" class="text-[14.5px] text-ink-muted leading-relaxed"></p>
                <div x-show="waiting" class="space-y-2 animate-pulse"><div class="h-3 rounded bg-surface-3"></div><div class="h-3 rounded bg-surface-3 w-4/5"></div></div>
                <p x-show="note" class="text-[11.5px] text-ink-subtle mt-2.5">Written by AI from your answers.</p>
            </div>

            @if ($own)
                <div class="linear-card p-5">
                    <p class="text-[13px] font-semibold text-ink mb-3">How we read your own answers</p>
                    <div class="space-y-5">
                        @foreach ($own as $i => $o)
                            <div wire:key="own-{{ $i }}-{{ $o['pick'] }}" x-data="{ open: false }">
                                <p class="text-[12.5px] text-ink-muted">{{ $o['q'] }}</p>
                                @if ($o['a'] !== '')<p class="text-[14px] text-ink mt-0.5 break-words">{{ $o['a'] }}</p>@endif
                                <div class="flex flex-wrap items-center gap-1.5 mt-2">
                                    @forelse ($o['means'] as $m)
                                        <span class="px-2.5 py-0.5 rounded-full text-[12px] text-ink" style="background: {{ $info['color'] }}33">{{ $m }}</span>
                                    @empty
                                        <span class="px-2.5 py-0.5 rounded-full text-[12px] text-ink-muted bg-surface-3">Not counted</span>
                                    @endforelse
                                    <button type="button" @click="open = ! open" class="text-[12px] text-gold hover:underline ml-1 py-1">{{ $o['means'] ? 'Not what you meant?' : 'Pick the closest' }}</button>
                                </div>
                                <div x-show="open" x-cloak class="space-y-1.5 mt-2.5">
                                    @foreach ($o['options'] as $n => $text)
                                        <button type="button" wire:click="closest({{ $i }}, {{ $n }})" wire:loading.attr="disabled" class="block w-full text-left px-3.5 py-2.5 rounded-lg bg-surface-2 border text-[13.5px] text-ink hover:bg-surface-3" style="border-color: {{ $o['pick'] === $n ? $info['color'] : '#282828' }}">{{ $text }}</button>
                                    @endforeach
                                </div>
                            </div>
                        @endforeach
                    </div>
                </div>
            @endif

            @if ($because)
                <div class="linear-card p-5">
                    <p class="text-[13px] font-semibold text-ink mb-3">What made you {{ preg_match('/^[AEIOU]/', $style['name']) ? 'an' : 'a' }} {{ $style['name'] }}</p>
                    <div class="space-y-3.5">
                        @foreach ($because as $b)
                            <div class="pl-3 border-l-2" style="border-color: var(--c)">
                                <p class="text-[12.5px] text-ink-muted">{{ $b['q'] }}</p>
                                <p class="text-[14px] text-ink mt-0.5">{{ $b['a'] }}</p>
                            </div>
                        @endforeach
                    </div>
                </div>
            @endif

            <div class="linear-card p-5">
                <p class="text-[13px] font-semibold text-gold mb-1.5">Try the other way</p>
                <p class="text-[14.5px] text-ink">{{ $style['try'] }}</p>
            </div>

            <div class="linear-card p-5 flex flex-wrap items-center gap-x-4 gap-y-3">
                <p class="text-[14px] text-ink flex-1 min-w-[180px]">{{ $result->fits ? 'Thanks, that helps us fix the questions.' : 'Does this sound like you?' }}</p>
                <div class="flex gap-2">
                    @foreach (['yes' => 'Yes', 'partly' => 'Partly', 'no' => 'No'] as $key => $label)
                        <button type="button" wire:click="fits('{{ $key }}')" class="px-4 py-1.5 rounded-full text-[13px] font-semibold transition-colors {{ $result->fits === $key ? 'bg-white text-black' : 'bg-surface-3 text-ink hover:bg-line-strong' }}">{{ $label }}</button>
                    @endforeach
                </div>
            </div>

            <div class="linear-card p-5">
                <p class="text-[14px] text-ink-muted">This is how you say you play. When {{ $game === 'sc2' ? 'replay' : 'game' }} reviews open, you can check it against your real games.</p>
                <div class="flex flex-wrap gap-2 mt-4">
                    <a href="{{ route($info['route']) }}#notify" class="btn-primary text-[13px]">Tell me when they open</a>
                    @if ($game === 'sc2')<a href="{{ route('sc2-quiz', ['race' => $result->role]) }}" wire:navigate class="btn-secondary text-[13px]">Try the {{ $data['roles'][$result->role]['name'] }} quiz</a>@endif
                    <button type="button" wire:click="again" class="btn-ghost text-[13px]">Start again</button>
                </div>
            </div>
        </div>
    @endif

    {{-- SC2's notice opens with the screenshot on its card, which isn't on this page. --}}
    @if (! empty($info['notice']))<p class="text-[11px] leading-relaxed text-ink-subtle mt-6">{{ \Illuminate\Support\Str::after($info['notice'], 'All rights reserved. ') }}</p>@endif
</div>
