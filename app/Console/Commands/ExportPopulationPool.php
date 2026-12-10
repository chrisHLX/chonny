<?php

namespace App\Console\Commands;

use App\Http\Services\RoundAnalysisService;
use App\Models\ArenaRound;
use App\Support\PopulationGame;
use Illuminate\Console\Command;

/**
 * The website's pool (2026-10-10): every round players have uploaded, in the population's shape,
 * for wow:population on the developer's PC to build the norms from the archive and the uploads
 * together. Every stored round feeds it by default (Chriso, 2026-10-10).
 *
 *   php -d memory_limit=1G artisan wow:pool-export      # on the server
 *   -> storage/app/pool-export.jsonl.gz, one game per line
 *
 * Then, on the PC: fetch the file and `wow:population --aggregate --pool=FILE`, commit norms.json,
 * deploy (match-review.md, "The website's pool").
 *
 * Only what the aggregate needs leaves the server: players under the population's salted hash, no
 * names, no raw log (the server keeps none). A match uploaded by two players is one game: the first
 * upload of it is kept. Rounds measured at an older version are left out until their owner's app
 * sends them again, which it does when the version goes up.
 */
class ExportPopulationPool extends Command
{
    protected $signature = 'wow:pool-export
        {--out= : Where to write (default storage/app/pool-export.jsonl.gz)}
        {--fresh : Decode every round again, ignoring the per-round cache}';

    protected $description = "Write every uploaded round in the population's shape, for wow:population --pool";

    /**
     * Each round's line, kept between runs (2026-12-10). The export decoded all ~4,200 payloads
     * (~180 KB each) on every run, though a run follows an upload of a few rounds: 28s of the norms
     * rebuild's ~40s, and RefreshPopulationNorms timed out again whenever a page build shared the
     * vCPU (eight times on 7-9 Dec). A round is decoded again only when its `updated_at` moves
     * (every payload write goes through Eloquent, which sets it) or when the key below changes.
     */
    public static function cacheDir(): string
    {
        // Tests keep their own: their round ids would otherwise overwrite, and prune, the real one.
        return storage_path(app()->runningUnitTests() ? 'framework/testing/pool-export-cache' : 'app/pool-export-cache');
    }

    /**
     * What a cached line depends on besides the round: the measure version it was checked against
     * and the code that writes it. A deploy that changes either makes every line stale on its own.
     */
    private static function cacheKey(): string
    {
        return RoundAnalysisService::VERSION.'-'.substr(md5_file((new \ReflectionClass(PopulationGame::class))->getFileName()).md5_file(__FILE__), 0, 16);
    }

    public function handle(): int
    {
        $out = $this->option('out') ?: storage_path('app/pool-export.jsonl.gz');
        $dir = self::cacheDir();
        if (! is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        $key = self::cacheKey();

        // Players who opted out on Your games (users.pool_opt_out_at) are left out entirely.
        $optedOut = \App\Models\User::whereNotNull('pool_opt_out_at')->pluck('id')->all();

        // Every round, without its payload: the raw `updated_at` string is the cache's stamp.
        $rounds = ArenaRound::query()->toBase()->select(['id', 'match_id', 'updated_at'])
            ->whereNotIn('user_id', $optedOut)->orderBy('id')->get();

        // id => [match id, line or '' for a round measured at an older version]
        $lines = [];
        $stale = [];
        foreach ($rounds as $r) {
            $hit = $this->option('fresh') ? null : $this->readCached($dir, $r->id, $key, (string) $r->updated_at);
            if ($hit !== null) {
                $lines[$r->id] = $hit;
            } else {
                $stale[] = $r->id;
            }
        }

        // The payload is read once per round: each `$r->payload[...] ?? x` decodes the whole JSON
        // twice (__isset, then __get), so the two reads this used to make cost four decodes of
        // ~180 KB a round. That took the export from 14s to 42s on 3,164 rounds (2026-11-26).
        foreach (array_chunk($stale, 25) as $ids) {
            foreach (ArenaRound::query()->select(['id', 'match_id', 'updated_at', 'payload'])->whereIn('id', $ids)->get() as $r) {
                $p = $r->payload ?: [];
                $a = $p['analysis'] ?? null;
                $meta = $p['metadata'] ?? null;
                $line = is_array($a) && is_array($meta) && ($a['version'] ?? 0) === RoundAnalysisService::VERSION
                    ? json_encode(PopulationGame::compact($r->match_id, $a, $meta))
                    : '';
                $lines[$r->id] = [$r->match_id, $line];
                // Stamped with the updated_at this read saw, so a write since is caught next run.
                $this->writeCached($dir, $r->id, $key, (string) $r->getRawOriginal('updated_at'), $r->match_id, $line);
            }
        }

        // A match uploaded by two players is one game: the first upload of it (lowest id) is kept.
        $tmp = $out.'.tmp';
        $gz = gzopen($tmp, 'wb6');
        $seen = [];
        $written = 0;
        $older = 0;
        foreach ($rounds as $r) {
            [$match, $line] = $lines[$r->id] ?? [$r->match_id, ''];
            if ($line === '') {
                $older++;

                continue;
            }
            if (isset($seen[$match])) {
                continue;
            }
            $seen[$match] = true;
            gzwrite($gz, $line."\n");
            $written++;
        }
        gzclose($gz);
        rename($tmp, $out);

        // Rounds deleted, or whose owner opted out, leave the cache too.
        $keep = array_flip(array_map(fn ($r) => $r->id.'.txt', $rounds->all()));
        foreach (scandir($dir) ?: [] as $f) {
            if (str_ends_with($f, '.txt') && ! isset($keep[$f])) {
                @unlink("{$dir}/{$f}");
            }
        }

        $this->info("{$written} game(s) written to {$out}; {$older} round(s) measured at an older version left out; "
            .count($stale).' round(s) read, '.(count($rounds) - count($stale)).' from the cache.');

        return self::SUCCESS;
    }

    /**
     * A cached round: a header line `{key}\t{updated_at}\t{match id}`, then the game's line (empty
     * for a round left out). Null when missing or stale.
     *
     * @return array{0: string, 1: string}|null
     */
    private function readCached(string $dir, int $id, string $key, string $stamp): ?array
    {
        $raw = @file_get_contents("{$dir}/{$id}.txt");
        if ($raw === false) {
            return null;
        }
        $nl = strpos($raw, "\n");
        $head = explode("\t", $nl === false ? $raw : substr($raw, 0, $nl));
        if (count($head) !== 3 || $head[0] !== $key || $head[1] !== $stamp) {
            return null;
        }

        return [$head[2], $nl === false ? '' : substr($raw, $nl + 1)];
    }

    /** Written whole, then moved into place, so a run that dies midway leaves no half line. */
    private function writeCached(string $dir, int $id, string $key, string $stamp, string $match, string $line): void
    {
        $path = "{$dir}/{$id}.txt";
        file_put_contents($path.'.tmp', "{$key}\t{$stamp}\t{$match}\n{$line}");
        rename($path.'.tmp', $path);
    }
}
