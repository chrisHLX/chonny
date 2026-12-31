<?php

namespace App\Livewire\Admin;

use App\Models\PageViewEvent;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Livewire\Component;

/**
 * Usage analytics for every page tracked in PAGES below â€” the whole WoW-facing surface (WoW
 * Comps, Spell Explorer, Top Burst Windows, PvP Guides and its four embedded panels, Top 10 CC
 * Chains, the per-spell detail page, etc.) â€” sourced from PageViewEvent (see that model and
 * CLAUDE.md's "diagnostic quiz analytics" investigation â€” same session this was built in). The
 * summary / top-classes / top-specs sections all iterate PAGES, so a new slug added there
 * appears in every section automatically.
 *
 * A row with class_id null is a bare page view; a row with class_id set is a real class/spec
 * selection. This split matters: SpellExplorer::mount() always lands on the alphabetically-first
 * class by default, so attributing that landing view to a class would make it look artificially
 * popular regardless of real interest â€” same mistake Admin\DiagnosticStats::getSummaryProperty()
 * had before this session's fix, deliberately avoided here from the start rather than repeated.
 * Only an explicit pick (SpellExplorer::updatedClassId()/updatedSpecId(),
 * WowComps::logSlotSelection(), TopDamageRotations::selectSpec()) is counted toward "most viewed
 * classes/specs".
 */
class PageUsage extends Component
{
    /**
     * Every page slug tracked here â€” keys are the exact `$page` string passed to
     * `PageViewEvent::log()`, values are the display label used by the admin dashboard. Any new
     * user-facing route/page must add an entry here (see CLAUDE.md's "any new route or page must
     * be tracked as a page view" rule) â€” logging events that never appear in this list is
     * equivalent to not tracking them at all, confirmed as a real gap: `top_damage_rotations`
     * (the "Top Burst Windows" page) was already calling PageViewEvent::log() from day one but was
     * never added here, so its views were being recorded with nowhere to see them.
     */
    private const PAGES = [
        'platform_home' => 'MindCollector home (/)',
        'landing' => 'WoW home (/wow, visitors)',
        'wow_sample' => 'Sample game (/wow/sample, and Your games signed out)',
        'sc2_home' => 'StarCraft II home (/sc2)',
        'sc2_units' => 'StarCraft II units and buildings (/sc2/units)',
        'sc2_quiz' => 'StarCraft II quizzes (/sc2/quiz)',
        'sc2_quiz_play' => 'StarCraft II quiz (playing)',
        'sc2_diagnostic' => 'StarCraft II: How do you play? (/sc2/diagnostic; start: and done: are presses)',
        'sc2_review' => 'StarCraft II: Replay reviews (/sc2/review)',
        'sc2_app' => 'StarCraft II in the desktop app (/sc2/app)',
        'lol_diagnostic' => 'League of Legends: How do you play? (/lol/diagnostic; start: and done: are presses)',
        'lol_home' => 'League of Legends, coming soon (/lol)',
        'home' => 'Home (signed-in landing)',
        'friends' => 'Friends',
        'spell_detail' => 'Spell Detail',
        'spell_explorer' => 'Spell Explorer',
        'wow_comps' => 'WoW Comps',
        'matchup_lab' => 'Matchup Lab',
        'game_review' => 'Game Review',
        'match_analysis' => 'Your analysis',
        'coach' => 'Your games',
        'wow_videos' => 'Games on video, the library (/wow/videos)',
        'wow_videos_filter' => 'Games on video, a filter picked',
        'wow_video' => 'One game on video (/wow/videos/{id})',
        'desktop_app' => 'Desktop app download',
        'app_page' => 'Desktop app page (/wow/app)',
        'whats_new' => 'What\'s new in the app (/wow/whats-new)',
        'forever_page' => 'WoW Forever page (/wow/forever)',
        'forever_pvp' => 'WoW Forever PvP Guides (/wow/forever/pvp/{class}; slot is the class)',
        'forever_crafts' => 'WoW Forever Crafting Profits (/wow/forever/crafts; slot is the auction house)',
        'forever_gear' => 'WoW Forever Gear Finder (/wow/forever/gear; slot is the stats picked)',
        'game_updates' => 'Latest updates: spell and class changes (/wow/updates)',
        'spec_pvp_index' => 'PvP guides, every spec (/wow/pvp)',
        'spec_pvp' => 'PvP guide for one spec (/wow/pvp/{class}/{spec})',
        'app_connect' => 'Desktop app: connect to an account',
        'basics_check' => 'Arena basics check',
        'game_review_analysis' => 'Game Review â€” raw analysis',
        'top_damage_rotations' => 'Top Burst Windows',
        'burst_window_talents' => 'Burst Window Talent View',
        'class_guide' => 'Class Guide',
        'top_cc_chains' => 'Top 10 CC Chains',
        'claudes_guides' => "Claude's Guides",
        'claudes_counters' => 'Spell Counters',
        'burst_guides' => 'Burst Guides',
        'pvp_guides' => 'Class Guides',
        'guides_index' => 'My Guides',
        'guide_builder' => 'Guide Builder',
        'guide_show' => 'Shared Guide (read)',
        'guides_browse' => 'Player Guides (browse)',
        'machine_guides' => "Claude's Comp Guides",
        'brain' => 'The MindCollector Brain',
        'strategy' => 'Strategy (shown in arena)',
        'guilds_index' => 'Guilds',
        'guild_show' => 'Guild (read)',
        'battlenet_characters' => 'Your Characters',
        'battlenet_character' => 'Character Detail',
        'player_search' => 'Player Lookup',
        'player_profile' => 'Player Profile (public)',
        'comp_board' => 'Top Comps (preview on 3v3 Comps)',
        'leaderboards' => 'Leaderboards (comps and players)',
        'comp_played' => 'Comp Card (from the board)',
        'comp_game' => 'One game (from a comp card or Leaderboards\' Games)',
        'wow_quiz' => 'Class Quizzes',
        'wow_quiz_play' => 'Class Quiz (playing)',
        'concept_drill_play' => 'Concept Drill (playing)',
        'training_home' => 'Training (/training)',
        'training_subject' => 'Training: a subject',
        'training_lesson' => 'Training: a lesson',
        'training_reading' => 'Training: a reading (field manual, what to learn)',
        'training_notebook' => 'Training: notebook',
        'training_progress' => 'Training: progress',
        'training_claims' => 'Training: claims',
        'training_claim_new' => 'Training: examine a claim',
        'training_claim' => 'Training: one claim',
        'training_check' => 'Training: reasoning check',
        'training_feedback' => 'Training: course feedback (admin)',
    ];

