<?php

namespace Tests\Feature;

use App\Livewire\Admin\PageUsage;
use App\Models\PageViewEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * A page view confirmed by a browser running the page (TrackController::seen). Not a declared
 * bot is not proof of a person: on 2-3 Oct 2026, 154 Alibaba Cloud addresses with a browser user
 * agent and a fake Google referrer were counted as visitors, and not one loaded the site's CSS or
 * JavaScript.
 */
class PageViewConfirmTest extends TestCase
{
    use RefreshDatabase;

    /** confirmed_at is set only by TrackController::seen, never mass-assigned, hence forceFill. */
    private function pageView(array $attrs = []): PageViewEvent
    {
        $view = new PageViewEvent;
        $view->forceFill(array_merge(['page' => 'landing', 'session_id' => 's1', 'is_bot' => false], $attrs))->save();

        return $view;
    }

    public function test_the_front_page_carries_a_signed_beacon_that_confirms_its_view(): void
    {
        // A browser's agent: the test client's own ("Symfony") is a bot, and bots are never confirmed.
        $response = $this->withHeader('User-Agent', 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/159.0.0.0 Safari/537.36')
            ->get('/wow')->assertOk();

        $view = PageViewEvent::where('page', 'landing')->latest('id')->firstOrFail();
        $this->assertNull($view->confirmed_at, 'serving the page is not proof a browser ran it');
        $response->assertSee("fetch('/track/seen'", false);
        $response->assertSee(PageViewEvent::signature($view->id), false);

        $this->postJson(route('track.seen'), ['id' => $view->id, 'sig' => PageViewEvent::signature($view->id)])->assertNoContent();
        $this->assertNotNull($view->fresh()->confirmed_at);
    }

    public function test_a_wrong_signature_or_an_old_view_confirms_nothing(): void
    {
        $view = $this->pageView();
        $this->postJson(route('track.seen'), ['id' => $view->id, 'sig' => 'not-the-signature'])->assertNoContent();
        $this->assertNull($view->fresh()->confirmed_at);

        $old = $this->pageView();
        DB::table('page_view_events')->where('id', $old->id)->update(['created_at' => now()->subHours(2)]);
        $this->postJson(route('track.seen'), ['id' => $old->id, 'sig' => PageViewEvent::signature($old->id)])->assertNoContent();
        $this->assertNull($old->fresh()->confirmed_at, 'a view is confirmed within the hour or not at all');
    }

    public function test_the_beacon_waits_for_a_person_to_move_touch_scroll_or_type(): void
    {
        // Scrapers driving a real Chrome ran the page and left (2026-12-21): loading is not enough.
        $html = $this->get('/wow')->assertOk()->getContent();

        $this->assertStringContainsString("['pointermove', 'pointerdown', 'touchstart', 'keydown', 'wheel', 'scroll']", $html);
        $this->assertStringContainsString('addEventListener(k, seen', $html);
    }

    public function test_a_declared_crawler_that_runs_the_page_is_never_confirmed(): void
    {
        $crawler = $this->pageView(['is_bot' => true]);
        $this->postJson(route('track.seen'), ['id' => $crawler->id, 'sig' => PageViewEvent::signature($crawler->id)])->assertNoContent();
        $this->assertNull($crawler->fresh()->confirmed_at);

        $unknown = $this->pageView(['is_bot' => null]);
        $this->postJson(route('track.seen'), ['id' => $unknown->id, 'sig' => PageViewEvent::signature($unknown->id)])->assertNoContent();
        $this->assertNotNull($unknown->fresh()->confirmed_at, 'rows from before the bot column still confirm');
    }

    public function test_the_crawlers_that_ran_the_page_in_december_are_named_bots(): void
    {
        foreach ([
            'Mozilla/5.0 (Linux; Android 6.0.1; Nexus 5X Build/MMB29P) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/158.0.8127.107 Mobile Safari/537.36 (compatible; GoogleOther)',
            'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/159.0.0.0 Safari/537.36 (compatible; meta-webindexer/1.1 (+https://developers.facebook.com/docs/sharing/webmasters/crawler))',
        ] as $agent) {
            $this->assertTrue(\App\Support\BotDetector::isBot($agent), $agent);
        }
        $this->assertFalse(\App\Support\BotDetector::isBot('Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/159.0.0.0 Safari/537.36'));
    }

    public function test_robots_keeps_ai_and_seo_crawlers_off_player_profiles_but_not_search_engines(): void
    {
        $groups = [];
        $agents = [];
        $inRules = false;
        foreach (file(public_path('robots.txt'), FILE_IGNORE_NEW_LINES) as $line) {
            $line = trim(preg_replace('/#.*/', '', $line));
            if (preg_match('/^User-agent:\s*(.+)$/i', $line, $m)) {
                if ($inRules) {
                    $agents = [];
                    $inRules = false;
                }
                $agents[] = strtolower($m[1]);
            } elseif (preg_match('/^Disallow:\s*(.*)$/i', $line, $m)) {
                $inRules = true;
                foreach ($agents as $a) {
                    $groups[$a][] = $m[1];
                }
            }
        }

        foreach (['gptbot', 'semrushbot', 'serankingbacklinksbot', 'perplexitybot', 'googleother'] as $bot) {
            $this->assertContains('/wow/player/', $groups[$bot] ?? [], $bot);
            $this->assertContains('/admin/', $groups[$bot], "$bot still keeps the general rules");
        }
        $this->assertNotContains('/wow/player/', $groups['*']);
        $this->assertArrayNotHasKey('googlebot', $groups);
        $this->assertArrayNotHasKey('bingbot', $groups);
    }

    public function test_the_usage_page_counts_only_confirmed_views_as_seen_by_a_browser(): void
    {
        $this->pageView(['confirmed_at' => now()]);
        $this->pageView(['session_id' => 's2']);
        // A declared crawler that runs the page (Googlebot renders scripts) is still a crawler.
        $this->pageView(['session_id' => 's3', 'is_bot' => true, 'confirmed_at' => now()]);

        $usage = Livewire::test(PageUsage::class)->instance();

        $this->assertSame(1, $usage->overview[7]['browser']);
        $this->assertSame(2, $usage->overview[7]['views'], 'both browser-agent views still count as views');
        $this->assertSame(1, $usage->daily->last()['browser']);
        $this->assertSame(1, $usage->topPages->firstWhere('page', 'landing')['browser']);
    }
}
