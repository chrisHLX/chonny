<?php

namespace App\Http\Controllers;

use App\Models\ArenaRound;
use App\Models\PageViewEvent;
use App\Support\BotDetector;
use Illuminate\Http\Request;

/**
 * Lightweight, fire-and-forget client-side usage beacons that must NOT go through Livewire.
 *
 * WoW Comps' tab bar is pure Alpine (see wow-comps.blade.php) precisely so switching tabs
 * never round-trips and re-renders that heavy component. To learn which tabs actually get
 * used (e.g. to decide which are safe to lazy-load) we still need a signal, so the tab
 * buttons fire a `fetch(..., { keepalive: true })` here instead. The response is ignored by
 * the client; a failure here must never surface to the user, matching PageViewEvent::log()'s
 * own swallow-and-log discipline.
 */
class TrackController extends Controller
{
    /**
     * Tab keys must match the `@click="tab = '...'"` values in wow-comps.blade.php's tab bar.
     * Validated against this allowlist so an unauthenticated public endpoint can't write
     * arbitrary strings into `page_view_events.slot`.
     */
    private const WOW_COMPS_TABS = [
        'playbook', 'basics', 'offensive', 'defensive', 'synergies', 'pvptalents',
        'active', 'passive', 'rotation',
    ];

    public function wowCompsTab(Request $request)
    {
        $tab = (string) $request->input('tab');

        if (in_array($tab, self::WOW_COMPS_TABS, true)) {
            // Distinct `page` value ('wow_comps_tab', not 'wow_comps') keeps these rows out of
            // every existing wow_comps query; the tab name rides in `slot` (a nullable string
            // that's already "a page-scoped sub-identifier"). Surfaced by
            // Admin\PageUsage::getTabBreakdownProperty().
            PageViewEvent::log('wow_comps_tab', slot: $tab);
        }

        return response()->noContent();
    }

    /**
     * The game card's tabs (resources/views/desktop/game-card.blade.php), by their ids. The label a
     * player sees for `summary` is Summary on a 2v2 or 3v3 card and Rounds on a Solo Shuffle one.
     */
    public const CARD_TABS = ['summary' => 'Summary', 'moments' => 'Moments', 'basics' => 'Basics', 'damage' => 'Damage & healing', 'numbers' => 'Numbers', 'notes' => 'Notes'];

    /**
     * A game card, in the app or on the site (2026-12-02, Chriso: "add a measure to see what tabs
     * people are pressing"). The card's script sends one of: `open` when it loads, `tab` when a tab
     * is pressed (a press only: the app reopening the last tab used is not one), `timeline` when
     * Timeline is pressed. Stored as page views (`card_open`, `card_tab` with the tab in `slot`,
     * `card_timeline`) for the player whose game it is, found from the game: the app's page carries no
     * key and needs none. `referrer_host` says where: app.mindcollector.invalid is the app. Read by
     * the daily check email (ops:daily-report, "Game cards").
     *
     * Sent with navigator.sendBeacon, which posts form fields cross-origin without a preflight; the
     * answer is never read. Confirmed on arrival: only a page that ran its script sends one.
     */
    public function card(Request $request)
    {
        try {
            $lobby = (string) $request->input('lobby');
            $what = (string) $request->input('what');
            $tab = (string) $request->input('tab');
            $valid = preg_match('/^[0-9a-f]{32}$/', $lobby) === 1
                && in_array($what, ['open', 'tab', 'timeline'], true)
                && ($what !== 'tab' || isset(self::CARD_TABS[$tab]));
            $owner = $valid ? ArenaRound::where('lobby_id', $lobby)->orderBy('id')->value('user_id') : null;
            if ($owner) {
                (new PageViewEvent)->forceFill([
                    'page' => 'card_'.$what,
                    'slot' => $what === 'tab' ? $tab : null,
                    'user_id' => $owner,
                    'is_bot' => BotDetector::isBot($request->userAgent()),
                    'referrer_host' => BotDetector::referrerHost($request->headers->get('referer')),
                    'confirmed_at' => now(),
                ])->save();
            }
        } catch (\Throwable $e) {
            report($e);
        }

        return response()->noContent();
    }

    /**
     * A browser ran the page: the layout's beacon sends the view's id and its signature, and the
     * view is marked confirmed. Only once, only within the hour, and only for an id the page was
     * given, so a replayed or guessed id confirms nothing. Never a declared crawler's view: Google's
     * and Meta's crawlers run the page, and /admin counts any confirmed session as a visitor.
     */
    public function seen(Request $request)
    {
        try {
            $id = (int) $request->input('id');

            if ($id > 0 && hash_equals(PageViewEvent::signature($id), (string) $request->input('sig'))) {
                PageViewEvent::whereKey($id)
                    ->whereNull('confirmed_at')
                    ->where(fn ($q) => $q->where('is_bot', false)->orWhereNull('is_bot'))
                    ->where('created_at', '>=', now()->subHour())
                    ->update(['confirmed_at' => now()]);
            }
        } catch (\Throwable $e) {
            report($e);
        }

        return response()->noContent();
    }
}