    /**
     * PvP Guides tab keys (the `page_view_events.slot` value on a 'pvp_guides_tab' row, written
     * by PvpGuides::selectTab()) => display label. Same not-a-PAGES-entry reasoning as
     * WOW_COMPS_TAB_LABELS below: 'pvp_guides_tab' is not a standalone page, and folding it into
     * PAGES would give the summary a second, double-counted row for the same page. Surfaced by
     * getPvpGuidesTabBreakdownProperty() + its own blade section instead.
     *
     * Unlike WoW Comps' tabs (an Alpine-only bar needing a fetch() beacon), these rows DO carry
     * class_id/spec_id â€” a PvP Guides tab switch is a real Livewire round trip on a page that
     * already knows which spec is open, so which spec a tab is opened for is recorded for free.
     */
    private const PVP_GUIDES_TAB_LABELS = [
        'kit' => 'Class Kit',
        'burst' => 'Offensive Kit',
        'spells' => 'Spells',
        'counters' => 'Counters',
    ];

    /**
     * WoW Comps tab keys (the `page_view_events.slot` value on a 'wow_comps_tab' row, written
     * by TrackController::wowCompsTab()) => display label. Deliberately NOT a PAGES entry:
     * 'wow_comps_tab' isn't a standalone page, and folding it into PAGES would make the
     * summary / top-classes / top-specs loops all render empty rows for it (those rows carry
     * no class_id/spec_id). Surfaced instead by getTabBreakdownProperty() + its own blade
     * section, the same way getSlotBreakdownProperty() is a WowComps-specific extra outside
     * the PAGES loop.
     */
    private const WOW_COMPS_TAB_LABELS = [
        'playbook' => 'How to play it',
        'basics' => 'Basics',
        'offensive' => 'Offensive Cooldowns',
        'defensive' => 'Defensive Cooldowns',
        'synergies' => 'Crowd Control',
        'pvptalents' => 'PvP Talents',
        'active' => 'Active Abilities',
        'passive' => 'Buffs & Passives',
        'rotation' => 'Burst Window',
    ];

