<?php

namespace Tests\Feature;

use App\Console\Commands\ContextReport;
use App\Console\Commands\SpellUpdateReport;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class DailyReportTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // The errors check reads storage/logs/laravel.log: an empty storage, so the PC's own log
        // can't change the result.
        $dir = sys_get_temp_dir().'/daily-report-test-'.getmypid();
        @mkdir($dir.'/logs', 0777, true);
        @mkdir($dir.'/app', 0777, true);
        @unlink($dir.'/logs/laravel.log');
        $this->app->useStoragePath($dir);
        // Both PC checks reported today, so the other tests see them as OK.
        $this->pcCheck(SpellUpdateReport::STATE, ['result' => 'none', 'build' => '12.1.7.1']);
        $this->pcCheck(ContextReport::STATE, ['result' => 'none']);
    }

    private function pcCheck(string $file, ?array $state, string $at = 'now'): void
    {
        $path = storage_path('app/'.$file);
        if ($state === null) {
            @unlink($path);

            return;
        }
        file_put_contents($path, json_encode($state + ['checkedAt' => now()->modify($at)->toIso8601String()]));
    }

    private function leaderboardSeen(string $region, \DateTimeInterface $at): void
    {
        DB::table('pvp_leaderboard_entries')->insert([
            'region' => $region, 'season' => 42, 'bracket' => '3v3', 'blizzard_character_id' => random_int(1, 1e9),
            'name' => 'Someone', 'realm_slug' => 'realm', 'rank' => 1, 'rating' => 2400, 'seen_at' => $at,
        ]);
    }

    private function quietOtherwise(): void
    {
        Http::fake(['*' => Http::response('ok')]);
        Mail::fake();
        $this->leaderboardSeen('us', now()->subHours(3));
        $this->leaderboardSeen('eu', now()->subHours(3));
    }

    public function test_a_spell_check_never_recorded_is_a_warning(): void
    {
        $this->quietOtherwise();
        $this->pcCheck(SpellUpdateReport::STATE, null);

        $this->artisan('ops:daily-report', ['--dry-run' => true])
            ->expectsOutputToContain('1 to look at (Spell data)')
            ->expectsOutputToContain('No weekly spell check has been recorded on the server yet')
            ->assertSuccessful();
    }

    public function test_a_skipped_pc_check_is_a_warning(): void
    {
        $this->quietOtherwise();
        $this->pcCheck(SpellUpdateReport::STATE, ['result' => 'skipped', 'note' => 'the repo has uncommitted changes']);
        $this->pcCheck(ContextReport::STATE, ['result' => 'skipped', 'note' => 'the repo has uncommitted changes']);

        $this->artisan('ops:daily-report', ['--dry-run' => true])
            ->expectsOutputToContain('2 to look at (Spell data, Context)')
            ->expectsOutputToContain('was skipped: the repo has uncommitted changes')
            ->assertSuccessful();
    }

    public function test_a_spell_check_over_eight_days_old_is_a_warning(): void
    {
        $this->quietOtherwise();
        $this->pcCheck(SpellUpdateReport::STATE, ['result' => 'updated', 'build' => '12.1.7.2'], '-9 days');

        $this->artisan('ops:daily-report', ['--dry-run' => true])
            ->expectsOutputToContain('1 to look at (Spell data)')
            ->expectsOutputToContain('and updated the site to build 12.1.7.2')
            ->assertSuccessful();
    }

    public function test_all_ok_sends_a_summary(): void
    {
        Http::fake(['*' => Http::response('ok')]);
        Mail::fake();
        $this->leaderboardSeen('us', now()->subHours(3));
        $this->leaderboardSeen('eu', now()->subHours(3));

        $this->artisan('ops:daily-report', ['--to' => 'me@example.test'])
            ->expectsOutputToContain('MindCollector daily check: all clear')
            ->expectsOutputToContain('All 7 checks passed')
            ->expectsOutputToContain('a test job went through')
            ->expectsOutputToContain('US and EU were both pulled 3 hours ago')
            ->assertSuccessful();
    }

    public function test_a_stale_leaderboard_and_a_down_site_are_named_in_the_subject_and_listed_first(): void
    {
        Http::fake(['*' => Http::response('down', 502)]);
        Mail::fake();
        $this->leaderboardSeen('us', now()->subDays(3));
        $this->leaderboardSeen('eu', now()->subHours(3));

        $this->artisan('ops:daily-report', ['--dry-run' => true])
            ->expectsOutputToContain('2 to look at (Website, Leaderboards)')
            ->expectsOutputToContain('2 of 7 checks need a look')
            ->expectsOutputToContain("the 6pm pull didn't run or failed")
            ->assertSuccessful();
    }

    public function test_a_failed_job_is_reported_in_words_without_its_api_key(): void
    {
        Http::fake(['*' => Http::response('ok')]);
        $this->leaderboardSeen('us', now());
        $this->leaderboardSeen('eu', now());
        DB::table('failed_jobs')->insert([
            'uuid' => 'x', 'connection' => 'redis', 'queue' => 'default', 'failed_at' => now(),
            'payload' => json_encode(['displayName' => 'App\Jobs\FetchPlayerExperience']),
            'exception' => "Exception: timed out for https://api.example/v1?key=SECRET123&x=1\n#0 trace",
        ]);

        $this->artisan('ops:daily-report', ['--dry-run' => true])
            ->expectsOutputToContain("Looking up players' rating history: Exception: timed out for https://api.example/v1?key=[hidden]&x=1")
            ->doesntExpectOutputToContain('SECRET123')
            ->assertSuccessful();
    }

    public function test_a_timed_out_page_build_names_its_player_and_uploads_are_counted_by_player(): void
    {
        Http::fake(['*' => Http::response('ok')]);
        $this->leaderboardSeen('us', now());
        $this->leaderboardSeen('eu', now());
        $player = User::factory()->create(['name' => 'Muroto']);
        DB::table('failed_jobs')->insert([
            'uuid' => 'y', 'connection' => 'redis', 'queue' => 'default', 'failed_at' => now(),
            'payload' => json_encode(['displayName' => 'App\Jobs\BuildCoachPages',
                'data' => ['command' => 'O:24:"App\Jobs\BuildCoachPages":2:{s:4:"part";i:2;s:6:"userId";i:'.$player->id.';}']]),
            'exception' => "Illuminate\Queue\TimeoutExceededException: App\Jobs\BuildCoachPages has timed out. in /var/www/x.php:12\n#0 trace",
        ]);

        $this->artisan('ops:daily-report', ['--dry-run' => true])
            ->expectsOutputToContain("Building the game pages for Muroto (#{$player->id}): ran out of time")
            ->expectsOutputToContain('New accounts: 1 (Muroto)')
            ->expectsOutputToContain('Arena rounds uploaded: 0')
            ->assertSuccessful();
    }

    public function test_the_game_cards_players_open_and_the_tabs_they_press_are_listed(): void
    {
        Http::fake(['*' => Http::response('ok')]);
        $this->leaderboardSeen('us', now());
        $this->leaderboardSeen('eu', now());
        $muroto = User::factory()->create(['name' => 'Muroto']);
        $seen = fn (string $page, ?string $slot = null, $at = null) => DB::table('page_view_events')->insert([
            'page' => $page, 'slot' => $slot, 'user_id' => $muroto->id, 'is_bot' => false, 'created_at' => $at ?? now(),
        ]);
        $seen('card_open');
        $seen('card_open');
        $seen('card_tab', 'moments');
        $seen('card_tab', 'basics');
        $seen('card_tab', 'basics');
        $seen('card_timeline');
        $seen('card_tab', 'damage', now()->subDays(3));

        $this->artisan('ops:daily-report', ['--dry-run' => true])
            ->expectsOutputToContain('Game cards: Muroto: 2 opened; tabs Basics 2, Improve 1; 1 timeline')
            ->expectsOutputToContain('Card tabs, last 7 days: Basics 2, Improve 1, Damage & healing 1 (2 cards opened, 1 timeline)')
            ->assertSuccessful();
    }

    public function test_ideas_from_players_are_listed_and_a_quiet_day_says_nothing(): void
    {
        $this->quietOtherwise();
        $this->artisan('ops:daily-report', ['--dry-run' => true])->doesntExpectOutputToContain('Ideas from players')->assertSuccessful();

        $user = User::factory()->create(['name' => 'Tester']);
        DB::table('arena_notes')->insert([
            ['user_id' => $user->id, 'kind' => 'idea', 'body' => 'Show <b>snares</b> too', 'created_at' => now()->subHour(), 'updated_at' => now()],
            ['user_id' => $user->id, 'kind' => 'idea', 'body' => 'An old one', 'created_at' => now()->subDays(3), 'updated_at' => now()],
            ['user_id' => $user->id, 'kind' => 'note', 'body' => 'My private note', 'created_at' => now()->subHour(), 'updated_at' => now()],
        ]);
        Artisan::call('ops:daily-report', ['--html' => true]);
        $html = Artisan::output();
        $this->assertStringContainsString('1 idea in the last 24 hours', $html);
        $this->assertStringContainsString('Tester: Show &lt;b&gt;snares', $html);
        $this->assertStringNotContainsString('An old one', $html);
        $this->assertStringNotContainsString('My private note', $html, 'a personal note is nobody else\'s to read');
    }
}
