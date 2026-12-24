{{-- The site's one webfont, Inter, is served from our own build since 2026-12-24: the @font-face rules
     are in app.css (@fontsource-variable/inter), so nothing here fetches from another server. Google
     Fonts' stylesheet, linked here before, held up first paint while the browser connected to two
     more servers, and sent each visitor's address to Google. The Latin file is preloaded so it
     arrives with the stylesheet instead of after it. --}}
@php($interLatin = rescue(fn () => \Illuminate\Support\Facades\Vite::asset('node_modules/@fontsource-variable/inter/files/inter-latin-wght-normal.woff2'), null, false))
@if ($interLatin)
    <link rel="preload" href="{{ $interLatin }}" as="font" type="font/woff2" crossorigin>
@endif