    /**
     * WoW Comps "Common picks" preset keys (the `page_view_events.slot` value on a
     * 'wow_comps_preset' row, written by WowComps::applyPreset()) => display label. Same
     * not-a-PAGES-entry reasoning as WOW_COMPS_TAB_LABELS above â€” surfaced by
     * getPresetBreakdownProperty() + its own blade section. A preset click also logs the
     * normal per-slot attributed rows, so it already shows up in top classes/specs/slot
     * breakdown; this is the extra "which preset" dimension.
     */
    private const WOW_COMPS_PRESET_LABELS = [
        'rmp' => 'RMD',
        'jungle' => 'Jungle',
        'turbo' => 'Turbo Cleave',
    ];

    /**
     * The headline: real visitors, over a window, with the crawler share alongside.
     *
     * WHY THIS IS AT THE TOP NOW. Until 2026-09-24 this page showed all-time totals with no
     * window and no bot filter, and roughly half of every number was a crawler â€” measured
     * against nginx's own logs, 3,559 of 7,766 served pages over a fortnight were self-declared
     * bots. A tripling of crawler discovery read as a tripling of audience. Bots are still
     * counted and still shown, just never mixed into "visitors".
     *
     * @return array<string, mixed>
     */
    /** The tracked pages' readable names, for the admin overview (Admin\Overview). */
    public static function pageLabels(): array
    {
        return self::PAGES + ['desktop_app' => 'App download', 'app_connect' => 'App connect page', 'wow_comps_preset' => 'WoW Comps preset'];
    }

    public function getOverviewProperty(): array
    {
        $window = fn (int $days, int $offset = 0) => [
            now()->subDays($days + $offset),
            now()->subDays($offset),
        ];

        $humanViews = function (array $range) {
            return PageViewEvent::human()->whereNull('slot')->whereBetween('created_at', $range)->count();
        };
        $humanSessions = function (array $range) {
            return PageViewEvent::human()->whereBetween('created_at', $range)->distinct()->count('session_id');
        };
        $engaged = fn (array $range) => DB::query()->fromSub(self::engagedSessions($range), 'e')->count();

        $out = [];

        foreach ([7 => 'Last 7 days', 30 => 'Last 30 days'] as $days => $label) {
            $current = $window($days);
            $previous = $window($days, $days);

            $now = $engaged($current);
            $before = $engaged($previous);

            $out[$days] = [
                'label' => $label,
                'engaged' => $now,
                'views' => $humanViews($current),
                'sessions' => $humanSessions($current),
                // Views a browser confirmed by running the page: one-page readers in, scrapers out.
                'browser' => PageViewEvent::human()->confirmed()->whereNull('slot')->whereBetween('created_at', $current)->count(),
                'browserSessions' => PageViewEvent::human()->confirmed()->whereBetween('created_at', $current)->distinct()->count('session_id'),
                'bots' => PageViewEvent::where('is_bot', true)->whereNull('slot')
                    ->whereBetween('created_at', $current)->count(),
                // Rows from before the user agent was read at all. Not assumed human: there is
                // no way to tell which half they were.
                'unclassified' => PageViewEvent::unclassified()->whereNull('slot')
                    ->whereBetween('created_at', $current)->count(),
                'change' => $before > 0 ? (int) round(100 * ($now - $before) / $before) : null,
            ];
        }

        return $out;
    }

