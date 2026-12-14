<?php

namespace App\Http\Services;

use App\Models\ForeverScan;
use App\Support\ForeverRecipes;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * What each WoW Forever craft earns on one auction house right now, from its shared scans
 * (/wow/forever/crafts, 2026-11-26; Chriso: "the website could display the most profitable crafts for
 * the week").
 *
 * The sum is the addon's own (ui.lua profitsFor): what the product sells for, less the auction
 * house's 5% cut, times how many one craft makes, minus what the materials cost to buy. A material a
 * vendor sells is priced at the vendor's price when that's lower. A material you could make yourself
 * is still priced at what it costs to buy: the site doesn't know your professions.
 *
 * Every price is the item's newest reading in the week, the product's and the materials' alike
 * (2026-12-14, Chriso: "the number you see is what you think the margin is if you made and sold it
 * right now"; until then it was the week's median). The week's median is still worked out, as the
 * product's usual price, which the page shows beside the price now when they're 10% or more apart,
 * and how many of the week's readings an item was in still sorts steady markets from odd listings.
 *
 * The week is the 7 days up to the market's newest scan, not up to today, so a market nobody has
 * scanned lately still shows its last week, with its dates. Cached until the market's next scan.
 */
class ForeverCraftsService
{
    public const WINDOW_DAYS = 7;

    /** The auction house keeps this share of every sale. */
    public const AH_CUT = 0.05;

    /**
     * Every market with a scan, most scanned first: [key, region, faction, scans, newest]. A market is
     * "REGION/Faction" (ForeverMarketService::market).
     *
     * @return list<array{key: string, region: string, faction: string, scans: int, newest: Carbon}>
     */
    public function markets(): array
    {
        return ForeverScan::query()
            ->selectRaw('market, COUNT(*) as scans, MAX(scanned_at) as newest')
            ->groupBy('market')
            ->orderByDesc('scans')
            ->get()
            ->map(function ($row) {
                [$region, $faction] = array_pad(explode('/', $row->market, 2), 2, '');

                return [
                    'key' => $row->market, 'region' => $region, 'faction' => $faction,
                    'scans' => (int) $row->scans, 'newest' => Carbon::parse($row->newest),
                ];
            })
            ->all();
    }

    /**
     * One market's crafts, most profit a craft first.
     *
     * @return array{market: string, from: ?Carbon, to: ?Carbon, scans: int, players: int, hours: int,
     *               crafts: list<array>, unpriced: int}
     */
    public function forMarket(string $market): array
    {
        $lastScan = (int) ForeverScan::where('market', $market)->max('id');
        // v2 (2026-12-14): prices now, with usual and lastSeen; a cached v1 result has neither
        $key = "forever-crafts:v2:{$market}:{$lastScan}:".ForeverRecipes::version();

        return Cache::remember($key, now()->addDays(2), fn () => $this->build($market));
    }

    private function build(string $market): array
    {
        $newest = DB::table('forever_prices')->where('market', $market)->max('scanned_at');
        if ($newest === null) {
            return ['market' => $market, 'from' => null, 'to' => null, 'scans' => 0, 'players' => 0, 'hours' => 0, 'crafts' => [], 'unpriced' => 0];
        }
        $to = Carbon::parse($newest);
        $from = $to->copy()->subDays(self::WINDOW_DAYS);

        // Only the items some recipe makes or uses.
        $recipes = ForeverRecipes::recipes();
        $wanted = [];
        foreach ($recipes as $r) {
            $wanted[$r['out']] = true;
            foreach ($r['reagents'] as [$item]) {
                $wanted[$item] = true;
            }
        }

        // Every reading in the week, and each item's newest: oldest first, so the last one seen wins.
        $prices = $now = [];
        $since = $from->copy()->startOfHour();
        foreach (array_chunk(array_keys($wanted), 1000) as $ids) {
            foreach (DB::table('forever_prices')->where('market', $market)->where('hour', '>=', $since)->whereIn('item_id', $ids)
                ->orderBy('hour')->select(['item_id', 'hour', 'min_unit', 'quantity'])->cursor() as $row) {
                $prices[$row->item_id][] = (int) $row->min_unit;
                $now[$row->item_id] = ['price' => (int) $row->min_unit, 'listed' => (int) $row->quantity, 'hour' => $row->hour];
            }
        }
        $newestHour = DB::table('forever_prices')->where('market', $market)->max('hour');
        $hours = DB::table('forever_prices')->where('market', $market)->where('hour', '>=', $since)->distinct()->count('hour');

        $scans = ForeverScan::where('market', $market)->whereBetween('scanned_at', [$from, $to]);
        $players = (clone $scans)->distinct()->count('user_id');

        $crafts = [];
        $unpriced = 0;
        foreach ($recipes as $r) {
            if (! isset($prices[$r['out']])) {
                continue; // nothing listed to sell it against: bind on pickup, or not on this house
            }
            $cost = 0;
            $mats = [];
            foreach ($r['reagents'] as [$item, $count]) {
                $ah = $now[$item]['price'] ?? null;
                $vendor = ForeverRecipes::vendorPrice($item);
                $unit = $vendor !== null && ($ah === null || $vendor <= $ah) ? $vendor : $ah;
                if ($unit === null) {
                    $cost = null;
                    break;
                }
                $cost += $unit * $count;
                $mats[] = [
                    'name' => ForeverRecipes::name($item) ?? "Item {$item}", 'count' => $count, 'unit' => (int) round($unit),
                    'vendor' => $unit === $vendor,
                ];
            }
            if ($cost === null) {
                $unpriced++;

                continue;
            }
            $product = $now[$r['out']];
            $sells = $product['price'];
            $earns = $sells * (1 - self::AH_CUT) * $r['yield'];
            $profit = (int) round($earns - $cost);
            $name = ForeverRecipes::name($r['out']) ?? $r['name'];
            $crafts[] = [
                'name' => $name,
                // the recipe's own name when it isn't the product's: "Transmute: Arcanite" makes Arcanite Bar
                'recipe' => $r['name'] !== $name ? $r['name'] : null,
                'cooldown' => $r['cooldown'],
                'cooldownGroup' => $r['cooldownGroup'],
                'profession' => ForeverRecipes::PROFESSIONS[$r['profession']] ?? 'Other',
                'skill' => $r['skill'],
                'trainer' => $r['recipeItem'] === 0,
                'yield' => $r['yield'],
                'cost' => (int) round($cost),
                'sells' => $sells,
                // the week's median, for "usually": what it tends to sell for, if you'd rather hold
                'usual' => (int) round(self::median($prices[$r['out']])),
                'earns' => (int) round($earns),
                'profit' => $profit,
                'margin' => $cost > 0 ? $profit / $cost : null,
                'listed' => $product['listed'],
                // when the product wasn't in the market's newest scan, the reading the price is from
                'lastSeen' => $product['hour'] < $newestHour ? Carbon::parse($product['hour']) : null,
                'seen' => count($prices[$r['out']]),
                'mats' => $mats,
            ];
        }
        usort($crafts, fn ($a, $b) => [$b['profit'], $a['name']] <=> [$a['profit'], $b['name']]);

        return [
            'market' => $market, 'from' => $from, 'to' => $to, 'scans' => $scans->count(), 'players' => $players,
            'hours' => $hours, 'crafts' => $crafts, 'unpriced' => $unpriced,
        ];
    }

    /** The middle value; for an even count, the mean of the middle two. ForeverMarketService uses it too. */
    public static function median(array $values): float
    {
        sort($values);
        $n = count($values);
        $mid = intdiv($n, 2);

        return $n % 2 ? (float) $values[$mid] : ($values[$mid - 1] + $values[$mid]) / 2;
    }
}
