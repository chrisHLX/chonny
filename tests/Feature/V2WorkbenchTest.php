<?php

namespace Tests\Feature;

use App\Livewire\V2\Workbench;
use App\Models\ArenaRound;
use App\Models\Game;
use App\Models\GameClass;
use App\Models\Specialization;
use App\Models\User;
use App\Support\V2;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * V2 (docs/tools.md): off unless turned on and local; when on, Your Games gains Players and Tools, and
 * the Tools tab runs a comparison on the rounds picked.
 */
class V2WorkbenchTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $game = Game::create(['slug' => 'wow', 'name' => 'World of Warcraft']);
        $priest = GameClass::create(['game_id' => $game->id, 'name' => 'Priest', 'slug' => 'priest']);
        $druid = GameClass::create(['game_id' => $game->id, 'name' => 'Druid', 'slug' => 'druid']);
        Specialization::create(['class_id' => $priest->id, 'name' => 'Discipline', 'slug' => 'discipline', 'external_spec_id' => 256]);
        Specialization::create(['class_id' => $druid->id, 'name' => 'Feral', 'slug' => 'feral', 'external_spec_id' => 103]);
        $this->user = User::factory()->create();
        foreach (['01' => 'Ann', '02' => 'Ann', '03' => 'Bob', '04' => 'Bob'] as $id => $priest) {
            ArenaRound::create([
                'user_id' => $this->user->id, 'match_id' => $id, 'lobby_id' => $id, 'roster_key' => 'x', 'sequence' => 1,
                'bracket' => '3v3', 'played_at' => "2026-10-07 $id:00:00",
                'payload' => ['metadata' => ['durationInSeconds' => 60], 'analysis' => [
                    'version' => 19, 'won' => true, 'mmr' => ['us' => 2000, 'them' => 2000],
                    'players' => [
                        ['guid' => "P-$priest", 'name' => "$priest-Realm-US", 'specExternalId' => 256, 'classSlug' => 'priest', 'side' => 'us', 'healer' => true, 'logger' => true],
                        ['guid' => "M-$id", 'name' => "Mate$id-Realm-US", 'specExternalId' => 103, 'classSlug' => 'druid', 'side' => 'us', 'healer' => false, 'logger' => false],
                    ],
                    'habits' => ["P-$priest" => ['casts' => ['Penance' => 10], 'free' => 60.0, 'control' => 0, 'kicks' => 0]],
                    'breakdown' => ["P-$priest" => ['alive' => 60.0, 'idle' => 6.0, 'damage' => [], 'healing' => [], 'absorbs' => []]],
                    'deaths' => [], 'lockout' => [], 'dispels' => [], 'defensives' => ['us' => ['rows' => []], 'them' => ['rows' => []]],
                ]],
            ]);
        }
    }

    private function turnOn(): void
    {
        config(['v2.enabled' => true]);
        $this->app['env'] = 'local';
    }

    public function test_v2_is_off_unless_turned_on_and_local(): void
    {
        $this->assertFalse(V2::on());
        config(['v2.enabled' => true]);
        $this->assertFalse(V2::on(), 'turned on, but not local');
        $this->app['env'] = 'local';
        $this->assertTrue(V2::on());
    }

    public function test_the_tools_tab_compares_the_rounds_picked(): void
    {
        $this->turnOn();
        $ann = ArenaRound::where('match_id', '02')->value('id');

        Livewire::test(Workbench::class, ['characters' => ['Ann-Realm-US' => ['name' => 'Ann', 'spec' => 'Discipline Priest', 'games' => 2]]])
            ->assertSee('Gather games')->assertSee('Not built yet')
            ->call('snap', 'gold')->assertSet('reader', '')
            ->call('snap', 'compare')->assertSet('reader', 'compare')
            ->call('openBench')
            ->assertSee('Pick who to compare first.')
            ->dispatch('v2-pick', character: 'Bob-Realm', spec: 256)
            ->assertSet('them', 'Bob-Realm')
            ->assertSet('yours', 0)
            ->assertSeeHtml('<b>Ann</b>: 2 rounds')
            ->call('toggleRound', $ann)
            ->assertSeeHtml('<b>Ann</b>: 1 round')
            ->assertSee('of 2 gathered')
            ->call('run')
            ->assertSee('Everything measured')
            ->assertSee('Presses a free minute')
            ->call('toggleRound', $ann)
            ->assertSet('stale', true)
            ->assertSee('Changed since you compared.');
    }

    public function test_gatherers_snapped_on_the_bench_narrow_the_games(): void
    {
        $this->turnOn();

        Livewire::test(Workbench::class, ['characters' => ['Ann-Realm-US' => ['name' => 'Ann', 'spec' => 'Discipline Priest', 'games' => 2]]])
            ->call('snap', 'rating')->call('snap', 'situation')->call('snap', 'compare')
            ->assertSet('gather', ['rating', 'situation'])
            ->assertSee('Games at my rating and Same situation as mine')
            ->dispatch('v2-pick', character: 'Bob-Realm', spec: 256)
            ->assertSee('of your median 2000 team MMR: 1900 to 2100')
            ->call('toggleMatch', 'teammate-classes')->call('toggleMatch', 'opponent-dps')
            ->assertSet('match', ['teammate-classes'])
            ->assertSee('2 pairs in 1 situation')
            ->call('toggleMatch', 'teammate-classes')
            ->assertSet('match', ['teammate-classes'])
            ->call('snap', 'rating')
            ->assertSet('gather', ['situation'])
            ->call('run')
            ->assertSee('Everything measured');
    }

    public function test_your_games_is_three_tabs_only_when_v2_is_on(): void
    {
        $this->actingAs($this->user)->get(route('coach'))->assertOk()->assertSee('Same spec')->assertDontSee('this PC only');
        $this->turnOn();
        $this->actingAs($this->user)->get(route('coach'))->assertOk()
            ->assertSee('this PC only')->assertSee('Your games')->assertSee('Players')->assertSee('Tools')
            ->assertDontSee('Same spec');
    }
}