    /**
     * Sessions that behaved like a person: signed in, or kept their cookie across two or more
     * tracked events (a second page, a class pick, a tab). The session ids, as a query.
     *
     * WHY "HUMAN" IS NOT ENOUGH. `is_bot = false` only means the agent did not declare itself a
     * crawler, and plenty of automation sends a browser string. Read against nginx for
     * 2026-09-15..29: of 84â€“257 browser-agent addresses a day, 2â€“6 ever sent a Livewire request
     * (a click, a filter, a quiz answer); 781 of 857 anonymous "human" sessions since 24 Sep held
     * exactly one row, and the quiz page's 223 views came from 223 sessions. A script drops the
     * cookie every request, so it never reaches a second row. A person who reads one page and
     * leaves is excluded too â€” this undercounts readers to stop counting scripts. From 4 Oct 2026
     * the `browser` counts include that reader: a view a browser confirmed by running the page
     * (PageViewEvent::scopeConfirmed), which a scraper fetching HTML cannot.
     *
     * @param  array{0: mixed, 1: mixed}  $range
     */
    private static function engagedSessions(array $range): \Illuminate\Database\Eloquent\Builder
    {
        // Since 2026-10-19: a browser ran a page in the session, or someone was signed in. It was
        // "two or more rows", and the quiz and basics pages log two rows for ONE load, so a single
        // crawler request counted: 276 of the 303 "engaged" sessions of 12-19 Oct never ran a page.
        return PageViewEvent::query()
            ->whereBetween('created_at', $range)
            ->whereNotNull('session_id')
            ->select('session_id')
            ->groupBy('session_id')
            ->havingRaw('max(confirmed_at) is not null or max(user_id) is not null');
    }

    /**
     * Real visitors per day, with the crawler line beside it â€” the two moved in opposite
     * directions in September and only the combined figure was visible.
     *
     * @return Collection<int, array{day: string, human: int, bot: int}>
     */
    public function getDailyProperty(): Collection
    {
        $since = now()->subDays(14)->startOfDay();

        $rows = PageViewEvent::query()
            ->whereNull('slot')
            ->where('created_at', '>=', $since)
            ->selectRaw('DATE(created_at) as day, is_bot, count(*) as c')
            ->groupBy('day', 'is_bot')
            ->get();

        // Engaged sessions per day, grouped by the day of each session's first event.
        $engaged = DB::query()
            ->fromSub(
                PageViewEvent::query()->where('created_at', '>=', $since)->whereNotNull('session_id')
                    ->selectRaw('session_id, DATE(min(created_at)) as day')
                    ->groupBy('session_id')
                    ->havingRaw('max(confirmed_at) is not null or max(user_id) is not null'),
                'e'
            )
            ->selectRaw('day, count(*) as c')
            ->groupBy('day')
            ->pluck('c', 'day');

        $browser = PageViewEvent::human()->confirmed()->whereNull('slot')->where('created_at', '>=', $since)
            ->selectRaw('DATE(created_at) as day, count(*) as c')->groupBy('day')->pluck('c', 'day');

        return collect($rows->groupBy('day'))->map(fn ($group, $day) => [
            'day' => $day,
            'human' => (int) ($group->firstWhere('is_bot', 0)->c ?? 0),
            'bot' => (int) ($group->firstWhere('is_bot', 1)->c ?? 0),
            'engaged' => (int) ($engaged[$day] ?? 0),
            'browser' => (int) ($browser[$day] ?? 0),
        ])->values()->sortBy('day')->values();
    }

    /**
     * Where real visitors came from. Own-domain referrals are already collapsed to null by
     * BotDetector::referrerHost(), because internal navigation is not a referral and it buried
     * the handful of genuine external sources.
     */
    public function getReferrersProperty(): Collection
    {
        // Engaged sessions only: referrer spam ("bestrankchecker.online", a dozen "SEO checker"
        // domains) arrives as one cookieless hit and never reaches a second row.
        $range = [now()->subDays(30), now()];

        return PageViewEvent::human()
            ->whereNotNull('referrer_host')
            ->whereBetween('created_at', $range)
            ->whereIn('session_id', self::engagedSessions($range))
            ->selectRaw('referrer_host, count(*) as c, count(distinct session_id) as sessions')
            ->groupBy('referrer_host')
            ->orderByDesc('c')
            ->limit(12)
            ->get();
    }

