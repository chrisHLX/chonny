<?php

namespace App\Console\Commands;

use App\Models\ArenaRound;
use App\Support\ActiveTime;
use App\Support\RoundSlim;
use Illuminate\Console\Command;

/**
 * Reads every stored round's busy and idle time the ActiveTime way (2026-12-16), in place.
 *
 * A one-off for rounds measured before then. It works from each payload's own timeline, so it needs
 * no raw log and no measure version bump (a bump makes every desktop app re-send all its kept logs,
 * the load that kept timing out jobs on the one vCPU). Each round is read once and saved through
 * Eloquent, so `updated_at` moves and the pool export's cache and the round's slim copy notice it;
 * the slim copy is cut again straight away, so the next page build stays on its fast path.
 *
 * Rounds already read this way (`analysis.activeTime`) are skipped, so it can be stopped and run again.
 * After it: rebuild the norms (wow:population-refresh on the server, wow:population --fresh here).
 */
class CorrectActiveTime extends Command
{
    protected $signature = 'wow:correct-active-time
        {--user= : Only this user\'s rounds (id)}
        {--dry-run : Read and report, write nothing}
        {--limit=0 : Stop after this many rounds (0 = all)}';

    protected $description = 'Re-read stored rounds\' busy and idle time from their own timelines (no re-measure)';

    public function handle(): int
    {
        $dry = (bool) $this->option('dry-run');
        $limit = (int) $this->option('limit');
        $query = ArenaRound::query()->select(['id', 'user_id', 'bracket']);
        if ($this->option('user')) {
            $query->where('user_id', (int) $this->option('user'));
        }
        $total = (clone $query)->count();
        $this->info(($dry ? '[dry run] ' : '')."{$total} rounds to look at.");

        $done = $skipped = $noTimeline = 0;
        $before = $after = ['idle' => 0.0, 'alive' => 0.0];
        $started = microtime(true);
        $query->chunkById(25, function ($rounds) use ($dry, $limit, &$done, &$skipped, &$noTimeline, &$before, &$after) {
            foreach ($rounds as $stub) {
                if ($limit && $done >= $limit) {
                    return false;
                }
                $r = ArenaRound::find($stub->id);
                $p = $r->payload ?: [];
                $a = $p['analysis'] ?? null;
                if (! is_array($a) || isset($a[ActiveTime::MARK])) {
                    $skipped++;

                    continue;
                }
                if (! isset($a['timeline']['casts'])) {
                    $noTimeline++;

                    continue;
                }
                $fixed = ActiveTime::correct($a, $r->bracket);
                foreach ($a['breakdown'] ?? [] as $g => $b) {
                    $before['idle'] += (float) ($b['idle'] ?? 0);
                    $before['alive'] += (float) ($b['alive'] ?? 0);
                    $after['idle'] += (float) ($fixed['breakdown'][$g]['idle'] ?? 0);
                    $after['alive'] += (float) ($fixed['breakdown'][$g]['alive'] ?? 0);
                }
                $done++;
                if ($dry) {
                    continue;
                }
                $p['analysis'] = $fixed;
                $r->payload = $p;
                $r->save();
                RoundSlim::many(ArenaRound::whereKey($r->id)->select(RoundSlim::COLUMNS)->get());
            }
            if ($done % 500 < 25) {
                $this->line("  {$done} read…");
            }
        });

        $this->info(sprintf('%s%d rounds read, %d already done, %d without a timeline (left as they were), %.0fs.',
            $dry ? '[dry run] ' : '', $done, $skipped, $noTimeline, microtime(true) - $started));
        if ($before['alive'] > 0 && $after['alive'] > 0) {
            $this->info(sprintf('Idle share across them: %.1f%% before, %.1f%% after; time in rounds %.0f%% of before.',
                100 * $before['idle'] / $before['alive'], 100 * $after['idle'] / $after['alive'], 100 * $after['alive'] / $before['alive']));
        }

        return self::SUCCESS;
    }
}
