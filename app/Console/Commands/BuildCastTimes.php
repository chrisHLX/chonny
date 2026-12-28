<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

/**
 * How long each spell keeps its caster busy, measured from the raw archive (rule 14: a build-time
 * input baked into a committed artifact): data/cast-times.json.
 *
 *  - cast: the mean seconds from SPELL_CAST_START to that cast's SPELL_CAST_SUCCESS, so it carries
 *    the haste players actually had and how often a proc made it instant (a mean, not a median:
 *    most Radiances and Regrowths are instant, and the median of 0 hid the hard casts).
 *  - channel: for a spell SimC marks "Is Channelled", the mean seconds from its SPELL_CAST_SUCCESS
 *    (a channel writes no start) to its last tick within 10s, ended early only by a hard cast's
 *    start or another channel.
 *
 * App\Support\ActiveTime reads it to tell a caster's busy time from time pressing nothing: before it,
 * every cast was timed at its end, so a Disc Priest's Penance channel and a Mind Blast's cast counted
 * as idle (a Disc Priest read 26% idle on 2026-12-16 where the log said 14%, the same as the other
 * healer in the lobby). Rebuild after a patch that changes cast times or channels.
 */
class BuildCastTimes extends Command
{
    protected $signature = 'wow:cast-times {--min=20 : Samples a spell needs before it is written}';

    protected $description = 'Measure each spell\'s cast and channel time from the raw archive into data/cast-times.json';

    public function handle(): int
    {
        $archive = config('arena_logs.archive_path');
        $files = glob($archive.'/raw/*.log.gz') ?: [];
        if (! $files) {
            $this->error("No raw logs under {$archive}/raw (ARENA_LOG_ARCHIVE_PATH).");

            return self::FAILURE;
        }
        $channelled = $this->channelledNames();
        $this->info(count($channelled).' channelled spells in the SimC dumps; reading '.count($files).' archived games.');

        $casts = [];
        $channels = [];
        $bar = $this->output->createProgressBar(count($files));
        foreach ($files as $file) {
            $this->readGame($file, $channelled, $casts, $channels);
            $bar->advance();
        }
        $bar->finish();
        $this->newLine();

        $min = (int) $this->option('min');
        $out = [];
        foreach ($casts as $name => $list) {
            if (count($list) >= $min) {
                $out[$name]['cast'] = round(array_sum($list) / count($list), 2);
                $out[$name]['castN'] = count($list);
            }
        }
        foreach ($channels as $name => $list) {
            if (count($list) >= $min) {
                $out[$name]['channel'] = round(array_sum($list) / count($list), 2);
                $out[$name]['channelN'] = count($list);
            }
        }
        ksort($out);

        $path = base_path('data/cast-times.json');
        file_put_contents($path, json_encode([
            'about' => 'Seconds each spell keeps its caster busy, means from the raw archive (wow:cast-times). Read by App\\Support\\ActiveTime.',
            'games' => count($files),
            'spells' => $out,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n");
        $this->info(sprintf('%d spells with a cast time, %d with a channel, written to data/cast-times.json.',
            count(array_filter($out, fn ($s) => isset($s['cast']))), count(array_filter($out, fn ($s) => isset($s['channel'])))));

        return self::SUCCESS;
    }

    /** Names of every spell a SimC dump marks "Is Channelled". */
    private function channelledNames(): array
    {
        $names = [];
        foreach (glob(base_path('data/spelldata/filtered/*/*.txt')) ?: [] as $file) {
            $name = null;
            foreach (file($file, FILE_IGNORE_NEW_LINES) as $line) {
                if (preg_match('/^Name\s+: (.+?) \(id=\d+\)/', $line, $m)) {
                    $name = $m[1];
                } elseif ($name !== null && str_starts_with($line, 'Attributes') && str_contains($line, 'Is Channelled (34)')) {
                    $names[$name] = true;
                }
            }
        }

        return $names;
    }

    private function readGame(string $file, array $channelled, array &$casts, array &$channels): void
    {
        $gz = gzopen($file, 'rb');
        if (! $gz) {
            return;
        }
        $start = [];   // caster => [spell, t]
        $open = [];    // caster => [spell, t success, t last tick]
        $close = function (string $who) use (&$open, &$channels) {
            if (isset($open[$who]) && $open[$who][2] > $open[$who][1]) {
                $channels[$open[$who][0]][] = $open[$who][2] - $open[$who][1];
            }
            unset($open[$who]);
        };
        while (($line = gzgets($gz)) !== false) {
            $sep = strpos($line, '  ');
            if ($sep === false) {
                continue;
            }
            $body = substr($line, $sep + 2);
            $event = strstr($body, ',', true);
            if (! in_array($event, ['SPELL_CAST_START', 'SPELL_CAST_SUCCESS', 'SPELL_DAMAGE', 'SPELL_HEAL', 'SPELL_PERIODIC_DAMAGE', 'SPELL_PERIODIC_HEAL', 'SPELL_MISSED'], true)) {
                continue;
            }
            if (! str_contains(substr($body, 0, 40), 'Player-')) {
                continue;
            }
            $f = str_getcsv($body, ',', '"', '\\');
            $who = $f[1] ?? '';
            if (! str_starts_with($who, 'Player-') || ! isset($f[10])) {
                continue;
            }
            $t = $this->seconds(substr($line, 0, $sep));
            $spell = $f[10];
            if ($event === 'SPELL_CAST_START') {
                $close($who);
                $start[$who] = [$spell, $t];
            } elseif ($event === 'SPELL_CAST_SUCCESS') {
                if (isset($start[$who]) && $start[$who][0] === $spell && $t - $start[$who][1] <= 6) {
                    $casts[$spell][] = $t - $start[$who][1];
                }
                unset($start[$who]);
                // Only a new channel (or a hard cast's start, above) ends one: instants pressed off the
                // global, and spells the game casts for the player, do not.
                if (isset($channelled[$spell])) {
                    $close($who);
                    $open[$who] = [$spell, $t, $t];
                }
            } elseif (isset($open[$who]) && $open[$who][0] === $spell && $t - $open[$who][1] <= 10) {
                $open[$who][2] = $t;
            }
        }
        gzclose($gz);
        foreach (array_keys($open) as $who) {
            $close($who);
        }
    }

    /** Seconds since midnight from a log timestamp ("12/16/2026 10:19:57.44911" or "5/14 12:31:00.970"). */
    private function seconds(string $stamp): float
    {
        $time = substr($stamp, strrpos($stamp, ' ') + 1);
        [$h, $m, $s] = explode(':', $time);

        return (int) $h * 3600 + (int) $m * 60 + (float) $s;
    }
}
