<?php

namespace Tests\Feature;

use App\Models\ArenaRound;
use App\Models\Game;
use App\Models\GameClass;
use App\Models\Specialization;
use App\Models\User;
use App\Tools\CompareTool;
use App\Tools\GameSet;
use App\Tools\SameSituation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * The compare tool (docs/tools.md): two players of one spec on the games picked for them.
 */
class CompareToolTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $game = Game::create(['slug' => 'wow', 'name' => 'World of Warcraft']);
        $priest = GameClass::create(['game_id' => $game->id, 'name' => 'Priest', 'slug' => 'priest']);
        $druid = GameClass::create(['game_id' => $game->id, 'name' => 'Druid', 'slug' => 'druid']);
        $mage = GameClass::create(['game_id' => $game->id, 'name' => 'Mage', 'slug' => 'mage']);
        $dk = GameClass::create(['game_id' => $game->id, 'name' => 'Death Knight', 'slug' => 'deathknight']);
        Specialization::create(['class_id' => $priest->id, 'name' => 'Discipline', 'slug' => 'discipline', 'external_spec_id' => 256]);
        Specialization::create(['class_id' => $druid->id, 'name' => 'Feral', 'slug' => 'feral', 'external_spec_id' => 103]);
        Specialization::create(['class_id' => $mage->id, 'name' => 'Frost', 'slug' => 'frost', 'external_spec_id' => 64]);
        Specialization::create(['class_id' => $dk->id, 'name' => 'Frost', 'slug' => 'frost', 'external_spec_id' => 251]);
        $this->user = User::factory()->create();
    }

    /** A round with $priest healing beside a teammate of $mate's spec, a minute free to act. */
    private function store(string $id, string $priest, array $mate, array $casts, bool $won = true, string $at = '2026-10-07 20:00:00', int $mmr = 2000): void
    {
        ArenaRound::create([
            'user_id' => $this->user->id, 'match_id' => $id, 'lobby_id' => $id, 'roster_key' => 'x', 'sequence' => 1,
            'bracket' => '3v3', 'played_at' => $at,
            'payload' => ['metadata' => ['durationInSeconds' => 60], 'analysis' => [
                'version' => 19, 'won' => $won, 'mmr' => ['us' => $mmr, 'them' => $mmr],
                'players' => [
                    ['guid' => "P-$priest", 'name' => "$priest-Realm-US", 'specExternalId' => 256, 'classSlug' => 'priest', 'side' => 'us', 'healer' => true, 'logger' => true, 'ilvl' => 340],
                    ['guid' => "M-$id", 'name' => "Mate$id-Realm-US", 'specExternalId' => $mate[0], 'classSlug' => $mate[1], 'side' => 'us', 'healer' => false, 'logger' => false],
                    ['guid' => "E-$id", 'name' => "Foe$id-Realm-US", 'specExternalId' => 64, 'classSlug' => 'mage', 'side' => 'them', 'healer' => false, 'logger' => false],
                ],
                'habits' => ["P-$priest" => ['casts' => $casts, 'free' => 60.0, 'control' => 0, 'kicks' => 0]],
                'breakdown' => ["P-$priest" => ['alive' => 60.0, 'idle' => 6.0, 'damage' => [], 'healing' => [['spell' => 'Penance', 'amount' => 1000000]], 'absorbs' => []]],
                'deaths' => [], 'lockout' => [], 'dispels' => [],
                'defensives' => ['us' => ['rows' => [['spell' => 'Fade', 'who' => "P-$priest", 'hp' => 100, 'needed' => false]]], 'them' => ['rows' => []]],
            ]],
        ]);
    }

    public function test_it_compares_two_players_on_the_games_picked(): void
    {
        $this->store('01', 'Ann', [103, 'druid'], ['Penance' => 10, 'Flash Heal' => 1, 'Shadow Mend' => 2]);
        $this->store('02', 'Ann', [64, 'mage'], ['Penance' => 30]);
        $this->store('03', 'Bob', [103, 'druid'], ['Penance' => 8, 'Flash Heal' => 3], false);

        $r = app(CompareTool::class)->run(
            new GameSet('Ann', specId: 256, with: [103]),
            new GameSet('Bob', specId: 256, with: [103]),
        );

        $this->assertSame([1, 1], [$r['sides'][0]['rounds'], $r['sides'][1]['rounds']], 'the round with a Frost Mage teammate is left out');
        $this->assertSame(['Feral Druid' => 1], $r['sides'][0]['playedWith']);
        $presses = collect($r['presses'])->keyBy('spell');
        $this->assertEquals(10.0, $presses['Penance']['a'], 'presses a free minute');
        $this->assertEquals(3.0, $presses['Flash Heal']['a'], 'Shadow Mend counts as Flash Heal');
        $this->assertArrayNotHasKey('Shadow Mend', $presses->all());
        $this->assertSame(['Shadow Mend'], $r['merged']);
        $this->assertSame('Fade', $r['defensives'][0][0]['spell']);
        $this->assertSame(0, $r['defensives'][0][0]['needed'], 'counted, not judged');
        $this->assertStringContainsString('small sample', implode(' ', $r['cautions']));
    }

    public function test_a_round_stored_twice_counts_once_and_rounds_can_be_left_out(): void
    {
        $this->store('01', 'Ann', [103, 'druid'], ['Penance' => 10]);
        $this->store('01b', 'Ann', [103, 'druid'], ['Penance' => 10]);
        $this->store('02', 'Ann', [103, 'druid'], ['Penance' => 10], true, '2026-10-08 20:00:00');

        $this->assertCount(2, (new GameSet('Ann'))->rows(), 'two uploads of one round');
        $second = ArenaRound::where('match_id', '02')->value('id');
        $this->assertCount(1, (new GameSet('Ann', exclude: [$second]))->rows());
        $this->assertCount(0, (new GameSet('Ann', with: [64]))->rows());
    }

    public function test_same_situation_keeps_what_both_played_paired_by_rating(): void
    {
        $this->store('01', 'Ann', [103, 'druid'], ['Penance' => 10], true, '2026-10-07 20:00:00', 2000);
        $this->store('02', 'Ann', [103, 'druid'], ['Penance' => 10], true, '2026-10-07 21:00:00', 2400);
        $this->store('03', 'Ann', [64, 'mage'], ['Penance' => 10], true, '2026-10-07 22:00:00', 2390);
        $this->store('04', 'Bob', [103, 'druid'], ['Penance' => 8], true, '2026-10-08 20:00:00', 2390);
        $id = fn (string $match) => ArenaRound::where('match_id', $match)->value('id');

        ['sets' => [$ann, $bob], 'report' => $report] = (new SameSituation(['teammates']))->gather(new GameSet('Ann'), new GameSet('Bob'));

        $this->assertSame([$id('02')], $ann->rows()->pluck('arena_round_id')->all(), 'the Feral round nearest in rating; the Frost Mage one is a situation Bob never played');
        $this->assertSame([$id('04')], $bob->rows()->pluck('arena_round_id')->all());
        $this->assertSame(['with Feral Druid' => 1], $report['situations']);
        $this->assertSame([3, 1], $report['from']);
        $this->assertSame(10, $report['medianMmrGap']);

        ['sets' => [$ann], 'report' => $report] = (new SameSituation(['teammates'], mmrGap: 5))->gather(new GameSet('Ann'), new GameSet('Bob'));
        $this->assertSame(0, $report['kept']);
        $this->assertCount(0, $ann->rows(), 'nothing kept means no rounds, not every round');

        $this->expectException(InvalidArgumentException::class);
        new SameSituation(['healers']);
    }

    public function test_specs_are_read_as_people_type_them(): void
    {
        $this->assertSame([103, 256], GameSet::parseSpecs('Feral, discipline-priest'));
        $this->assertSame([64], GameSet::parseSpecs('frost mage'));
        $this->assertSame('Rated Solo Shuffle', GameSet::parseBracket('shuffle'));
        $this->expectException(InvalidArgumentException::class);
        GameSet::parseSpecs('frost');
    }

    public function test_the_command_prints_the_comparison(): void
    {
        $this->store('01', 'Ann', [103, 'druid'], ['Penance' => 10]);
        $this->store('02', 'Bob', [103, 'druid'], ['Penance' => 8]);

        $this->artisan('wow:compare', ['first' => 'Ann', 'second' => 'Bob', '--with' => 'feral'])
            ->expectsOutputToContain('Compare two players: Discipline Priest')
            ->assertSuccessful();
        $this->artisan('wow:compare', ['first' => 'Ann', 'second' => 'Bob', '--with' => 'frost'])->assertFailed();
        $this->artisan('wow:compare', ['first' => 'Ann', 'second' => 'Bob', '--match' => 'teammate-classes,opponent-dps'])
            ->expectsOutputToContain('Kept 1 of 1 rounds for Ann-Realm-US and 1 of 1 for Bob-Realm-US, in 1 situations both played')
            ->assertSuccessful();
        $this->artisan('wow:compare', ['first' => 'Ann', 'second' => 'Bob', '--match' => 'healers'])->assertFailed();
    }
}