    /**
     * Pages ranked by REAL visitors over 30 days, with the crawler count beside each â€” the
     * question "what are people actually looking at" in one table rather than a block per page.
     */
    public function getTopPagesProperty(): Collection
    {
        $since = now()->subDays(30);
        $labels = self::PAGES;

        $rows = PageViewEvent::query()
            ->whereNull('slot')
            ->where('created_at', '>=', $since)
            ->selectRaw('page, is_bot, count(*) as c, count(distinct session_id) as sessions')
            ->groupBy('page', 'is_bot')
            ->get()
            ->groupBy('page');

        $engaged = PageViewEvent::human()
            ->whereNull('slot')
            ->where('created_at', '>=', $since)
            ->whereIn('session_id', self::engagedSessions([$since, now()]))
            ->selectRaw('page, count(distinct session_id) as s')
            ->groupBy('page')
            ->pluck('s', 'page');

        $browser = PageViewEvent::human()->confirmed()->whereNull('slot')->where('created_at', '>=', $since)
            ->selectRaw('page, count(*) as c')->groupBy('page')->pluck('c', 'page');

        return $rows->map(function ($group, $page) use ($labels, $engaged, $browser) {
            $human = $group->firstWhere('is_bot', 0);

            return [
                'page' => $page,
                'label' => $labels[$page] ?? $page,
                'tracked' => isset($labels[$page]),
                'views' => (int) ($human->c ?? 0),
                'sessions' => (int) ($human->sessions ?? 0),
                'engaged' => (int) ($engaged[$page] ?? 0),
                'browser' => (int) ($browser[$page] ?? 0),
                'bots' => (int) ($group->firstWhere('is_bot', 1)->c ?? 0),
                'unclassified' => (int) ($group->firstWhere('is_bot', null)->c ?? 0),
            ];
        })->sortBy([fn ($a, $b) => $b['engaged'] <=> $a['engaged'], fn ($a, $b) => $b['views'] <=> $a['views']])->values();
    }

    public function getSummaryProperty(): array
    {
        return collect(array_keys(self::PAGES))->mapWithKeys(function (string $page) {
            return [$page => [
                'views' => PageViewEvent::where('page', $page)->whereNull('class_id')->count(),
                'selections' => PageViewEvent::where('page', $page)->whereNotNull('class_id')->count(),
            ]];
        })->all();
    }

    /**
     * Top classes by real selection count, per page â€” @return array<string, Collection>
     */
    public function getTopClassesProperty(): array
    {
        return collect(array_keys(self::PAGES))->mapWithKeys(fn (string $page) => [
            $page => PageViewEvent::query()
                ->selectRaw('classes.name as name, count(*) as count')
                ->join('classes', 'classes.id', '=', 'page_view_events.class_id')
                ->where('page_view_events.page', $page)
                ->groupBy('classes.id', 'classes.name')
                ->orderByDesc('count')
                ->limit(10)
                ->get(),
        ])->all();
    }

    /**
     * Top class+spec combos by real selection count, per page â€” @return array<string, Collection>
     */
    public function getTopSpecsProperty(): array
    {
        return collect(array_keys(self::PAGES))->mapWithKeys(fn (string $page) => [
            $page => PageViewEvent::query()
                ->selectRaw('classes.name as class_name, specializations.name as spec_name, count(*) as count')
                ->join('classes', 'classes.id', '=', 'page_view_events.class_id')
                ->join('specializations', 'specializations.id', '=', 'page_view_events.spec_id')
                ->where('page_view_events.page', $page)
                ->groupBy('classes.id', 'classes.name', 'specializations.id', 'specializations.name')
                ->orderByDesc('count')
                ->limit(10)
                ->get(),
        ])->all();
    }

    /**
     * WowComps only â€” which slot (Healer / DPS 1 / DPS 2) a spec gets picked into most, since a
     * spec's popularity in this comp-building context is partly about role fit, not just overall
     * interest. Mirrors WowComps::$slots's own index order (0 = Healer, 1/2 = DPS) â€” cosmetic
     * labels only, disambiguating the two same-named "DPS" slots for display.
     */
    private const SLOT_LABELS = [0 => 'Healer', 1 => 'DPS 1', 2 => 'DPS 2'];

