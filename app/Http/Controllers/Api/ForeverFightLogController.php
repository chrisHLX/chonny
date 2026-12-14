<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\RateLimiter;

/**
 * The combat log lines of each saved WoW Forever game, sent by the app (ForeverFightShare, 0.6.47,
 * 2026-12-14), to measure and improve how the app finds fights (FightFinder) on everyone's play.
 * Chriso: "is there a way we can sync them up every now and then for training purposes".
 *
 * Kept as files, not rows: research input read offline, never shown on a page (rule 14). Each part as
 * sent, gzipped, at storage/app/forever-fights/{user}/{game folder}/{log}.{bytes}.partNNNofMMM.txt.gz,
 * so a piece is whole when all its parts are there. Pulled to E:\MindCollector\forever-fights to read
 * (docs/forever/fight-logs.md). A player who turned sharing off on Your games is refused ("declined").
 */
class ForeverFightLogController extends Controller
{
    /** Below this much free disk the box takes no more (one vCPU, one disk shared with the site). */
    public const MIN_FREE_BYTES = 3 * 1024 ** 3;

    /** A part is 2M characters at most (the app's ForeverFightShare.PartChars); bytes allow for UTF-8. */
    public const MAX_PART_BYTES = 8 * 1024 * 1024;

    public static function dir(): string
    {
        return storage_path('app/forever-fights');
    }

    /** POST /api/forever/fights: one part of one game's lines, gzipped JSON with the player's key. */
    public function store(Request $request): JsonResponse
    {
        $user = User::forCoachToken($request->bearerToken());
        if (! $user) {
            return response()->json(['status' => 'unauthorised'], 401);
        }
        if ($user->pool_opt_out_at !== null) {
            return response()->json(['status' => 'declined', 'reason' => 'Sharing is turned off on Your games.'], 403);
        }
        $key = 'forever-fights:'.$user->id;
        // A first sync sends every game the player has kept: a few hundred parts at most.
        if (RateLimiter::tooManyAttempts($key, 600)) {
            return response()->json(['status' => 'rate-limited', 'retryAfter' => RateLimiter::availableIn($key)], 429);
        }
        RateLimiter::hit($key, 3600);

        $data = json_decode((string) @gzdecode($request->getContent()), true);
        if (! is_array($data)) {
            return $this->rejected('Not readable gzipped JSON.');
        }
        $game = $data['game'] ?? null;
        $log = $data['log'] ?? null;
        $bytes = $data['bytes'] ?? null;
        $part = $data['part'] ?? null;
        $parts = $data['parts'] ?? null;
        $text = $data['text'] ?? null;
        // "Forever 2026-11-13 00-34 Arathi Basin": the app's game folder (ForeverPages.FolderName)
        if (! is_string($game) || ! preg_match('/^Forever \d{4}-\d{2}-\d{2} \d{2}-\d{2} [^\\\\\/:*?"<>|\x00-\x1f]{1,80}$/u', $game) || basename($game) !== $game) {
            return $this->rejected('Not a Forever game folder name.');
        }
        if (! is_string($log) || ! preg_match('/^WoWCombatLog-[0-9_]+(-\d+)?\.txt$/', $log)) {
            return $this->rejected('Not a combat log name.');
        }
        if (! is_int($bytes) || $bytes < 0 || ! is_int($parts) || $parts < 1 || $parts > 500 || ! is_int($part) || $part < 1 || $part > $parts) {
            return $this->rejected('Part numbers out of range.');
        }
        if (! is_string($text) || $text === '' || strlen($text) > self::MAX_PART_BYTES) {
            return $this->rejected('No lines, or too many for one part.');
        }

        $folder = self::dir().'/'.$user->id.'/'.$game;
        $path = $folder.'/'.sprintf('%s.%d.part%03dof%03d.txt.gz', $log, $bytes, $part, $parts);
        if (File::exists($path)) {
            return response()->json(['status' => 'duplicate']);
        }
        $free = @disk_free_space(storage_path());
        if ($free !== false && $free < self::MIN_FREE_BYTES) {
            return response()->json(['status' => 'later', 'reason' => 'The website is short of disk space.'], 503);
        }
        File::ensureDirectoryExists($folder);
        File::put($path.'.tmp', gzencode($text, 6));
        File::move($path.'.tmp', $path);

        return response()->json(['status' => 'stored']);
    }

    private function rejected(string $reason): JsonResponse
    {
        return response()->json(['status' => 'rejected', 'reason' => $reason], 422);
    }
}
