<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

/**
 * Each arena's floor, rebuilt from where players have stood (2026-12-16): data/arena-layouts/{zone}.json.
 *
 * The log places every unit on every line with an advanced block (docs/combat-log-ingest.md, "Position
 * and facing") but says nothing of walls or pillars. Over enough games the floor is wherever anyone has
 * stood, and the pillars are the holes nobody ever stood in: at half a yard a cell they come out sharp
 * (checked by eye on Maldraxxus Coliseum, Tol'viron and the rest, 40+ games each). The game card's Map
 * tab draws the floor under each round's movement; the same grid is what line of sight would be read
 * against.
 *
 * A build-time artifact from the raw archive (rule 14). An arena with fewer than --min games is left
 * out: its floor would be patchy.
 */
class BuildArenaLayouts extends Command
{
    protected $signature = 'wow:arena-layouts {--min=30 : Games an arena needs before its layout is written} {--cell=0.5 : Cell size in yards}';

    protected $description = 'Rebuild each arena\'s floor from logged positions into data/arena-layouts';

    /**
     * Arena names by the instance id in ARENA_MATCH_START (metadata startInfo.zoneId), as the logs' own
     * ZONE_CHANGE lines name them (E:\MindCollector\wow-logs, read 2026-12-16).
     */
    public const NAMES = [
        '572' => 'Ruins of Lordaeron', '617' => 'Dalaran Arena', '980' => "Tol'viron Arena", '1134' => "The Tiger's Peak",
        '1504' => 'Black Rook Hold Arena', '1505' => 'Nagrand Arena', '1552' => "Ashamane's Fall", '1825' => 'Hook Point',
        '1911' => 'Mugambala', '2167' => 'The Robodrome', '2373' => 'Empyrean Domain', '2509' => 'Maldraxxus Coliseum',
        '2547' => 'Enigma Crucible', '2563' => 'Nokhudon Proving Grounds', '2759' => 'Cage of Carnage',
    ];

    /** A cell counts as floor once this many samples have stood in it. */
    private const MIN_SAMPLES = 3;

    public function handle(): int
    {
        $archive = config('arena_logs.archive_path');
        $cell = (float) $this->option('cell');
        $byZone = [];
        foreach (glob($archive.'/metadata/*.json') ?: [] as $meta) {
            $m = json_decode((string) file_get_contents($meta), true);
            $zone = (string) ($m['startInfo']['zoneId'] ?? '');
            $raw = $archive.'/raw/'.basename($meta, '.json').'.log.gz';
            if ($zone !== '' && is_file($raw)) {
                $byZone[$zone][] = $raw;
            }
        }
        $dir = base_path('data/arena-layouts');
        if (! is_dir($dir)) {
            mkdir($dir, 0775, true);
        }

        foreach ($byZone as $zone => $files) {
            if (count($files) < (int) $this->option('min')) {
                $this->line("  {$zone}: ".count($files).' games, too few; left out.');

                continue;
            }
            $counts = [];
            foreach ($files as $file) {
                $this->readGame($file, $cell, $counts);
            }
            $layout = $this->layout($zone, $counts, $cell, count($files));
            file_put_contents("{$dir}/{$zone}.json", json_encode($layout, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n");
            $this->line(sprintf('  %s %s: %d games, %dx%d cells.', $zone, $layout['name'] ?? '?', count($files), $layout['nx'], $layout['ny']));
        }

        return self::SUCCESS;
    }

    private function readGame(string $file, float $cell, array &$counts): void
    {
        $gz = gzopen($file, 'rb');
        while (($line = gzgets($gz)) !== false) {
            $sep = strpos($line, '  ');
            if ($sep === false || ! str_contains($line, 'Player-')) {
                continue;
            }
            $body = substr($line, $sep + 2);
            $swing = str_starts_with($body, 'SWING');
            if (! $swing && ! str_starts_with($body, 'SPELL') && ! str_starts_with($body, 'RANGE')) {
                continue;
            }
            $f = str_getcsv($body, ',', '"', '\\');
            $start = $swing ? 9 : 12;
            if (! isset($f[$start + 15]) || ! str_starts_with($f[$start], 'Player-') || ! is_numeric($f[$start + 14]) || ! is_numeric($f[$start + 15])) {
                continue;
            }
            $x = (float) $f[$start + 14];
            $y = (float) $f[$start + 15];
            if ($x == 0.0 && $y == 0.0) {
                continue;
            }
            $key = (int) round($x / $cell).','.(int) round($y / $cell);
            $counts[$key] = ($counts[$key] ?? 0) + 1;
        }
        gzclose($gz);
    }

    /**
     * The floor as a grid: rows run along x (north at row 0), columns along y (west at column 0), so it
     * draws north up as the in-game map does. Each row is run lengths, alternating empty and floor,
     * starting with empty.
     */
    private function layout(string $zone, array $counts, float $cell, int $games): array
    {
        $floor = [];
        foreach ($counts as $key => $n) {
            if ($n >= self::MIN_SAMPLES) {
                $floor[$key] = true;
            }
        }
        $xs = $ys = [];
        foreach (array_keys($floor) as $key) {
            [$cx, $cy] = array_map('intval', explode(',', $key));
            $xs[] = $cx;
            $ys[] = $cy;
        }
        // Trim the strays: a charge or a blink into a wall leaves cells far from the floor.
        sort($xs);
        sort($ys);
        $q = fn (array $v, float $p) => $v[(int) floor($p * (count($v) - 1))];
        [$xLo, $xHi, $yLo, $yHi] = [$q($xs, 0.0005) - 4, $q($xs, 0.9995) + 4, $q($ys, 0.0005) - 4, $q($ys, 0.9995) + 4];

        // A single empty cell with floor on three sides or more is a gap in the samples, not a wall.
        $isFloor = fn (int $cx, int $cy) => isset($floor["{$cx},{$cy}"]);
        $rows = [];
        for ($cx = $xHi; $cx >= $xLo; $cx--) {
            $runs = [];
            $state = false;
            $run = 0;
            for ($cy = $yHi; $cy >= $yLo; $cy--) {
                $on = $isFloor($cx, $cy) || ($isFloor($cx + 1, $cy) + $isFloor($cx - 1, $cy) + $isFloor($cx, $cy + 1) + $isFloor($cx, $cy - 1) >= 3);
                if ($on === $state) {
                    $run++;
                } else {
                    $runs[] = $run;
                    $state = $on;
                    $run = 1;
                }
            }
            $runs[] = $run;
            $rows[] = implode(',', $runs);
        }

        return [
            'zone' => $zone,
            'name' => self::NAMES[$zone] ?? null,
            'games' => $games,
            'cell' => $cell,
            // World coordinates of row 0, column 0 (its north-west corner cell), and the grid's size.
            'xMax' => round($xHi * $cell, 2),
            'yMax' => round($yHi * $cell, 2),
            'nx' => $xHi - $xLo + 1,
            'ny' => $yHi - $yLo + 1,
            'rows' => $rows,
        ];
    }
}