    public function getSlotBreakdownProperty(): Collection
    {
        $labels = self::SLOT_LABELS;

        return PageViewEvent::query()
            ->selectRaw('page_view_events.slot as slot, classes.name as class_name, specializations.name as spec_name, count(*) as count')
            ->join('classes', 'classes.id', '=', 'page_view_events.class_id')
            ->join('specializations', 'specializations.id', '=', 'page_view_events.spec_id')
            ->where('page_view_events.page', 'wow_comps')
            ->whereNotNull('page_view_events.slot')
            ->groupBy('page_view_events.slot', 'classes.id', 'classes.name', 'specializations.id', 'specializations.name')
            ->orderByDesc('count')
            ->get()
            ->groupBy('slot')
            ->map(fn (Collection $rows, string $slot) => [
                'label' => $labels[(int) $slot] ?? "Slot {$slot}",
                'top' => $rows->sortByDesc('count')->take(5)->values(),
            ]);
    }

    /**
     * WoW Comps only â€” how often each tab in the (Alpine-only, non-round-tripping) tab bar is
     * opened, from the fire-and-forget beacon in wow-comps.blade.php's selectTab(). Counts an
     * actual switch INTO a tab, not re-clicks of the already-active one (selectTab() no-ops
     * those) and not the default tab landed on at page load.
     */
    public function getTabBreakdownProperty(): Collection
    {
        $labels = self::WOW_COMPS_TAB_LABELS;

        return PageViewEvent::query()
            ->selectRaw('slot as tab, count(*) as count')
            ->where('page', 'wow_comps_tab')
            ->whereNotNull('slot')
            ->groupBy('slot')
            ->orderByDesc('count')
            ->get()
            ->map(fn ($row) => (object) [
                'tab' => $row->tab,
                'label' => $labels[$row->tab] ?? $row->tab,
                'count' => (int) $row->count,
            ]);
    }

    /**
     * WoW Comps only â€” how often each "Common picks" preset button is used, from the
     * 'wow_comps_preset' row WowComps::applyPreset() logs alongside the normal per-slot
     * attributed rows.
     */
    public function getPresetBreakdownProperty(): Collection
    {
        $labels = self::WOW_COMPS_PRESET_LABELS;

        return PageViewEvent::query()
            ->selectRaw('slot as preset, count(*) as count')
            ->where('page', 'wow_comps_preset')
            ->whereNotNull('slot')
            ->groupBy('slot')
            ->orderByDesc('count')
            ->get()
            ->map(fn ($row) => (object) [
                'preset' => $row->preset,
                'label' => $labels[$row->preset] ?? $row->preset,
                'count' => (int) $row->count,
            ]);
    }

    /**
     * Claude's Counters / Spell Counters â€” which matchup got picked most, from the `slot` column
     * the page's old two-spec matchup picker used to write. Frozen/historical only as of
     * 2026-09-04: that picker (and the attributed log call behind it) was removed when the page
     * was rewritten to a plain per-class counters list with no matchup concept at all â€” this
     * still reads real past data correctly, it just won't gain any new rows going forward. Left
     * in rather than deleted since the history itself is still real and accurate.
     */
    public function getCountersMatchupBreakdownProperty(): \Illuminate\Support\Collection
    {
        return PageViewEvent::query()
            ->selectRaw('slot as matchup, count(*) as count')
            ->where('page', 'claudes_counters')
            ->whereNotNull('slot')
            ->groupBy('slot')
            ->orderByDesc('count')
            ->get();
    }

    /**
     * PvP Guides only â€” how often each tab is opened, and for which spec. Counts a real switch
     * INTO a tab (PvpGuides::selectTab() no-ops a re-click of the active tab and nothing logs
     * the tab landed on at page load), so this reads as "which question people actually came
     * with" rather than raw clicks.
     */
    public function getPvpGuidesTabBreakdownProperty(): Collection
    {
        $labels = self::PVP_GUIDES_TAB_LABELS;

        return PageViewEvent::query()
            ->selectRaw('slot as tab, count(*) as count')
            ->where('page', 'pvp_guides_tab')
            ->whereNotNull('slot')
            ->groupBy('slot')
            ->orderByDesc('count')
            ->get()
            ->map(fn ($row) => (object) [
                'tab' => $row->tab,
                'label' => $labels[$row->tab] ?? $row->tab,
                'count' => (int) $row->count,
            ]);
    }

