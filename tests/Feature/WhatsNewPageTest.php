<?php

namespace Tests\Feature;

use App\Models\PageViewEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * What the newest version of the app does (/wow/whats-new, 0.7): the app links here after it updates, so the
 * address must keep working, and its figures are the ones the app itself uses.
 */
class WhatsNewPageTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_serves_with_every_specs_plays_and_is_counted(): void
    {
        $specs = count(glob(base_path('data/plays/*.json')));
        $disc = json_decode(file_get_contents(base_path('data/plays/discipline-priest.json')), true);

        $html = $this->get('/wow/whats-new')->assertOk()
            ->assertSee("Plays for {$specs} specs")
            ->assertSee('Try it: Fade the Polymorph')
            ->assertSee(collect($disc['plays'])->firstWhere('title', 'Crowd control avoided with Fade')['strong'].'% of their chances')
            ->getContent();

        $this->assertSame($specs, substr_count($html, ':aria-pressed="cur ==='));
        $this->assertStringNotContainsString('Keep it for these.', $html);
        $this->assertSame(1, PageViewEvent::where('page', 'whats_new')->count());
    }

    public function test_the_app_page_leads_to_it_and_its_pictures_exist(): void
    {
        $this->get('/wow/app')->assertOk()->assertSee(route('wow.whats-new'), false);
        $this->assertFileExists(public_path('images/app/improve.webp'));
        $this->assertFileExists(public_path('images/app/plays.webp'));
    }
}
