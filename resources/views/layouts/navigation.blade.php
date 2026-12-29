@php
    // The game this page belongs to (2026-10-17, the platform), which picks the menu under the
    // switcher. Since 2026-11-19 Midnight (retail) and Forever are tabs of their own, and a page of no
    // one game keeps the last tab (PlatformController::navGame).
    $navGames = config('platform.games');
    $navGame = \App\Http\Controllers\PlatformController::navGame();
    // The switcher shows the listed games, plus an unlisted one while you are on its page.
    $navSwitch = \App\Http\Controllers\PlatformController::switcher();
@endphp
<aside class="fixed sm:relative inset-y-0 left-0 z-30
              flex flex-col gap-2 w-64 h-screen sm:h-full shrink-0
              bg-frame p-2 sm:p-0
              transition-transform duration-200 ease-in-out sm:translate-x-0"
       :class="sidebarOpen ? 'translate-x-0' : '-translate-x-full'">
    {{-- Spotify's layout (2026-10-11): two rounded panels on black. The top one holds the brand and
         the places everyone goes; the one below is the player's library and the reference pages. --}}
    {{-- 2026-10-27: this panel shrinks and scrolls below the brand rather than squeezing the library
         panel under it to a sliver on a short screen; the library keeps a floor of its own. --}}
    <div class="flex flex-col min-h-0 shrink rounded-lg bg-surface-0">
    <!-- App name -->
    <div class="flex items-center px-5 h-12 shrink-0">
        <a href="{{ route('home') }}" wire:navigate
           class="flex items-center gap-2 hover:opacity-90 transition-opacity">
            <svg class="w-6 h-6 text-gold shrink-0" viewBox="0 0 40 40" fill="none" xmlns="http://www.w3.org/2000/svg">
                <path d="M20 3 L35 11.5 L35 28.5 L20 37 L5 28.5 L5 11.5 Z" stroke="currentColor" stroke-width="2" fill="none" stroke-linejoin="round"/>
                <path d="M11 29 L11 12 L20 20.5 L29 12 L29 29" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" fill="none"/>
                <path d="M15 26 A5 5 0 0 1 25 26" stroke="currentColor" stroke-width="2" stroke-linecap="round" fill="none"/>
            </svg>
            <span class="text-[13px] font-semibold tracking-tight">
                <span class="text-ink">Mind</span><span class="text-gold">Collector</span>
            </span>
            <span class="text-[9px] uppercase tracking-wide text-ink-subtle border border-line-strong rounded px-1 py-0.5 leading-none">Beta</span>
        </a>
    </div>

    <nav class="min-h-0 overflow-y-auto sidebar-scroll px-2 pb-2 space-y-px">
        {{-- Explore: the public site, identical for every visitor. --}}

        {{-- A visitor's home is the public front page; a signed-in player's is in "Your space". --}}
        {{-- Home at the top for everyone, as Spotify's: the dashboard when signed in, the front page otherwise. --}}
        <a href="{{ auth()->check() ? route('dashboard') : route('home') }}" wire:navigate
           class="sidebar-item {{ request()->routeIs('home') || request()->routeIs('dashboard') ? 'active' : '' }}">
                <svg class="w-[18px] h-[18px] shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 12l2-2m0 0l7-7 7 7M5 10v10a1 1 0 001 1h3m10-11l2 2m-2-2v10a1 1 0 01-1 1h-3m-6 0a1 1 0 001-1v-4a1 1 0 011-1h2a1 1 0 011 1v4a1 1 0 001 1m-6 0h6"/>
                </svg>
                Home
        </a>

        {{-- Training (2026-10-23): reasoning lessons across every game, so here beside Home rather than in
             the game switcher. The number is what is waiting for a revisit today. No wire:navigate: the
             lesson page's scripts expect a full page load. Admins only since 2026-10-27: it was Chriso's
             own test, and 10 of its 11 sessions that month were visitors opening it from the menu. The
             page itself stays open to anyone with the link. --}}
        @can('admin')
        @php $navTrainingDue = auth()->user()->trainingDueCount(); @endphp
        <a href="{{ route('training') }}"
           class="sidebar-item {{ request()->routeIs('training', 'training.*') ? 'active' : '' }}">
            <svg class="w-[18px] h-[18px] shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 6.253v13m0-13C10.832 5.477 9.246 5 7.5 5S4.168 5.477 3 6.253v13C4.168 18.477 5.754 18 7.5 18s3.332.477 4.5 1.253m0-13C13.168 5.477 14.754 5 16.5 5c1.747 0 3.332.477 4.5 1.253v13C19.832 18.477 18.247 18 16.5 18c-1.746 0-3.332.477-4.5 1.253"/>
            </svg>
            Training
            @if ($navTrainingDue)<span class="ml-auto text-[10.5px] font-bold rounded-full bg-gold text-black px-1.5 leading-[18px] min-w-[18px] text-center" title="Waiting for a revisit">{{ $navTrainingDue }}</span>@endif
        </a>
        @endcan

        {{-- One link for every admin page (2026-10-19): the pages themselves carry a tab strip
             (admin.partials.tabs), so this replaces the collapsed group that sat below a scroll. --}}
        @can('admin')
            <a href="{{ route('admin.overview') }}" wire:navigate
               class="sidebar-item {{ request()->routeIs('admin.*', 'jobs.dashboard', 'modules.manage', 'modules.create') ? 'active' : '' }}">
                <svg class="w-[18px] h-[18px] shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 19v-6a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2a2 2 0 002-2zm0 0V9a2 2 0 012-2h2a2 2 0 012 2v10m-6 0a2 2 0 002 2h2a2 2 0 002-2m0 0V5a2 2 0 012-2h2a2 2 0 012 2v14a2 2 0 01-2 2h-2a2 2 0 01-2-2z"/>
                </svg>
                Admin
            </a>
        @endcan

        {{-- The games (config/platform.php): one tab each, the page's own game lit in its colour. --}}
        {{-- One row of pills (2026-10-27): the stacked icon-over-name tiles took two rows' height.
             The open tab is lit on every page, the home too, so the menu below always has its tab.
             Not on a phone (2026-11-24, Chriso: too small to tap): the bottom bar's game tabs switch
             there, and the menu below is headed with the game's name. --}}
        {{-- Four games sit two by two (2026-12-29): four across cut the names off. --}}
        <div class="hidden sm:grid {{ count($navSwitch) === 3 ? 'grid-cols-3 rounded-full' : 'grid-cols-2' }} {{ count($navSwitch) > 3 ? 'rounded-2xl' : 'rounded-full' }} gap-0.5 p-1 mt-2 mx-1 bg-surface-1">
            @foreach ($navSwitch as $gSlug => $g)
                @php $gOn = $navGame === $gSlug; @endphp
                <a href="{{ route($g['route']) }}" wire:navigate title="{{ $g['name'] }}{{ $g['status'] === 'soon' ? ' (coming soon)' : '' }}"
                   @if ($gOn) aria-current="true" @endif
                   class="flex items-center justify-center gap-1 rounded-full py-1.5 text-[11.5px] font-semibold transition-colors {{ $gOn ? 'bg-surface-3 text-ink shadow-sm' : 'text-ink-subtle hover:text-ink' }}">
                    <x-mc-icon :name="$g['icon']" class="w-4 h-4 shrink-0" style="color: {{ $gOn || $g['status'] === 'live' ? $g['color'] : '#6A6A6A' }}" />
                    {{ $g['short'] }}
                </a>
            @endforeach
        </div>

        @if ($navGame === 'wow')
        <p class="px-3 pt-3 pb-1 text-[11px] font-bold uppercase tracking-[.12em]" style="color: {{ $navGames['wow']['color'] }}">{{ $navGames['wow']['label'] }}</p>

        {{-- 2026-10-12: the player's games and the app first, then the planning tools. Guides keeps
             Claude's nested under it: NAV ONLY, the two listings stay separate pages (rule 30). --}}
        <a href="{{ route('coach') }}"
           class="sidebar-item {{ request()->routeIs('coach', 'game-review', 'wow.sample') ? 'active' : '' }}">
            <svg class="w-[18px] h-[18px] shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 17v-6m3 6V7m3 10v-4M5 21h14a2 2 0 002-2V5a2 2 0 00-2-2H5a2 2 0 00-2 2v14a2 2 0 002 2z"/>
            </svg>
            Your Games
        </a>

        {{-- The app, the product (2026-10-12): its page, with the download and the steps. --}}
        <a href="{{ route('app') }}" wire:navigate
           class="sidebar-item {{ request()->routeIs('app') || request()->routeIs('app.connect') ? 'active' : '' }} !text-gold hover:!text-gold-light">
            <svg class="w-[18px] h-[18px] shrink-0" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" d="M12 4v12m0 0l-5-5m5 5l5-5M5 20h14"/>
            </svg>
            Get the App
        </a>

        {{-- WoW Forever was a link here from 2026-11-12; since 2026-11-19 it is a tab of its own. --}}

        {{-- Leaderboards (2026-10-21): every comp this season from real games by experience, and
             Blizzard's 3v3 ladder with the comps each player was seen on. Lit on a comp's card too,
             which is where its rows lead. Beside Your games since 2026-10-27: its comps lead to real
             games, and the games are what people come for (the sample game was the second most opened
             page that week). --}}
        <a href="{{ route('leaderboards') }}" wire:navigate
           class="sidebar-item {{ request()->routeIs('leaderboards', 'comps.played') ? 'active' : '' }}">
            <svg class="w-[18px] h-[18px] shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 20V10m6 10V4m6 16v-7m4 7H2"/>
            </svg>
            Leaderboards
        </a>

        {{-- Games on video (2026-10-28): players' uploaded games with their timelines, filtered by comp. --}}
        <a href="{{ route('videos') }}"
           class="sidebar-item {{ request()->routeIs('videos', 'videos.show') ? 'active' : '' }}">
            <svg class="w-[18px] h-[18px] shrink-0" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" d="M15 10l4.55-2.28A1 1 0 0121 8.62v6.76a1 1 0 01-1.45.9L15 14M5 18h8a2 2 0 002-2V8a2 2 0 00-2-2H5a2 2 0 00-2 2v8a2 2 0 002 2z"/>
            </svg>
            Videos
        </a>

        {{-- Player lookup (2026-10-19): any character's ratings, exp, gear and talents. --}}
        <a href="{{ route('players.search') }}" wire:navigate
           class="sidebar-item {{ request()->routeIs('players.*') ? 'active' : '' }}">
            <svg class="w-[18px] h-[18px] shrink-0" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" d="M21 21l-4.35-4.35M10.5 18a7.5 7.5 0 100-15 7.5 7.5 0 000 15z"/>
            </svg>
            Player Lookup
        </a>

        {{-- Latest updates (2026-12-16): each week's spell-data changes by class (GameUpdatesService). --}}
        <a href="{{ route('wow.updates') }}"
           class="sidebar-item {{ request()->routeIs('wow.updates') ? 'active' : '' }}">
            <svg class="w-[18px] h-[18px] shrink-0" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" d="M12 8v4l3 2m6-2a9 9 0 11-18 0 9 9 0 0118 0z"/>
            </svg>
            Latest Updates
        </a>

        <p class="px-3 pt-2.5 pb-0.5 text-[11px] font-bold text-ink-subtle uppercase tracking-[.12em]">Plan</p>
        <a href="{{ route('wow-comps') }}" wire:navigate
           class="sidebar-item {{ request()->routeIs('wow-comps') ? 'active' : '' }}">
            <svg class="w-[18px] h-[18px] shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 20h5v-2a3 3 0 00-5.356-1.857M17 20H7m10 0v-2c0-.656-.126-1.283-.356-1.857M7 20H2v-2a3 3 0 015.356-1.857M7 20v-2c0-.656.126-1.283.356-1.857m0 0a5.002 5.002 0 019.288 0M15 7a3 3 0 11-6 0 3 3 0 016 0zm6 3a2 2 0 11-4 0 2 2 0 014 0zM7 10a2 2 0 11-4 0 2 2 0 014 0z"/>
            </svg>
            3v3 Comps
        </a>

        <a href="{{ route('matchup-lab') }}" wire:navigate
           class="sidebar-item {{ request()->routeIs('matchup-lab') ? 'active' : '' }}">
            <svg class="w-[18px] h-[18px] shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 17l5-6 4 4 5-8 4 5"/>
            </svg>
            Matchup Lab
        </a>

        {{-- 2026-10-18: grouped Plan, Guides, Learn, so five guide-like links no longer sit in one list.
             The spec guides counted from real games (/wow/pvp, 2026-10-16): every spec's PvP talents,
             goes, defensives, what to kick and comps. Arena Kit left the menu 2026-10-27, as most of
             it repeats these; its pages stay, reached from each guide's "talents and kit" link, and this
             item is lit on them. --}}
        <p class="px-3 pt-2.5 pb-0.5 text-[11px] font-bold text-ink-subtle uppercase tracking-[.12em]">Guides</p>
        <a href="{{ route('spec-pvp.index') }}" wire:navigate
           class="sidebar-item {{ request()->routeIs('spec-pvp.*', 'pvp-guides', 'class-guide', 'burst-guides', 'claudes-counters', 'spells.explore') ? 'active' : '' }}">
            <svg class="w-[18px] h-[18px] shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m5.618-4.016A11.955 11.955 0 0112 2.944a11.955 11.955 0 01-8.618 3.04A12.02 12.02 0 003 9c0 5.591 3.824 10.29 9 11.622 5.176-1.332 9-6.03 9-11.622 0-1.042-.133-2.052-.382-3.016z"/>
            </svg>
            PvP Guides
        </a>

        <a href="{{ route('guides.browse') }}" wire:navigate
           class="sidebar-item {{ request()->routeIs('guides.browse') || request()->routeIs('guides.show') ? 'active' : '' }}">
            <svg class="w-[18px] h-[18px] shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 6.253v13m0-13C10.832 5.477 9.246 5 7.5 5S4.168 5.477 3 6.253v13C4.168 18.477 5.754 18 7.5 18s3.332.477 4.5 1.253m0-13C13.168 5.477 14.754 5 16.5 5c1.747 0 3.332.477 4.5 1.253v13C19.832 18.477 18.247 18 16.5 18c-1.746 0-3.332.477-4.5 1.253"/>
            </svg>
            Player Guides
        </a>

        <p class="px-3 pt-2.5 pb-0.5 text-[11px] font-bold text-ink-subtle uppercase tracking-[.12em]">Learn</p>
        <a href="{{ route('wow-quiz') }}" wire:navigate
           class="sidebar-item {{ request()->routeIs('wow-quiz*') ? 'active' : '' }}">
            <svg class="w-[18px] h-[18px] shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8.228 9c.549-1.165 2.03-2 3.772-2 2.21 0 4 1.343 4 3 0 1.4-1.278 2.575-3.006 2.907-.542.104-.994.54-.994 1.093m0 3h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/>
            </svg>
            Class Quizzes
        </a>
        <a href="{{ route('wow-basics') }}" wire:navigate
           class="sidebar-item {{ request()->routeIs('wow-basics') ? 'active' : '' }}">
            <svg class="w-[18px] h-[18px] shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4M7 4h10a2 2 0 012 2v12a2 2 0 01-2 2H7a2 2 0 01-2-2V6a2 2 0 012-2z"/>
            </svg>
            Arena Basics
        </a>
        @elseif ($navGame === 'forever')
            {{-- WoW Forever (2026-11-19): one page, so its menu is that page's parts. Plain links, not
                 wire:navigate, so a part on the same page scrolls rather than reloads. --}}
            @php $navFv = $navGames['forever']; $navFvUrl = route('wow.forever'); @endphp
            <p class="px-3 pt-3 pb-1 text-[11px] font-bold uppercase tracking-[.12em]" style="color: {{ $navFv['color'] }}">{{ $navFv['label'] }}</p>
            <a href="{{ $navFvUrl }}" wire:navigate class="sidebar-item {{ request()->routeIs('wow.forever') ? 'active' : '' }}">
                <x-mc-icon :name="$navFv['icon']" class="w-[18px] h-[18px] shrink-0" style="color: {{ $navFv['color'] }}" />
                Overview
            </a>
            <a href="{{ $navFvUrl }}#start" class="sidebar-item !text-gold hover:!text-gold-light">
                <svg class="w-[18px] h-[18px] shrink-0" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M12 4v12m0 0l-5-5m5 5l5-5M5 20h14"/>
                </svg>
                Get the App
            </a>
            <a href="{{ route('wow.forever.pvp') }}" wire:navigate class="sidebar-item {{ request()->routeIs('wow.forever.pvp') ? 'active' : '' }}">
                <svg class="w-[18px] h-[18px] shrink-0" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M14.5 17.5L3 6V3h3l11.5 11.5M13 19l6-6M16 16l4 4M19 21l2-2"/>
                </svg>
                PvP Guides
            </a>
            <a href="{{ route('wow.forever.crafts') }}" wire:navigate class="sidebar-item {{ request()->routeIs('wow.forever.crafts') ? 'active' : '' }}">
                <svg class="w-[18px] h-[18px] shrink-0" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                    <circle cx="9" cy="9" r="5.5"/>
                    <path stroke-linecap="round" stroke-linejoin="round" d="M15.5 9.6a5.5 5.5 0 11-5.9 5.9"/>
                </svg>
                Crafting Profits
            </a>
            <a href="{{ route('wow.forever.gear') }}" wire:navigate class="sidebar-item {{ request()->routeIs('wow.forever.gear') ? 'active' : '' }}">
                <svg class="w-[18px] h-[18px] shrink-0" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M12 3l7 3v5c0 4.5-3 8.5-7 10-4-1.5-7-5.5-7-10V6l7-3z"/>
                </svg>
                Gear Finder
            </a>

            <p class="px-3 pt-2.5 pb-0.5 text-[11px] font-bold text-ink-subtle uppercase tracking-[.12em]">Auction House addon</p>
            @foreach ([
                ['professions', 'icon-flask', 'Professions'],
                ['auction', 'icon-delta', 'Auction House'],
                ['uses', 'icon-compass', 'Item Uses'],
                ['ledger', 'icon-scroll', 'Your Ledger'],
                ['prices', 'icon-axis-hex', 'Shared Prices'],
            ] as [$navFvId, $navFvIcon, $navFvTitle])
                <a href="{{ $navFvUrl }}#{{ $navFvId }}" class="sidebar-item">
                    <x-mc-icon :name="$navFvIcon" class="w-[18px] h-[18px] shrink-0" />
                    {{ $navFvTitle }}
                </a>
            @endforeach

            <p class="px-3 pt-2.5 pb-0.5 text-[11px] font-bold text-ink-subtle uppercase tracking-[.12em]">The app</p>
            <a href="{{ $navFvUrl }}#pvp" class="sidebar-item">
                <svg class="w-[18px] h-[18px] shrink-0" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M15 10l4.55-2.28A1 1 0 0121 8.62v6.76a1 1 0 01-1.45.9L15 14M5 18h8a2 2 0 002-2V8a2 2 0 00-2-2H5a2 2 0 00-2 2v8a2 2 0 002 2z"/>
                </svg>
                PvP on Video
            </a>
            <a href="{{ $navFvUrl }}#faq" class="sidebar-item">
                <svg class="w-[18px] h-[18px] shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8.228 9c.549-1.165 2.03-2 3.772-2 2.21 0 4 1.343 4 3 0 1.4-1.278 2.575-3.006 2.907-.542.104-.994.54-.994 1.093m0 3h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/>
                </svg>
                Questions
            </a>
        @else
            {{-- A game that is not open yet: its page, what is open already, and what is coming. --}}
            @php $g = $navGames[$navGame]; @endphp
            <p class="px-3 pt-2 pb-1 text-[11px] font-bold uppercase tracking-[.12em]" style="color: {{ $g['color'] }}">{{ $g['name'] }}</p>
            <a href="{{ route($g['route']) }}" wire:navigate class="sidebar-item {{ request()->routeIs($g['route']) ? 'active' : '' }}">
                <x-mc-icon :name="$g['icon']" class="w-[18px] h-[18px] shrink-0" style="color: {{ $g['color'] }}" />
                {{ $g['short'] }} home
            </a>
            @foreach (\App\Http\Controllers\PlatformController::openNow($navGame) as $n)
                <a href="{{ $n['url'] }}" @if (isset($n['route'])) wire:navigate @endif
                   class="sidebar-item {{ isset($n['route']) && request()->routeIs($n['route'], $n['route'].'.*') ? 'active' : '' }}">
                    <span class="w-1.5 h-1.5 rounded-full shrink-0" style="background: {{ $g['color'] }}"></span>
                    {{ $n['title'] }}
                </a>
            @endforeach
            @foreach ($g['coming'] ?? [] as $c)
                <span class="sidebar-item text-[12px] !text-ink-subtle cursor-default">
                    <span class="w-1 h-1 rounded-full bg-current shrink-0"></span>
                    {{ $c['title'] }} <span class="ml-auto text-[10px] uppercase tracking-wide">Soon</span>
                </span>
            @endforeach
        @endif

    </nav>
    </div>

    <div class="flex-1 min-h-[15rem] flex flex-col rounded-lg bg-surface-0 overflow-hidden">
    @auth<p class="px-5 pt-3.5 pb-1 text-[13px] font-bold text-ink-muted">Your library</p>@endauth
    <!-- Scrollable nav body -->
    <div class="flex-1 min-h-0 overflow-y-auto sidebar-scroll py-1 px-2 space-y-px">

        {{-- SIMPLIFIED, 2026-09-14. Every link in this sidebar says "this is something you should
             understand", so it carries only what the site is now about: game plans. Five short
             groups, in this order —
               Your space   the signed-in player's own pages, in one tinted card with their name on it
               Explore      the public site: guides and comps
               Social       friends and guilds
               Class data   the reference pages behind the plans
               Training     diagnostic and quizzes, collapsed until opened (open on its own pages)
             Feedback / Discord / Support moved to one small row at the bottom, and credits/XP into
             the account menu. History: 2026-09-13 moved the arena side above the quiz pages;
             2026-09-14 (earlier) split "Your space" from the public site. --}}
        @auth
            @php
                $navMe = auth()->user();
                $navPendingFriends = $navMe->pendingFriendRequestCount();
            @endphp
            {{-- The name block that headed this list went 2026-10-27: the account menu at the
                 foot of this panel already carries the name, and it cost the list a row. --}}
            <div class="space-y-px">
                <a href="{{ route('guides.index') }}" wire:navigate
                   class="sidebar-item {{ request()->routeIs('guides.index') || request()->routeIs('guides.edit') ? 'active' : '' }}">
                    <svg class="w-[18px] h-[18px] shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z"/>
                    </svg>
                    My Guides
                </a>

                <a href="{{ route('characters.index') }}" wire:navigate
                   class="sidebar-item {{ request()->routeIs('characters.*') ? 'active' : '' }}">
                    <svg class="w-[18px] h-[18px] shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M16 7a4 4 0 11-8 0 4 4 0 018 0zM12 14a7 7 0 00-7 7h14a7 7 0 00-7-7z"/>
                    </svg>
                    My Characters
                </a>

                <a href="{{ route('profile.edit') }}" wire:navigate
                   class="sidebar-item {{ request()->routeIs('profile.*') ? 'active' : '' }}">
                    <svg class="w-[18px] h-[18px] shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10.325 4.317c.426-1.756 2.924-1.756 3.35 0a1.724 1.724 0 002.573 1.066c1.543-.94 3.31.826 2.37 2.37a1.724 1.724 0 001.065 2.572c1.756.426 1.756 2.924 0 3.35a1.724 1.724 0 00-1.066 2.573c.94 1.543-.826 3.31-2.37 2.37a1.724 1.724 0 00-2.572 1.065c-.426 1.756-2.924 1.756-3.35 0a1.724 1.724 0 00-2.573-1.066c-1.543.94-3.31-.826-2.37-2.37a1.724 1.724 0 00-1.065-2.572c-1.756-.426-1.756-2.924 0-3.35a1.724 1.724 0 001.066-2.573c-.94-1.543.826-3.31 2.37-2.37.996.608 2.296.07 2.572-1.065z"/>
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/>
                    </svg>
                    Profile &amp; settings
                </a>
            </div>
        @endauth

        @auth
            <p class="px-3 pt-3 pb-0.5 text-[11px] font-bold text-ink-subtle uppercase tracking-[.12em]">Social</p>

            <a href="{{ route('friends.index') }}" wire:navigate
               class="sidebar-item {{ request()->routeIs('friends.*') ? 'active' : '' }}">
                <svg class="w-[18px] h-[18px] shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M18 9v3m0 0v3m0-3h3m-3 0h-3m-2-5a4 4 0 11-8 0 4 4 0 018 0zM3 20a6 6 0 0112 0v1H3v-1z"/>
                </svg>
                Friends
                @if ($navPendingFriends > 0)
                    <span class="ml-auto badge-gold tabular-nums">{{ $navPendingFriends }}</span>
                @endif
            </a>

            <a href="{{ route('guilds.index') }}" wire:navigate
               class="sidebar-item {{ request()->routeIs('guilds.*') ? 'active' : '' }}">
                <svg class="w-[18px] h-[18px] shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 21h18M5 21V7l7-4 7 4v14M9 21v-6h6v6"/>
                </svg>
                Guilds
            </a>
        @endauth

        @guest
            <p class="px-3 pt-3 text-[12px] text-ink-subtle">Your games, guides and characters live here once you sign in.</p>
        @endguest

        @if ($navGame === 'wow' && auth()->user()?->can('admin'))
        {{-- Lab (2026-10-18): the experimental pages, apart from the product. Claude's guides are
             drafted by a model to be corrected; the two top lists are raw reads of the archive.
             Admins only since 2026-10-27: about 10 sessions a month each, none signed in. The pages
             stay up. --}}
        <p class="px-3 pt-3 pb-0.5 text-[11px] font-bold text-ink-subtle uppercase tracking-[.12em]">Lab</p>
        <a href="{{ route('guides.machine') }}" wire:navigate
           class="sidebar-item text-[12px] {{ request()->routeIs('guides.machine') ? 'active !text-accent' : '' }}">
            <span class="w-1 h-1 rounded-full bg-current shrink-0"></span>
            Claude's Comp Guides
        </a>


        <a href="{{ route('top-damage-rotations') }}" wire:navigate
           class="sidebar-item text-[12px] {{ request()->routeIs('top-damage-rotations') ? 'active !text-accent' : '' }}">
            <span class="w-1 h-1 rounded-full bg-current shrink-0"></span>
            Top Burst Windows
        </a>
        <a href="{{ route('top-cc-chains') }}" wire:navigate
           class="sidebar-item text-[12px] {{ request()->routeIs('top-cc-chains') ? 'active !text-accent' : '' }}">
            <span class="w-1 h-1 rounded-full bg-current shrink-0"></span>
            Top 10 CC Chains
        </a>

        @endif


    </div>

    {{-- Feedback, Discord and Buy me a coffee: one quiet row rather than three full-size nav items.
         They are real, and worth one click, but not worth competing with the site's own pages.
         The coffee link replaced a Stripe checkout button (2026-09-14) and shows for everyone,
         signed in or not, but only once BUYMEACOFFEE_URL is set. --}}
    <div class="shrink-0 px-5 py-1.5 flex items-center gap-3 flex-wrap text-[11.5px] text-ink-subtle">
        <a href="{{ route('feedback.create') }}" wire:navigate class="hover:text-ink transition-colors {{ request()->routeIs('feedback.*') ? 'text-gold' : '' }}">Feedback</a>
        <a href="https://discord.gg/Bk7wEvPRt" target="_blank" rel="noopener noreferrer" class="hover:text-ink transition-colors">Discord</a>
        @if (filled(config('services.buymeacoffee.url')))
            <a href="{{ route('support') }}" target="_blank" rel="noopener noreferrer" class="hover:text-gold transition-colors">&#9749; Buy me a coffee</a>
        @endif
    </div>

    <!-- Footer: the account menu (auth) or sign-in prompt (guest) -->
    <div class="shrink-0 border-t border-line/60">
        @auth
        <!-- User menu -->
        <div x-data="{ open: false }" class="relative px-2 py-1.5 flex items-center gap-1">
            <button @click="open = !open" class="sidebar-item flex-1 min-w-0 justify-between">
                <div class="flex items-center gap-2 min-w-0">
                    <div class="w-5 h-5 rounded-full bg-gold/10 flex items-center justify-center text-[10px] font-semibold text-gold shrink-0">
                        {{ strtoupper(substr(Auth::user()?->name ?? 'U', 0, 1)) }}
                    </div>
                    <span class="truncate">{{ Auth::user()?->name }}</span>
                </div>
                <svg class="w-3 h-3 text-ink-subtle shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 9l4-4 4 4m0 6l-4 4-4-4"/>
                </svg>
            </button>
            {{-- One click, always: signing out used to be behind this menu's popup. --}}
            <form method="POST" action="{{ route('logout') }}" class="shrink-0">
                @csrf
                <button type="submit" title="Sign out" aria-label="Sign out"
                        class="p-2 rounded text-ink-subtle hover:text-ink hover:bg-surface-3 transition-colors">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 16l4-4m0 0l-4-4m4 4H7m6 4v1a3 3 0 01-3 3H6a3 3 0 01-3-3V7a3 3 0 013-3h4a3 3 0 013 3v1"/>
                    </svg>
                </button>
            </form>

            <div x-show="open"
                 @click.away="open = false"
                 x-transition:enter="transition ease-out duration-100"
                 x-transition:enter-start="opacity-0 translate-y-1"
                 x-transition:enter-end="opacity-100 translate-y-0"
                 x-transition:leave="transition ease-in duration-75"
                 x-transition:leave-start="opacity-100 translate-y-0"
                 x-transition:leave-end="opacity-0 translate-y-1"
                 class="absolute bottom-full left-2 right-2 mb-1 bg-surface-2 border border-line rounded-lg shadow-xl overflow-hidden"
                 style="display:none">
                {{-- Credits and XP belong to the quiz side (Training); moved here from a row that sat
                     permanently above this menu on every page. --}}
                <div class="flex items-center justify-between px-3 py-2 border-b border-line text-[11px] text-ink-subtle">
                    <span class="flex items-center gap-1.5">
                        <svg class="w-3 h-3 text-gold shrink-0" fill="currentColor" viewBox="0 0 24 24"><path d="M13 10V3L4 14h7v7l9-11h-7z"/></svg>
                        Credits <span class="text-ink-muted font-medium">{{ $nav_ai_credits }}</span>
                    </span>
                    <span class="flex items-center gap-1.5">
                        <svg class="w-3 h-3 text-emerald-400 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                        XP <span class="text-ink-muted font-medium">{{ $nav_learned_credits }}</span>
                    </span>
                </div>
                <a href="{{ route('profile.edit') }}" wire:navigate
                   class="flex items-center gap-2 px-3 py-2 text-[12px] text-ink-muted hover:text-ink hover:bg-surface-3 transition-colors">
                    <svg class="w-[18px] h-[18px] shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M16 7a4 4 0 11-8 0 4 4 0 018 0zM12 14a7 7 0 00-7 7h14a7 7 0 00-7-7z"/>
                    </svg>
                    Profile &amp; settings
                </a>
                <div class="border-t border-line">
                    <form method="POST" action="{{ route('logout') }}">
                        @csrf
                        <button type="submit"
                                class="flex items-center gap-2 w-full px-3 py-2 text-[12px] text-ink-muted hover:text-ink hover:bg-surface-3 transition-colors">
                            <svg class="w-[18px] h-[18px] shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 16l4-4m0 0l-4-4m4 4H7m6 4v1a3 3 0 01-3 3H6a3 3 0 01-3-3V7a3 3 0 013-3h4a3 3 0 013 3v1"/>
                            </svg>
                            Sign out
                        </button>
                    </form>
                </div>
            </div>
        </div>
        @else
        <!-- Guest: sign-in / register prompt -->
        <div class="px-2 py-2 space-y-1.5">
            <a href="{{ route('register') }}" class="btn-primary w-full">
                Sign up free
            </a>
            <a href="{{ route('login') }}"
               class="sidebar-item w-full justify-center text-[12px] text-ink-muted">
                Sign in
            </a>
        </div>
        @endauth
    </div>
    </div>
</aside>

