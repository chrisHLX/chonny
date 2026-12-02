{{-- The app first: for a new player it is the way in. --}}
<a href="{{ route('app') }}" class="linear-card p-5 flex items-center gap-4 group">
    <span class="w-11 h-11 rounded-full bg-gold text-black flex items-center justify-center shrink-0 group-hover:scale-105 transition">
        <svg class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M12 4v12m0 0l-5-5m5 5l5-5M5 20h14"/></svg>
    </span>
    <span class="flex-1">
        <span class="block text-[15px] text-ink font-bold">Get the app for Windows</span>
        <span class="block text-[13px] text-ink-muted">It sends each game as you play, so you never upload by hand.</span>
    </span>
</a>

<livewire:games-upload/>

@if ($newKey)
    <div class="linear-card p-4 border-gold-muted">
        <p class="text-[14px] text-ink font-bold">Your app key</p>
        <p class="text-[13px] text-ink-muted mt-1">Paste it into the MindCollector app under Settings. We only show it once.</p>
        <p class="mt-2 font-mono text-[13px] text-gold-light select-all break-all">{{ $newKey }}</p>
    </div>
@endif


<div class="linear-card p-4 flex flex-col sm:flex-row sm:items-center gap-3">
    <div class="flex-1">
        <p class="text-[14px] text-ink font-bold">Or make a key by hand</p>
        <p class="text-[13px] text-ink-muted">
            @if ($keyCount > 0)
                {{ $keyCount === 1 ? 'One computer is' : $keyCount.' computers are' }} connected, the last {{ \Illuminate\Support\Carbon::parse($keyMadeAt)->diffForHumans() }}. Each keeps its own key, up to {{ \App\Models\User::COACH_KEYS }}.
            @else
                The app connects itself when you click Connect in it. A key here is only for setting it up by hand.
            @endif
        </p>
        @if ($keysStatus)
            <p class="text-[13px] text-gold-light mt-1">{{ $keysStatus }}</p>
        @endif
    </div>
    <form method="POST" action="{{ route('coach.key') }}">
        @csrf
        <button type="submit" class="btn-secondary text-[13px]">Make a key</button>
    </form>
    @if ($keyCount > 0)
        <form method="POST" action="{{ route('coach.keys.forget') }}" onsubmit="return confirm('Disconnect every computer? Each will need to connect again.')">
            @csrf
            <button type="submit" class="btn-secondary text-[13px]">Disconnect every computer</button>
        </form>
    @endif
</div>

{{-- The shared averages, and the way out of them (2026-10-12). --}}
<div id="privacy" class="linear-card p-4 flex flex-col sm:flex-row sm:items-center gap-3">
    <div class="flex-1">
        <p class="text-[14px] text-ink font-bold">Your games in the shared averages</p>
        <p class="text-[13px] text-ink-muted">
            Your games are only shown to you. Unless you opt out, they're also counted, without
            any names, in the averages every player is compared with (damage per spec, how often
            a go kills, and so on).
            <span class="text-ink">{{ $pooled ? 'Yours are counted.' : 'Yours are not counted.' }}</span>
        </p>
        @if (session('pool_status'))<p class="text-[13px] text-emerald-300 mt-1">{{ session('pool_status') }}</p>@endif
    </div>
    <form method="POST" action="{{ route('coach.pool') }}">
        @csrf
        <input type="hidden" name="share" value="{{ $pooled ? '0' : '1' }}">
        <button type="submit" class="btn-secondary text-[13px]">{{ $pooled ? 'Leave mine out' : 'Count mine again' }}</button>
    </form>
</div>

{{-- Linking YouTube for the app's uploads (YouTubeLinkController, 2026-10-26). Shown once the
     site has its Google client. --}}
@if ($youtube['configured'])
    <div id="youtube" class="linear-card p-4 flex flex-col sm:flex-row sm:items-center gap-3">
        <div class="flex-1">
            <p class="text-[14px] text-ink font-bold">YouTube</p>
            <p class="text-[13px] text-ink-muted">
                @if ($youtube['linked'])
                    Linked. In the app's Videos tab, pick the games you want and it uploads them to your
                    channel with a title and chapters, unlisted unless you choose otherwise. They go straight
                    from your PC to YouTube.
                @else
                    Link your channel and the app can upload the games you pick, with a title and chapters
                    written from the game, straight from your PC to YouTube. Nothing is uploaded unless you
                    choose it.
                @endif
                By linking you agree to the <a href="https://www.youtube.com/t/terms" target="_blank" rel="noopener" class="text-gold hover:underline">YouTube Terms of Service</a>
                and the <a href="https://policies.google.com/privacy" target="_blank" rel="noopener" class="text-gold hover:underline">Google Privacy Policy</a>
                (and <a href="{{ route('privacy') }}" class="text-gold hover:underline">ours</a>).
            </p>
            @if (session('youtube_status'))<p class="text-[13px] text-emerald-300 mt-1">{{ session('youtube_status') }}</p>@endif
        </div>
        @if ($youtube['linked'])
            <form method="POST" action="{{ route('youtube.disconnect') }}">
                @csrf
                <button type="submit" class="btn-secondary text-[13px]">Disconnect YouTube</button>
            </form>
        @else
            <a href="{{ route('youtube.link') }}" class="btn-primary text-[13px]">Connect YouTube</a>
        @endif
    </div>
@elseif ($youtube['invite'])
    {{-- Testers only while Google reviews the app (2026-10-29): Google lets a channel link only
         once its account is added by hand, so the player is told how to ask. --}}
    <div id="youtube" class="linear-card p-4 flex flex-col sm:flex-row sm:items-center gap-3">
        <div class="flex-1">
            <p class="text-[14px] text-ink font-bold">YouTube <span class="badge-gray ml-1">Testers for now</span></p>
            <p class="text-[13px] text-ink-muted">
                The app can upload the games you record to your YouTube channel, each with a title and
                chapters written from the game. Google is still reviewing this, and until it has, uploads
                work only for channels we add by hand. To try it, tell us on Discord which Google account
                your channel is on and we'll add you.
            </p>
        </div>
        <a href="https://discord.gg/Bk7wEvPRt" target="_blank" rel="noopener noreferrer" class="btn-primary text-[13px]">Ask on Discord</a>
    </div>
@endif
