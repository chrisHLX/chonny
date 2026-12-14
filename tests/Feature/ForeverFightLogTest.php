<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\ForeverFightLogController;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * A saved WoW Forever game's combat log lines, sent by the app for measuring how it finds fights
 * (ForeverFightShare, 0.6.47). The lines are real ones from a duel in Chriso's log of 1 Dec.
 */
class ForeverFightLogTest extends TestCase
{
    use RefreshDatabase;

    private const LINES = "12/1/2026 11:45:27.84511  SPELL_DAMAGE,Player-6801-000E7C24,\"Vemz-Gloomrot-PvP-US\",0x10548,0x80000000,Player-6800-013715EF,\"Crypto-Shot-PvP-US\",0x511,0x80000000,11269,\"Ambush\",0x1\n"
        ."12/1/2026 11:45:28.84511  SPELL_DAMAGE,Player-6801-000E7C24,\"Vemz-Gloomrot-PvP-US\",0x10548,0x80000000,Player-6800-013715EF,\"Crypto-Shot-PvP-US\",0x511,0x80000000,53,\"Backstab\",0x1\n";

    private string $storage;

    protected function setUp(): void
    {
        parent::setUp();
        $this->storage = sys_get_temp_dir().'/mc-forever-fights-'.uniqid();
        File::ensureDirectoryExists($this->storage.'/app');
        $this->app->useStoragePath($this->storage);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->storage);
        parent::tearDown();
    }

    private function part(array $overrides = []): array
    {
        return array_merge([
            'game' => 'Forever 2026-12-01 11-45 Tanaris',
            'log' => 'WoWCombatLog-120126_094239.txt',
            'bytes' => 368129,
            'part' => 1,
            'parts' => 2,
            'app' => '0.6.47',
            'text' => self::LINES,
        ], $overrides);
    }

    private function send(?string $key, array $data)
    {
        return $this->call('POST', '/api/forever/fights', [], [], [], array_filter([
            'HTTP_AUTHORIZATION' => $key ? 'Bearer '.$key : null,
            'CONTENT_TYPE' => 'application/gzip',
            'HTTP_ACCEPT' => 'application/json',
        ]), gzencode(json_encode($data)));
    }

    public function test_a_part_is_kept_gzipped_under_the_player_and_game_and_a_second_send_is_a_duplicate(): void
    {
        $user = User::factory()->create();
        $key = $user->issueCoachToken();

        $this->send($key, $this->part())->assertOk()->assertJson(['status' => 'stored']);
        $path = ForeverFightLogController::dir()."/{$user->id}/Forever 2026-12-01 11-45 Tanaris/WoWCombatLog-120126_094239.txt.368129.part001of002.txt.gz";
        $this->assertFileExists($path);
        $this->assertSame(self::LINES, gzdecode(file_get_contents($path)));

        $this->send($key, $this->part())->assertOk()->assertJson(['status' => 'duplicate']);
        $this->send($key, $this->part(['part' => 2]))->assertOk()->assertJson(['status' => 'stored']);
        $this->assertCount(2, File::files(dirname($path)));
    }

    public function test_a_player_who_turned_sharing_off_is_declined_and_nothing_is_kept(): void
    {
        $user = User::factory()->create(['pool_opt_out_at' => now()]);

        $this->send($user->issueCoachToken(), $this->part())->assertStatus(403)->assertJson(['status' => 'declined']);
        $this->assertDirectoryDoesNotExist(ForeverFightLogController::dir());
    }

    public function test_names_that_could_leave_the_folder_and_bad_parts_are_rejected(): void
    {
        $key = User::factory()->create()->issueCoachToken();

        foreach ([
            ['game' => '../../etc'],
            ['game' => 'Forever 2026-12-01 11-45 ../x'],
            ['game' => 'Forever 2026-12-01 11-45 a\\b'],
            ['log' => '../WoWCombatLog-1.txt'],
            ['log' => 'notes.txt'],
            ['part' => 3],
            ['part' => 0],
            ['bytes' => '12'],
            ['text' => ''],
        ] as $bad) {
            $this->send($key, $this->part($bad))->assertStatus(422)->assertJson(['status' => 'rejected']);
        }
        $this->assertDirectoryDoesNotExist(ForeverFightLogController::dir());
    }

    public function test_without_a_key_nothing_is_taken(): void
    {
        $this->send(null, $this->part())->assertStatus(401);
        $this->send('not-a-key', $this->part())->assertStatus(401);
    }
}