    /**
     * Home feed and support engagement (added 2026-09-14): switches into each feed tab, "Show more"
     * clicks, and "Buy me a coffee" clicks through /support. None of these is a page, so like the
     * tab and preset breakdowns above they live outside PAGES.
     *
     * @return array<int, object{label: string, count: int}>
     */
    public function getHomeEngagementProperty(): array
    {
        $feed = PageViewEvent::query()
            ->selectRaw('slot, count(*) as count')
            ->where('page', 'home_feed')
            ->groupBy('slot')
            ->pluck('count', 'slot');

        return [
            (object) ['label' => 'Feed: switched to "Friends & guilds"', 'count' => (int) ($feed['circle'] ?? 0)],
            (object) ['label' => 'Feed: switched back to "Everyone"', 'count' => (int) ($feed['everyone'] ?? 0)],
            (object) ['label' => 'Feed: "Show more"', 'count' => (int) ($feed['more'] ?? 0)],
            (object) ['label' => 'Front page feed: "Show more" (visitors)', 'count' => PageViewEvent::where('page', 'landing_feed')->where('slot', 'more')->count()],
            (object) ['label' => 'Buy me a coffee clicks', 'count' => PageViewEvent::where('page', 'support_click')->count()],
            (object) ['label' => 'Guides duplicated (reused as a template)', 'count' => PageViewEvent::where('page', 'guide_duplicate')->count()],

            // The comp builder -> guide funnel (added 2026-09-16). Not a PAGES entry: it is a click
            // on /wow-comps, not a page, and the comp key rides in `slot`. The split matters more
            // than the total â€” a guest click is a sign-up prompt that may not be taken, so counting
            // them together would overstate how many plans actually get started.
            (object) [
                'label' => 'Comp builder: "write a plan for this comp" (signed in)',
                'count' => PageViewEvent::where('page', 'wow_comps_start_guide')->whereNotNull('user_id')->count(),
            ],
            (object) [
                'label' => 'Comp builder: same, by a guest (opens a guest plan since 2026-09-17)',
                'count' => PageViewEvent::where('page', 'wow_comps_start_guide')->whereNull('user_id')->count(),
            ],

            // Guest plans (added 2026-09-17, see GuestPlanService). Started vs kept is the number
            // that says whether letting people try before signing up actually turns into accounts.
            (object) ['label' => 'Guest plans started (no account)', 'count' => PageViewEvent::where('page', 'guide_try')->count()],
            (object) ['label' => 'Guest plans kept by signing up or logging in', 'count' => PageViewEvent::where('page', 'guide_try_claimed')->count()],
        ];
    }

    /** Who asked to be told when a coming game opens (PlatformController::notify), per game. */
    public function getGameInterestProperty(): array
    {
        return \App\Models\GameInterest::query()
            ->selectRaw('game, count(*) n, sum(case when user_id is not null then 1 else 0 end) accounts, max(created_at) latest')
            ->groupBy('game')->get()
            ->map(fn ($r) => ['game' => config("platform.games.{$r->game}.name", $r->game), 'n' => (int) $r->n, 'accounts' => (int) $r->accounts, 'latest' => $r->latest])
            ->all();
    }

    public function render()
    {
        return view('livewire.admin.page-usage', [
            'gameInterest' => $this->gameInterest,
            'overview' => $this->overview,
            'daily' => $this->daily,
            'referrers' => $this->referrers,
            'topPages' => $this->topPages,
            'homeEngagement' => $this->homeEngagement,
            'pages' => self::PAGES,
            'pvpGuidesTabBreakdown' => $this->pvpGuidesTabBreakdown,
            'summary' => $this->summary,
            'topClasses' => $this->topClasses,
            'topSpecs' => $this->topSpecs,
            'slotBreakdown' => $this->slotBreakdown,
            'tabBreakdown' => $this->tabBreakdown,
            'presetBreakdown' => $this->presetBreakdown,
            'countersMatchupBreakdown' => $this->countersMatchupBreakdown,
        ])->layout('layouts.app');
    }
}
