<?php

namespace Tests\Feature;

use App\Models\ArenaRound;
use App\Models\PageViewEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A game card saying it was opened, which tab was pressed and when its timeline was opened
 * (TrackController::card): stored for the player whose game it is, and nothing else stored.
 */
class GameCardSeenTest extends TestCase
{
    use RefreshDatabase;

    private string $lobby = '0123456789abcdef0123456789abcdef';

    private User $player;

    protected function setUp(): void
    {
        parent::setUp();
        $this->player = User::factory()->create();
        ArenaRound::create([
            'user_id' => $this->player->id, 'match_id' => 'm1', 'lobby_id' => $this->lobby, 'roster_key' => 'x', 'sequence' => 1,
            'bracket' => '3v3', 'played_at' => '2026-12-01 20:00:00', 'payload' => ['analysis' => []],
        ]);
    }

    public function test_an_open_a_tab_and_a_timeline_are_stored_for_the_games_player(): void
    {
        $from = ['HTTP_REFERER' => 'https://app.mindcollector.invalid/page/3'];
        $this->post('/api/coach/seen', ['lobby' => $this->lobby, 'what' => 'open'], $from)->assertNoContent();
        $this->post('/api/coach/seen', ['lobby' => $this->lobby, 'what' => 'tab', 'tab' => 'basics'], $from)->assertNoContent();
        $this->post('/api/coach/seen', ['lobby' => $this->lobby, 'what' => 'timeline'], $from)->assertNoContent();

        $rows = PageViewEvent::orderBy('id')->get();
        $this->assertSame(['card_open', 'card_tab', 'card_timeline'], $rows->pluck('page')->all());
        $this->assertSame([null, 'basics', null], $rows->pluck('slot')->all());
        $this->assertSame([$this->player->id], $rows->pluck('user_id')->unique()->values()->all());
        $this->assertSame('app.mindcollector.invalid', $rows->first()->referrer_host, 'the app is told apart by where the card was');
        $this->assertNotNull($rows->first()->confirmed_at);
    }

    public function test_anything_else_is_dropped(): void
    {
        $this->post('/api/coach/seen', ['lobby' => $this->lobby, 'what' => 'tab', 'tab' => 'secrets'])->assertNoContent();
        $this->post('/api/coach/seen', ['lobby' => $this->lobby, 'what' => 'delete'])->assertNoContent();
        $this->post('/api/coach/seen', ['lobby' => 'ffffffffffffffffffffffffffffffff', 'what' => 'open'])->assertNoContent();
        $this->post('/api/coach/seen', ['lobby' => '../../etc', 'what' => 'open'])->assertNoContent();

        $this->assertSame(0, PageViewEvent::count());
    }
}
