<?php

namespace App\Console\Commands;

use App\Http\Services\ContextLibrary;
use App\Http\Services\ForeverCraftsService;
use App\Http\Services\ForeverMarketService;
use App\Models\ForeverScan;
use App\Support\ForeverRecipes;
use Illuminate\Console\Command;

/**
 * Did a Blizzard change move Forever prices? (docs/context.md, 2026-12-16). Reads only.
 *
 * For one day, the items that day's Forever facts name (a recipe's reagents, an item) are set against
 * the other reagents of the same professions that nothing named. Each item's usual price and listings
 * over the days before and after are compared (the day itself is left out). If the named items moved
 * and the others didn't, the change is the likelier cause; if both moved, something else moved them
 * too. A comparison, not a verdict: other things happen the same week (docs/context.md, "How we show it").
 *
 *   php artisan forever:event-prices 2026-12-11                 # the recipe change: named herbs vs other herbs
 *   php artisan forever:event-prices 2026-12-03 --days=4        # the raids opening: every Alchemy reagent
 *   php artisan forever:event-prices 2026-12-11 --market="eu-..." --profession=171,333
 */
class ForeverEventPrices extends Command
{
    protected $signature = 'forever:event-prices
        {date : The day of the change, yyyy-mm-dd}
        {--days=5 : Days on each side}
        {--market= : The market (region-faction); the one with the most scans by default}
        {--profession=171 : The professions whose reagents are compared (171 Alchemy)}';

    protected $description = 'Prices of the items a Blizzard change named, before and after, against those it did not';

    public function handle(ContextLibrary $context, ForeverMarketService $market): int
    {
        $day = (int) str_replace('-', '', (string) $this->argument('date'));
        $days = max(1, (int) $this->option('days'));
        $marketKey = $this->option('market') ?: (string) ForeverScan::selectRaw('market, count(*) as n')->groupBy('market')->orderByDesc('n')->value('market');
        if ($marketKey === '') {
            $this->error('No scans yet.');

            return self::FAILURE;
        }

        // The reagents of the chosen professions, by name.
        $professions = array_map('intval', explode(',', (string) $this->option('profession')));
        $reagents = [];
        foreach (ForeverRecipes::recipes() as $r) {
            if (in_array((int) $r['profession'], $professions, true)) {
                foreach ($r['reagents'] as [$item]) {
                    if ($name = ForeverRecipes::name((int) $item)) {
                        $reagents[(int) $item] = $name;
                    }
                }
            }
        }

        // What Blizzard said that day, and the reagents it named.
        $said = array_values(array_filter($context->foreverEvents(), fn ($e) => $e['d'] === $day));
        $key = fn (string $s) => mb_strtolower(str_replace(['’', '‘'], "'", trim($s)));
        $named = [];
        foreach ($said as $e) {
            foreach ($e['names'] as $n) {
                $named[$key($n)] = true;
            }
        }
        $this->info(count($said)." Forever changes dated {$this->argument('date')} in the context library; market {$marketKey}.");
        foreach (array_slice($said, 0, 6) as $e) {
            $this->line('  - '.$e['text']);
        }
        if (count($said) > 6) {
            $this->line('  and '.(count($said) - 6).' more');
        }

        $history = $market->history($marketKey, array_keys($reagents))['items'];
        $rows = [];
        foreach ($reagents as $id => $name) {
            $before = $after = ['usual' => [], 'listed' => []];
            foreach ((array) ($history[$id] ?? []) as [$d, $low, $usual, $listed]) {
                $offset = $this->daysBetween($day, $d);
                if ($offset >= -$days && $offset <= -1) {
                    $before['usual'][] = $usual;
                    $before['listed'][] = $listed;
                } elseif ($offset >= 1 && $offset <= $days) {
                    $after['usual'][] = $usual;
                    $after['listed'][] = $listed;
                }
            }
            if ($before['usual'] === [] || $after['usual'] === []) {
                continue;
            }
            $b = ForeverCraftsService::median($before['usual']);
            $a = ForeverCraftsService::median($after['usual']);
            $bl = ForeverCraftsService::median($before['listed']);
            $al = ForeverCraftsService::median($after['listed']);
            $rows[] = [
                'group' => isset($named[$key($name)]) ? 'named' : 'not named',
                'name' => $name, 'before' => $b, 'after' => $a, 'price' => $b > 0 ? ($a - $b) / $b * 100 : null,
                'listedBefore' => $bl, 'listedAfter' => $al, 'listed' => $bl > 0 ? ($al - $bl) / $bl * 100 : null,
                'days' => count($before['usual']).'+'.count($after['usual']),
            ];
        }
        if ($rows === []) {
            $this->warn("No reagent has prices on both sides of {$this->argument('date')} within {$days} days.");

            return self::SUCCESS;
        }

        usort($rows, fn ($x, $y) => [$x['group'], $x['price']] <=> [$y['group'], $y['price']]);
        $pct = fn (?float $v) => $v === null ? '-' : sprintf('%+.0f%%', $v);
        $gold = fn (float $c) => number_format($c / 10000, 2).'g';
        $this->table(['Group', 'Item', 'Usual before', 'After', 'Price', 'Listed before', 'After', 'Listed', 'Days'], array_map(fn ($r) => [
            $r['group'], $r['name'], $gold($r['before']), $gold($r['after']), $pct($r['price']),
            (int) $r['listedBefore'], (int) $r['listedAfter'], $pct($r['listed']), $r['days'],
        ], $rows));

        foreach (['named', 'not named'] as $group) {
            $g = array_values(array_filter($rows, fn ($r) => $r['group'] === $group && $r['price'] !== null));
            if ($g !== []) {
                $listed = array_values(array_filter(array_column($g, 'listed'), fn ($v) => $v !== null));
                $this->line(sprintf('%-10s %2d items: median price %s, median listings %s', $group, count($g),
                    $pct(ForeverCraftsService::median(array_column($g, 'price'))), $listed ? $pct(ForeverCraftsService::median($listed)) : '-'));
            }
        }
        $this->line("Usual = the day's median price; each side is the median of its days ({$days} days each side, the day itself left out).");

        return self::SUCCESS;
    }

    /** Whole days from one yyyymmdd to another. */
    private function daysBetween(int $from, int $to): int
    {
        $d = fn (int $x) => \DateTimeImmutable::createFromFormat('!Ymd', (string) $x);

        return (int) $d($from)->diff($d($to))->format('%r%a');
    }
}
