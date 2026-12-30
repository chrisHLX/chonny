<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AppReport;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;

/**
 * POST /api/coach/report (app 0.6.50, 2026-12-24): the desktop app's problems and its daily check-in,
 * with the player's key like the uploads. The app sends a batch at most every fifteen minutes, a
 * crash on its next start, and a check-in once a day; it is off when the player turns off "Send the
 * app's problems" in Settings. Shown in the daily check email ("Desktop app").
 *
 * Times are UTC, as "Y-m-d H:i:s". Messages are scrubbed again here (AppReport::scrub).
 */
class CoachReportController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        $user = User::forCoachToken($request->bearerToken());
        if (! $user) {
            return response()->json(['status' => 'unauthorised'], 401);
        }
        $limit = 'coach-report:'.$user->id;
        if (RateLimiter::tooManyAttempts($limit, 20)) {
            return response()->json(['status' => 'rate-limited', 'retryAfter' => RateLimiter::availableIn($limit)], 429);
        }
        RateLimiter::hit($limit, 3600);

        $date = ['nullable', 'date_format:Y-m-d H:i:s'];
        $v = Validator::make($request->all(), [
            'appVersion' => ['required', 'string', 'max:32', 'regex:/^\d+\.\d+\.\d+$/'],
            'os' => ['nullable', 'string', 'max:64'],
            'problems' => ['nullable', 'array', 'max:50'],
            'problems.*.kind' => ['required', 'in:error,crash'],
            'problems.*.message' => ['required', 'string', 'max:4000'],
            'problems.*.count' => ['nullable', 'integer', 'min:1', 'max:1000000'],
            'problems.*.first' => $date,
            'problems.*.last' => $date,
            'checkin' => ['nullable', 'array'],
            'checkin.startedAt' => $date,
            'checkin.lastFound' => $date,
            'checkin.lastSent' => $date,
            'checkin.newestLog' => $date,
            'checkin.failedRounds' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            'checkin.logsFolder' => ['nullable', 'boolean'],
            // Which games are on in the app (0.8.0), by config/platform.php's ids.
            'checkin.games' => ['nullable', 'array', 'max:10'],
            'checkin.games.*' => ['string', 'max:20', 'regex:/^[a-z0-9]+$/'],
        ]);
        if ($v->fails()) {
            return response()->json(['status' => 'rejected', 'reason' => $v->errors()->first()], 422);
        }
        $data = $v->validated();
        $common = ['user_id' => $user->id, 'app_version' => $data['appVersion'], 'os' => isset($data['os']) ? AppReport::scrub($data['os']) : null];
        $at = fn (?string $t) => $t ? Carbon::parse($t, 'UTC') : null;

        $stored = 0;
        foreach ($data['problems'] ?? [] as $p) {
            $message = AppReport::scrub($p['message']);
            if ($message === '') {
                continue;
            }
            AppReport::create($common + [
                'kind' => $p['kind'],
                'message' => $message,
                'count' => $p['count'] ?? 1,
                'first_at' => $at($p['first'] ?? null),
                'last_at' => $at($p['last'] ?? null),
            ]);
            $stored++;
        }

        if (isset($data['checkin'])) {
            $c = $data['checkin'];
            AppReport::create($common + [
                'kind' => 'checkin',
                'data' => [
                    'startedAt' => $c['startedAt'] ?? null,
                    'lastFound' => $c['lastFound'] ?? null,
                    'lastSent' => $c['lastSent'] ?? null,
                    'newestLog' => $c['newestLog'] ?? null,
                    'failedRounds' => (int) ($c['failedRounds'] ?? 0),
                    // Null from an app without Midnight on: it has no WoW logs to find.
                    'logsFolder' => isset($c['games']) && ! in_array('wow', $c['games'], true) ? null : (bool) ($c['logsFolder'] ?? false),
                    'games' => isset($c['games']) ? array_values(array_unique($c['games'])) : null,
                ],
            ]);
            $stored++;
        }

        return response()->json(['status' => 'stored', 'stored' => $stored]);
    }
}
