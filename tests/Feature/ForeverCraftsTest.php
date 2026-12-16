<?php

namespace Tests\Feature;

use App\Http\Services\ForeverCraftsService;
use App\Models\ForeverScan;
use App\Models\PageViewEvent;
use App\Models\User;
use App\Support\ForeverRecipes;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * WoW Forever's Crafting Profits (ForeverCraftsService, /wow/forever/crafts, 2026-11-26).
 *
 * The recipes are the real ones from the addon's Data.lua. Fire Oil (spell 7837) takes 2 Firefin
 * Snapper and 1 Empty Vial and makes 2 Fire Oil; vendors sell the vial for 20 copper. What's worth
 * pinning: the sum (sale after the 5% cut, times what a craft makes, less the mats), every price
 * being the item's newest reading (2026-12-14; it was the week's median) with the week's median kept
 * as the usual price, a product missing from the newest scan saying when it was last listed, a
 * vendor's price winning when it's lower, a recipe with an unpriced material left out and counted,
 * and the cache moving on with a new scan.
 */
class ForeverCraftsTest extends TestCase
{
    use RefreshDatabase;

    private const MARKET = 'US/Horde';

    private const SNAPPER = 6359;

    private const VIAL = 3371;

    private const FIRE_OIL = 6371;

    private const LINEN_BANDAGE = 1251;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create();
    }

    /** One scan at $hoursAgo, with [item => cheapest unit price]. */
    private function scan(int $hoursAgo, array $prices): void
    {
        $at = now()->subHours($hoursAgo)->startOfHour()->addMinutes(5);
        ForeverScan::create([
            'user_id' => $this->user->id, 'market' => self::MARKET, 'scanned_at' => $at,
            'auctions' => 1000, 'items' => count($prices), 'path' => 'test',
        ]);
        foreach ($prices as $item => $price) {
            DB::table('forever_prices')->insert([
                'market' => self::MARKET, 'item_id' => $item, 'hour' => $at->copy()->startOfHour(), 'scanned_at' => $at,
                'min_unit' => $price, 'quantity' => 10, 'expiring' => null, 'scan_auctions' => 1000, 'sources' => 1,
            ]);
        }
    }

    private function craft(array $result, string $name): ?array
    {
        return collect($result['crafts'])->firstWhere('name', $name);
    }

    public function test_profit_is_the_sale_now_after_the_cut_times_the_yield_less_the_mats_now(): void
    {
        // The newest scan's prices count: Snapper 600, Fire Oil 1,500. Fire Oil's week reads 1,000,
        // 1,000, 1,500, so its usual (median) is 1,000. The vial lists at 50, but a vendor sells it
        // for 20, so 20 it is.
        $this->scan(3, [self::SNAPPER => 500, self::VIAL => 50, self::FIRE_OIL => 1000, self::LINEN_BANDAGE => 300]);
        $this->scan(2, [self::SNAPPER => 500, self::VIAL => 50, self::FIRE_OIL => 1000]);
        $this->scan(1, [self::SNAPPER => 600, self::VIAL => 50, self::FIRE_OIL => 1500]);

        $result = app(ForeverCraftsService::class)->forMarket(self::MARKET);
        $oil = $this->craft($result, 'Fire Oil');

        $this->assertNotNull($oil);
        $this->assertSame(2, (int) $oil['yield']);
        $this->assertSame(1220, $oil['cost']);          // 2 x 600 + 20
        $this->assertSame(1500, $oil['sells']);
        $this->assertSame(1000, $oil['usual']);
        $this->assertSame(2850, $oil['earns']);         // 1,500 x 0.95 x 2
        $this->assertSame(1630, $oil['profit']);
        $this->assertEqualsWithDelta(1630 / 1220, $oil['margin'], 1e-9);
        $this->assertSame(3, $oil['seen']);
        $this->assertNull($oil['lastSeen']);
        $this->assertSame(['name' => 'Firefin Snapper', 'count' => 2, 'unit' => 600, 'vendor' => false], $oil['mats'][0]);
        $this->assertSame(['name' => 'Empty Vial', 'count' => 1, 'unit' => 20, 'vendor' => true], $oil['mats'][1]);

        // Linen Bandage sells, but Linen Cloth was never seen: left out, and counted.
        $this->assertNull($this->craft($result, 'Linen Bandage'));
        $this->assertGreaterThanOrEqual(1, $result['unpriced']);
        $this->assertSame(3, $result['scans']);
        $this->assertSame(1, $result['players']);
    }

    public function test_a_product_missing_from_the_newest_scan_says_when_it_was_last_listed(): void
    {
        $this->scan(3, [self::SNAPPER => 500, self::FIRE_OIL => 1000]);
        $this->scan(1, [self::SNAPPER => 500]);

        $oil = $this->craft(app(ForeverCraftsService::class)->forMarket(self::MARKET), 'Fire Oil');

        $this->assertSame(1000, $oil['sells']);
        $this->assertNotNull($oil['lastSeen']);
        $this->assertSame(now()->subHours(3)->startOfHour()->format('Y-m-d H'), $oil['lastSeen']->format('Y-m-d H'));
    }

    public function test_a_new_scan_moves_the_cached_result_on(): void
    {
        $this->scan(2, [self::SNAPPER => 500, self::FIRE_OIL => 1000]);
        $service = app(ForeverCraftsService::class);
        $this->assertSame(880, $this->craft($service->forMarket(self::MARKET), 'Fire Oil')['profit']);

        $this->scan(1, [self::SNAPPER => 500, self::FIRE_OIL => 2000]);
        // the newest price, 2,000: 2,000 x 0.95 x 2 - 1,020
        $this->assertSame(2780, $this->craft($service->forMarket(self::MARKET), 'Fire Oil')['profit']);
    }

    public function test_cooldowns_come_from_the_game_data(): void
    {
        $mooncloth = collect(ForeverRecipes::recipes())->firstWhere('spell', 18560);
        $this->assertSame(342000, $mooncloth['cooldown']);
        $this->assertSame('', $mooncloth['cooldownGroup']);

        $arcanite = collect(ForeverRecipes::recipes())->firstWhere('spell', 17187);
        $this->assertSame(169200, $arcanite['cooldown']);
        $this->assertSame('Transmute - Alchemy', $arcanite['cooldownGroup']);

        $this->assertNull(collect(ForeverRecipes::recipes())->firstWhere('spell', 7837)['cooldown']);
    }

    public function test_the_page_serves_with_and_without_scans_and_is_tracked(): void
    {
        $this->get(route('wow.forever.crafts'))->assertOk()->assertSee('No one has shared an auction house scan yet');

        $this->scan(2, [self::SNAPPER => 500, self::VIAL => 50, self::FIRE_OIL => 1000]);
        $this->get(route('wow.forever.crafts', ['market' => self::MARKET]))
            ->assertOk()
            ->assertSee('Crafting Profits')
            ->assertSee('Fire Oil')
            ->assertSee('Firefin Snapper');
        // an unknown market falls back to the one scanned most
        $this->get(route('wow.forever.crafts', ['market' => 'EU/Alliance']))->assertOk()->assertSee('Fire Oil');

        $this->assertSame(3, PageViewEvent::where('page', 'forever_crafts')->count());
    }

    public function test_a_craft_shows_what_blizzard_changed_about_it(): void
    {
        $dir = sys_get_temp_dir().'/crafts-context-'.uniqid();
        $library = new \App\Http\Services\ContextLibrary($dir, $dir.'/snapshots');
        $this->app->instance(\App\Http\Services\ContextLibrary::class, $library);
        $library->write([
            'id' => 'e', 'published' => '2026-12-15T00:00:00Z', 'update' => false, 'game' => 'forever', 'kind' => 'hotfixes',
            'title' => 'WoW: Forever Hotfixes', 'summary' => 's', 'read' => [],
            'source' => ['key' => 'news-1', 'name' => 'Blizzard', 'author' => 'Blizzard', 'url' => 'https://example.test/hotfixes', 'via' => 't', 'hash' => 'h'],
            'facts' => [['text' => 'Fire Oil now needs 1 Firefin Snapper (was 2)', 'game' => 'forever', 'about' => 'profession', 'change' => 'change',
                'class' => null, 'spec' => null, 'names' => ['Fire Oil', 'Firefin Snapper'], 'date' => '2026-12-11']],
        ]);
        $this->scan(2, [self::SNAPPER => 500, self::VIAL => 50, self::FIRE_OIL => 1000]);

        $this->get(route('wow.forever.crafts', ['market' => self::MARKET]))->assertOk()
            ->assertSee('Fire Oil now needs 1 Firefin Snapper (was 2)')
            ->assertSee('11 Dec')
            ->assertSee('WoW: Forever Hotfixes')
            ->assertSee('Only the 1 craft Blizzard changed');
        \Illuminate\Support\Facades\File::deleteDirectory($dir);
    }
}
