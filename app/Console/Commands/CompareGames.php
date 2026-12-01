<?php

namespace App\Console\Commands;

use App\Tools\CompareTool;
use App\Tools\GameSet;
use Illuminate\Console\Command;
use InvalidArgumentException;

/**
 * Two players of one spec side by side, from the stored rounds you pick (CompareTool, docs/tools.md).
 *
 *   php -d memory_limit=2G artisan wow:compare Skylake Vampembrace --bracket=3v3
 *   php artisan wow:compare Skylake Vampembrace --bracket=3v3 --with=feral --list
 *   php artisan wow:compare Skylake Vampembrace --bracket=3v3 --exclude=812 --exclude=913
 *
 * The filters apply to both players. --list prints each one's rounds with their comps, so you can
 * see what a set holds and leave rounds out with --exclude.
 */
class CompareGames extends Command
{
    protected $signature = 'wow:compare
        {first : A character, Name or Name-Realm}
        {second : The other character}
        {--spec= : The spec both played (discipline, feral-druid, 256); the first character\'s most played if not given}
        {--bracket= : 3v3, 2v2 or shuffle}
        {--with= : Specs a teammate played, every one of them: feral or feral,frost-mage}
        {--against= : Specs an opponent played, every one of them}
        {--min-mmr= : Team MMR at least}
        {--max-mmr= : Team MMR at most}
        {--from= : Played on or after, YYYY-MM-DD}
        {--to= : Played on or before, YYYY-MM-DD}
        {--exclude=* : A round id to leave out (from --list); repeat for more}
        {--list : Print each player\'s rounds}
        {--json : The whole result as JSON}';

    protected $description = 'Compare two players of one spec on the stored rounds you pick';

    public function handle(CompareTool $tool): int
    {
        try {
            $base = new GameSet(
                character: (string) $this->argument('first'),
                specId: ($s = GameSet::parseSpecs($this->option('spec'))) ? $s[0] : null,
                bracket: GameSet::parseBracket($this->option('bracket')),
                with: GameSet::parseSpecs($this->option('with')),
                against: GameSet::parseSpecs($this->option('against')),
                minMmr: $this->option('min-mmr') ? (int) $this->option('min-mmr') : null,
                maxMmr: $this->option('max-mmr') ? (int) $this->option('max-mmr') : null,
                from: $this->option('from') ?: null,
                to: $this->option('to') ?: null,
                exclude: array_map('intval', $this->option('exclude')),
            );
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        // One spec for both: the one asked for, or the first character's most played under these filters.
        $spec = $base->specId ?? $base->rows()->countBy('spec_external_id')->sortDesc()->keys()->first();
        if (! $spec) {
            $this->error("No rounds found for {$base->character} with these filters.");

            return self::FAILURE;
        }
        $result = $tool->run($base->copy(specId: (int) $spec), $base->copy(character: (string) $this->argument('second'), specId: (int) $spec));

        if ($this->option('json')) {
            $this->line(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

            return self::SUCCESS;
        }
        $this->print($result);

        return self::SUCCESS;
    }

    private function print(array $r): void
    {
        [$a, $b] = $r['sides'];
        $line = fn (string $label, string $x, string $y) => $this->line(str_pad($label, 46).str_pad($x, 30).$y);
        $list = fn (array $items, string $fmt) => implode(', ', array_map(fn ($k, $v) => $fmt === 'pct' ? "$k ".round($v * 100).'%' : "$k $v", array_keys($items), $items));

        $this->newLine();
        $this->info("  {$r['tool']}: {$a['spec']}");
        $this->newLine();
        $line('', $a['character'], $b['character']);
        $line('Rounds (measured)', "{$a['rounds']} ({$a['measured']})", "{$b['rounds']} ({$b['measured']})");
        $line('Recorded by their own log', (string) $a['recordedByThem'], (string) $b['recordedByThem']);
        $line('Played', "{$a['from']} to {$a['to']}", "{$b['from']} to {$b['to']}");
        foreach ($r['measures'] as $m) {
            $line($m['label'], CompareTool::format($m['a'], $m['format']), CompareTool::format($m['b'], $m['format']));
        }

        foreach ([$a, $b] as $s) {
            $this->newLine();
            $this->line("  <fg=yellow>{$s['character']}</>");
            $this->line('    Brackets: '.$list($s['brackets'], 'n'));
            $this->line('    PvP talents: '.$list($s['pvpTalents'], 'pct'));
            $this->line('    Played with: '.$list($s['playedWith'], 'n'));
            $this->line('    Played against: '.$list($s['playedAgainst'], 'n'));
        }

        if ($r['cautions']) {
            $this->newLine();
            $this->line('  <fg=yellow>Before reading the differences</>');
            foreach ($r['cautions'] as $c) {
                $this->line("    - $c");
            }
        }

        $this->newLine();
        $this->line('  <fg=yellow>Presses a free minute</>');
        foreach (array_slice($r['presses'], 0, 24) as $p) {
            $line('    '.$p['spell'], CompareTool::format($p['a'], 'dec'), CompareTool::format($p['b'], 'dec'));
        }
        foreach ($r['merged'] as $spell) {
            $this->line("    $spell is counted under ".CompareTool::SAME_BUTTON[$spell].': the same button, upgraded.');
        }

        foreach (['healing' => 'Healing and absorbs by spell', 'damage' => 'Damage by spell'] as $k => $title) {
            $this->newLine();
            $this->line("  <fg=yellow>$title</>");
            foreach ([$a, $b] as $i => $s) {
                $this->line("    {$s['character']}: ".$list($r['shares'][$k][$i], 'pct'));
            }
        }

        $this->newLine();
        $this->line('  <fg=yellow>Defensives by spell</> (a round; pressed when needed; median health when pressed)');
        $this->line('    Counted, not judged: read them with the three questions in match-review.md before calling one wasted.');
        foreach ([$a, $b] as $i => $s) {
            $this->line("    {$s['character']}: ".implode(', ', array_map(
                fn ($d) => $d['spell'].' '.number_format($d['perRound'], 2).' ('.$d['needed'].'/'.$d['pressed'].', '.($d['health'] === null ? '?' : round($d['health']).'%').')',
                $r['defensives'][$i],
            )));
        }

        if ($this->option('list')) {
            foreach ([$a, $b] as $s) {
                $this->newLine();
                $this->line("  <fg=yellow>{$s['character']}'s rounds</> (round id, played, bracket, result, team MMR, with, against)");
                foreach ($s['roundList'] as $g) {
                    $this->line(sprintf('    %-7s %s  %-18s %-4s %-5s %s | %s', $g['round'], $g['played'], $g['bracket'],
                        $g['won'] === null ? '?' : ($g['won'] ? 'won' : 'lost'), $g['mmr'] ?? '-', $g['with'], $g['against']));
                }
            }
        }
        $this->newLine();
    }
}
