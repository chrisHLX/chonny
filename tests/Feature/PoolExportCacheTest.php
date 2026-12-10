<?php

namespace Tests\Feature;

use App\Console\Commands\ExportPopulationPool;
use App\Http\Services\RoundAnalysisService;
use App\Models\ArenaRound;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * wow:pool-export keeps each round's line between runs and decodes a payload again only when the
 * round changed (2026-12-10): decoding all of them every run was most of why RefreshPopulationNorms
 * timed out.
 */
class PoolExportCacheTest extends TestCase
{
    use RefreshDatabase;

    private string $out;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        File::deleteDirectory(ExportPopulationPool::cacheDir());
        $this->out = storage_path('framework/testing/pool-cache-test.jsonl.gz');
    }

    protected function tearDown(): void
    {
        File::deleteDirectory(ExportPopulationPool::cacheDir());
        @unlink($this->out);
        parent::tearDown();
    }

    private function payload(?int $version = null, ?int $mmr = 1800): array
    {
        return [
            'metadata' => ['startInfo' => ['bracket' => '3v3'], 'durationInSeconds' => 120],
            'analysis' => ['version' => $version ?? RoundAnalysisService::VERSION, 'won' => true, 'mmr' => $mmr,
                'players' => [], 'deaths' => [], 'goes' => []],
        ];
    }

    private function round(User $user, string $match, array $payload): ArenaRound
    {
        return ArenaRound::create(['user_id' => $user->id, 'match_id' => $match, 'lobby_id' => $match, 'roster_key' => 'r',
            'bracket' => '3v3', 'played_at' => now(), 'payload' => $payload]);
    }

    /** @return list<array> */
    private function games(): array
    {
        return array_map(fn ($l) => json_decode($l, true), array_values(array_filter(explode("\n", gzdecode(file_get_contents($this->out))))));
    }

    public function test_a_second_run_reads_unchanged_rounds_from_the_cache_with_the_same_output(): void
    {
        $a = User::factory()->create();
        $b = User::factory()->create();
        $this->round($a, 'm1', $this->payload());
        $this->round($b, 'm1', $this->payload(mmr: 2400));      // the same match from a second player: counted once
        $this->round($a, 'm2', $this->payload(version: 1));    // measured at an older version: left out

        $this->artisan('wow:pool-export', ['--out' => $this->out])
            ->expectsOutputToContain('1 round(s) measured at an older version left out; 3 round(s) read, 0 from the cache')->assertSuccessful();
        $first = file_get_contents($this->out);
        $this->assertSame([['m1', 1800]], array_map(fn ($g) => [$g['id'], $g['mmr']], $this->games()));

        $this->artisan('wow:pool-export', ['--out' => $this->out])
            ->expectsOutputToContain('1 round(s) measured at an older version left out; 0 round(s) read, 3 from the cache')->assertSuccessful();
        $this->assertSame(gzdecode($first), gzdecode(file_get_contents($this->out)));
    }

    public function test_a_changed_round_is_read_again_and_a_deleted_one_leaves_the_cache(): void
    {
        $user = User::factory()->create();
        $changed = $this->round($user, 'm1', $this->payload(version: 1));
        $gone = $this->round($user, 'm2', $this->payload());
        $this->artisan('wow:pool-export', ['--out' => $this->out])->assertSuccessful();
        $this->assertSame(['m2'], array_column($this->games(), 'id'));

        // Re-measured by its owner's app a second later: a new updated_at.
        $this->travel(1)->seconds();
        $changed->update(['payload' => $this->payload()]);
        $gone->delete();

        $this->artisan('wow:pool-export', ['--out' => $this->out])
            ->expectsOutputToContain('1 round(s) read, 0 from the cache')->assertSuccessful();
        $this->assertSame(['m1'], array_column($this->games(), 'id'));
        $this->assertFileDoesNotExist(ExportPopulationPool::cacheDir()."/{$gone->id}.txt");
    }

    public function test_fresh_ignores_the_cache_and_a_stale_key_reads_every_round_again(): void
    {
        $round = $this->round(User::factory()->create(), 'm1', $this->payload());
        $this->artisan('wow:pool-export', ['--out' => $this->out])->assertSuccessful();

        $this->artisan('wow:pool-export', ['--out' => $this->out, '--fresh' => true])
            ->expectsOutputToContain('1 round(s) read, 0 from the cache')->assertSuccessful();

        // A line cached by other code (another version or another PopulationGame) is not reused.
        $path = ExportPopulationPool::cacheDir()."/{$round->id}.txt";
        file_put_contents($path, preg_replace('/^[^\t]+/', 'old-key', file_get_contents($path)));
        $this->artisan('wow:pool-export', ['--out' => $this->out])
            ->expectsOutputToContain('1 round(s) read, 0 from the cache')->assertSuccessful();
    }
}
