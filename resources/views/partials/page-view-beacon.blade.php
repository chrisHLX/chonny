{{-- A person confirms the page view they were served (TrackController::seen,
     PageViewEvent::scopeConfirmed). A script that fetches the HTML and never runs it cannot, and
     since 2026-12-21 neither can one that runs it and leaves: the beacon waits for the first move,
     touch, scroll or key. Scrapers driving a real Chrome from home addresses loaded one player
     profile each and were counted as about 1,500 visitors a day. --}}
@php($pageViewId = (int) request()->attributes->get('page_view_id', 0))
@if ($pageViewId > 0)
    <script>
        (() => {
            const kinds = ['pointermove', 'pointerdown', 'touchstart', 'keydown', 'wheel', 'scroll'];
            const seen = () => {
                kinds.forEach(k => removeEventListener(k, seen, true));
                fetch('{{ route('track.seen', absolute: false) }}', { method: 'POST', keepalive: true, headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]')?.content ?? '' }, body: JSON.stringify({ id: {{ $pageViewId }}, sig: '{{ \App\Models\PageViewEvent::signature($pageViewId) }}' }) }).catch(() => {});
            };
            kinds.forEach(k => addEventListener(k, seen, { capture: true, passive: true }));
        })();
    </script>
@endif
