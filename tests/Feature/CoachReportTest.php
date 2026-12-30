<?php

namespace Tests\Feature;

use App\Models\AppReport;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * The desktop app's problems and daily check-in (POST /api/coach/report, app 0.6.50) and how the
 * daily check email shows them ("Desktop app").
 */
class CoachReportTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // The daily check reads storage (laravel.log, the app's version.json): an empty one.
        $dir = sys_get_temp_dir().'/coach-report-test-'.getmypid();
        @mkdir($dir.'/logs', 0777, true);
        @mkdir($dir.'/app', 0777, true);
        @unlink($dir.'/logs/laravel.log');
        $this->app->useStoragePath($dir);
    }

    private function report(string $key, array $body)
    {
        return $this->withHeader('Authorization', 'Bearer '.$key)->postJson('/api/coach/report', $body);
    }

    public function test_problems_and_a_check_in_are_stored_without_user_names_emails_or_keys(): void
    {
        $user = User::factory()->create();
        $key = $user->issueCoachToken();

        $this->report($key, [
            'appVersion' => '0.6.50',
            'os' => 'Windows 10.0.26100',
            'problems' => [
                ['kind' => 'error', 'message' => 'Could not move C:\\Users\\chris\\Documents\\WoWCombatLog.txt: in use', 'count' => 3, 'first' => '2026-12-24 10:00:00', 'last' => '2026-12-24 10:20:00'],
                ['kind' => 'crash', 'message' => 'NullReferenceException for someone@example.com at https://x.test/a?key=abc123 Bearer '.str_repeat('a', 48)],
            ],
            'checkin' => ['lastFound' => '2026-12-24 09:00:00', 'lastSent' => '2026-12-24 09:00:05', 'failedRounds' => 0, 'logsFolder' => true],
        ])->assertOk()->assertJson(['status' => 'stored', 'stored' => 3]);

        $error = AppReport::where('kind', 'error')->sole();
        $this->assertSame('Could not move C:\\Users\\…\\Documents\\WoWCombatLog.txt: in use', $error->message);
        $this->assertSame(3, $error->count);
        $this->assertSame($user->id, $error->user_id);
        $crash = AppReport::where('kind', 'crash')->sole()->message;
        $this->assertStringNotContainsString('someone@example.com', $crash);
        $this->assertStringNotContainsString('abc123', $crash);
        $this->assertStringNotContainsString(str_repeat('a', 48), $crash);
        $this->assertSame('2026-12-24 09:00:05', AppReport::where('kind', 'checkin')->sole()->data['lastSent']);
    }

    /** 0.8.0 says which games are on; one without Midnight has no WoW logs to find. */
    public function test_the_check_in_keeps_which_games_are_on(): void
    {
        $key = User::factory()->create()->issueCoachToken();
        $send = fn (array $checkin) => $this->report($key, ['appVersion' => '0.8.0', 'checkin' => $checkin]);

        $send(['games' => ['wow', 'forever'], 'logsFolder' => false])->assertOk();
        $data = AppReport::where('kind', 'checkin')->latest('id')->first()->data;
        $this->assertSame(['wow', 'forever'], $data['games']);
        $this->assertFalse($data['logsFolder']);

        $send(['games' => ['forever'], 'logsFolder' => null])->assertOk();
        $data = AppReport::where('kind', 'checkin')->latest('id')->first()->data;
        $this->assertSame(['forever'], $data['games']);
        $this->assertNull($data['logsFolder']);

        $send(['games' => ['<script>']])->assertStatus(422);
    }

    /** The body the app itself sent (`--report-once`, 0.6.50, caught on 2026-12-24), as it is. */
    public function test_the_apps_own_report_is_taken_as_sent(): void
    {
        $key = User::factory()->create()->issueCoachToken();
        $body = json_decode(file_get_contents(base_path('tests/fixtures/app-report-0.6.50.json')), true);

        $this->report($key, $body)->assertOk()->assertJson(['status' => 'stored', 'stored' => 4]);

        $this->assertSame(2, AppReport::where('kind', 'error')->where('message', 'like', 'Could not move%')->sole()->count);
        $this->assertStringContainsString('InvalidOperationException', AppReport::where('kind', 'crash')->sole()->message);
        $this->assertSame('0.6.50', AppReport::where('kind', 'checkin')->sole()->app_version);
    }

    public function test_a_report_needs_a_key_and_a_version(): void
    {
        $this->postJson('/api/coach/report', ['appVersion' => '0.6.50'])->assertStatus(401);

        $key = User::factory()->create()->issueCoachToken();
        $this->report($key, ['problems' => [['kind' => 'error', 'message' => 'x']]])->assertStatus(422);
        $this->report($key, ['appVersion' => '0.6.50', 'problems' => [['kind' => 'something', 'message' => 'x']]])->assertStatus(422);
        $this->assertSame(0, AppReport::count());
    }

    public function test_the_daily_check_lists_crashes_and_a_game_found_but_not_sent_but_not_a_network_blip_alone(): void
    {
        Http::fake(['*' => Http::response('ok')]);
        Mail::fake();
        $sean = User::factory()->create(['name' => 'Sean']);
        $muroto = User::factory()->create(['name' => 'Muroto']);

        AppReport::create(['user_id' => $sean->id, 'kind' => 'error', 'message' => 'Error: No such host is known. (mindcollector.com:443)', 'count' => 4, 'app_version' => '0.6.50']);
        AppReport::create(['user_id' => $sean->id, 'kind' => 'checkin', 'app_version' => '0.6.50', 'data' => ['lastFound' => now('UTC')->subHours(2)->format('Y-m-d H:i:s'), 'lastSent' => now('UTC')->subHours(2)->format('Y-m-d H:i:s'), 'failedRounds' => 0, 'logsFolder' => true]]);

        // Only a network blip from one player: listed, and nothing to look at.
        $this->artisan('ops:daily-report', ['--dry-run' => true])
            ->expectsOutputToContain('Sean (0.6.50): Error: No such host is known')
            ->expectsOutputToContain('OK     Desktop app: 4 problems reported in the last 24 hours. 1 app checked in today: Sean (0.6.50).')
            ->assertSuccessful();

        AppReport::create(['user_id' => $muroto->id, 'kind' => 'crash', 'message' => 'InvalidOperationException: Collection was modified', 'app_version' => '0.6.50']);
        AppReport::create(['user_id' => $muroto->id, 'kind' => 'checkin', 'app_version' => '0.6.50', 'data' => ['lastFound' => now('UTC')->subHours(3)->format('Y-m-d H:i:s'), 'lastSent' => now('UTC')->subDays(2)->format('Y-m-d H:i:s'), 'failedRounds' => 5, 'logsFolder' => true]]);

        $this->artisan('ops:daily-report', ['--dry-run' => true])
            ->expectsOutputToContain('Look   Desktop app:')
            ->expectsOutputToContain('Crash: Muroto (0.6.50): InvalidOperationException: Collection was modified')
            ->expectsOutputToContain('Muroto (0.6.50): found a game in the log 3 hours ago but last sent one 2 days ago.')
            ->expectsOutputToContain('Muroto (0.6.50): 5 rounds could not be sent')
            ->assertSuccessful();
    }

    public function test_the_daily_check_says_which_games_are_on_and_looks_for_wow_logs_only_with_midnight_on(): void
    {
        Http::fake(['*' => Http::response('ok')]);
        Mail::fake();
        $forever = User::factory()->create(['name' => 'Sean']);
        AppReport::create(['user_id' => $forever->id, 'kind' => 'checkin', 'app_version' => '0.8.0', 'data' => ['games' => ['forever'], 'logsFolder' => null]]);

        $this->artisan('ops:daily-report', ['--dry-run' => true])
            ->expectsOutputToContain('Games on this week: ')
            ->doesntExpectOutputToContain('logs folder')
            ->assertSuccessful();
    }

    public function test_reports_older_than_ninety_days_are_removed_by_the_daily_check(): void
    {
        Http::fake(['*' => Http::response('ok')]);
        Mail::fake();
        $user = User::factory()->create();
        $old = AppReport::create(['user_id' => $user->id, 'kind' => 'error', 'message' => 'old', 'app_version' => '0.6.50']);
        $old->forceFill(['created_at' => now()->subDays(91)])->save();
        AppReport::create(['user_id' => $user->id, 'kind' => 'error', 'message' => 'new', 'app_version' => '0.6.50']);

        $this->artisan('ops:daily-report', ['--dry-run' => true])->assertSuccessful();

        $this->assertSame(['new'], AppReport::pluck('message')->all());
    }
}
