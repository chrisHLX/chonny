<?php

namespace Tests\Feature;

use App\Models\ArenaRound;
use App\Models\User;
use App\Support\RoundSlim;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * The slim copy of each round the summary pages read (RoundSlim, ArenaRound::readSlim, 2026-12-16).
 * What's worth pinning: what the cut drops and what it keeps (the pages themselves were compared
 * byte for byte, full payload against slim copy, on 858 real rounds), that a copy is cached and used,
 * and that a copy is never served after its round's payload changed.
 */
class RoundSlimTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        File::deleteDirectory(RoundSlim::dir());
    }

    private function payload(int $won = 1): array
    {
        return [
            'analysis' => [
                'version' => 30, 'won' => (bool) $won, 'mmr' => ['us' => 2400],
                'players' => [['guid' => 'Player-1', 'name' => 'Me-Realm', 'logger' => true, 'side' => 'us', 'spec' => 'Holy Paladin', 'kit' => [['spell' => 'Divine Shield']]]],
                'deaths' => [['who' => 'Player-2', 't' => 40, 'hits' => [['spell' => 'Chaos Bolt', 'amount' => 90000]], 'defensives30s' => [], 'answers' => ['rows' => []]]],
                'goes' => [['side' => 'them', 'kill' => true, 'burst' => [1, 2], 'defNames' => ['Pain Suppression'], 'cover' => ['bigDown' => 2, 'down' => ['x'], 'answers' => ['y']], 'links' => [['cat' => 'control', 'spell' => 'Fear']]]],
                'timeline' => ['casts' => ['Player-1' => [[1, 'Flash of Light']]], 'defUp' => [[1]], 'offUp' => [[2]]],
                'overlaps' => ['rows' => [1]],
                'debuffs' => ['Player-1' => [['Polymorph', 3, 9]]],
            ],
            'metadata' => ['durationInSeconds' => 125, 'units' => [['id' => 'Player-1']]],
            'throughput' => ['players' => ['Player-1' => ['damageTaken' => 500, 'damageDone' => 900]]],
            'combatants' => ['Player-1' => ['talents' => [1, 2, 3]]],
            'moments' => [['committed' => [1]]],
        ];
    }

    private function round(User $user, string $match = 'm1'): ArenaRound
    {
        return ArenaRound::create([
            'user_id' => $user->id, 'lobby_id' => 'lobby-'.$match, 'roster_key' => 'r', 'match_id' => $match,
            'bracket' => '3v3', 'played_at' => now()->subHour(), 'payload' => $this->payload(),
        ]);
    }

    public function test_the_cut_drops_what_no_summary_page_reads_and_keeps_the_rest(): void
    {
        $slim = RoundSlim::slim($this->payload());
        $a = $slim['analysis'];

        $this->assertArrayNotHasKey('combatants', $slim);
        $this->assertArrayNotHasKey('moments', $slim);
        $this->assertSame(['durationInSeconds' => 125], $slim['metadata']);
        // damage taken only, still keyed by the player
        $this->assertSame(['players' => ['Player-1' => ['damageTaken' => 500]]], $slim['throughput']);
        $this->assertArrayNotHasKey('hits', $a['deaths'][0]);
        $this->assertArrayNotHasKey('defensives30s', $a['deaths'][0]);
        $this->assertSame(['rows' => []], $a['deaths'][0]['answers']);
        $this->assertSame(['bigDown' => 2], $a['goes'][0]['cover']);
        $this->assertArrayNotHasKey('burst', $a['goes'][0]);
        $this->assertSame([['cat' => 'control', 'spell' => 'Fear']], $a['goes'][0]['links']);
        $this->assertArrayNotHasKey('kit', $a['players'][0]);
        $this->assertSame('Holy Paladin', $a['players'][0]['spec']);
        $this->assertArrayNotHasKey('overlaps', $a);
        $this->assertSame(['casts' => ['Player-1' => [[1, 'Flash of Light']]]], $a['timeline']);
        $this->assertSame(['Player-1' => [['Polymorph', 3, 9]]], $a['debuffs']);

        $this->assertSame([], RoundSlim::slim(['metadata' => []]));
    }

    public function test_read_slim_gives_the_cached_copy_and_never_one_from_before_a_payload_change(): void
    {
        $user = User::factory()->create();
        $round = $this->round($user);

        $read = ArenaRound::readSlim($user->id, fn (array $p) => $p);
        $this->assertCount(1, $read);
        $this->assertSame(RoundSlim::slim($this->payload()), $read[0][1]);
        $this->assertArrayNotHasKey('payload', $read[0][0]->getAttributes());
        $this->assertFileExists(RoundSlim::dir()."/{$round->id}.json");

        // Cached: the next read takes the file, not the payload.
        DB::table('arena_rounds')->where('id', $round->id)->update(['payload' => json_encode(['analysis' => ['won' => false]])]);
        $this->assertTrue(ArenaRound::readSlim($user->id, fn (array $p) => $p)[0][1]['analysis']['won']);

        // A save through the model drops the copy, so the change is read.
        $round->refresh();
        $round->payload = $this->payload(0);
        $round->save();
        $this->assertFileDoesNotExist(RoundSlim::dir()."/{$round->id}.json");
        $this->assertFalse(ArenaRound::readSlim($user->id, fn (array $p) => $p)[0][1]['analysis']['won']);
    }

    public function test_a_copy_stamped_with_another_updated_at_is_cut_again(): void
    {
        $user = User::factory()->create();
        $round = $this->round($user);
        ArenaRound::readSlim($user->id, fn (array $p) => $p);

        // A payload write that skipped the model's hook but moved updated_at, as a raw write should.
        DB::table('arena_rounds')->where('id', $round->id)->update([
            'payload' => json_encode($this->payload(0)), 'updated_at' => now()->addMinute(),
        ]);
        $this->assertFalse(ArenaRound::readSlim($user->id, fn (array $p) => $p)[0][1]['analysis']['won']);
    }

    public function test_a_deleted_round_leaves_the_cache(): void
    {
        $user = User::factory()->create();
        $round = $this->round($user);
        ArenaRound::readSlim($user->id, fn (array $p) => $p);
        $this->assertFileExists(RoundSlim::dir()."/{$round->id}.json");

        $round->delete();
        $this->assertFileDoesNotExist(RoundSlim::dir()."/{$round->id}.json");
    }
}
