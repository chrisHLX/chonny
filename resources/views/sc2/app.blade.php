{{-- Replay reviews inside the desktop app (tools/desktop-app/Replays.cs): the page of /sc2/review without the site's menu. --}}
<!DOCTYPE html>
<html lang="en">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="csrf-token" content="{{ csrf_token() }}">
        <title>StarCraft II | MindCollector</title>
        <meta name="robots" content="noindex, nofollow">
        @include('partials.fonts')
        @vite(['resources/css/app.css', 'resources/js/app.js'])
        @livewireScriptConfig
        <style>html, body { background: #121212 }</style>
    </head>
    <body class="font-sans antialiased text-ink">
        <main class="max-w-4xl mx-auto px-6 py-7">
            <div x-data="sc2Review({ sample: @js(asset('sc2-sample-games.json')), inApp: true })" wire:ignore>
                <p class="text-[13.5px] text-ink-muted">Loading&hellip;</p>
            </div>
        </main>
    </body>
</html>
