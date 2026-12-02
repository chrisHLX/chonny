<?php

namespace App\Support;

use App\Models\ArenaRound;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Whether V2 is on (config/v2.php), whose account it signs in as, and what its Players tab lists.
 * Releasing V2 means dropping the local-only check here, once the rest is ready (docs/tools.md).
 */
class V2
{
    /** A character needs this many stored rounds of a spec to be listed on Players. */
    public const MIN_ROUNDS = 3;

    public static function on(): bool
    {
        return (bool) config('v2.enabled') && app()->environment('local');
    }

    public static function user(): ?User
    {
        $id = config('v2.user') ?: ArenaRound::query()->selectRaw('user_id, count(*) n')->groupBy('user_id')->orderByDesc('n')->value('user_id');

        return $id ? User::find((int) $id) : null;
    }

    /**
     * Every character of every spec in the stored games, most rounds first.
     *
     * @return list<array{character: string, name: string, realm: string, specId: int, spec: string, class: string, rounds: int, best: ?int, last: string}>
     */
    public static function players(): array
    {
        $specs = \App\Tools\GameSet::specNames();
        $classes = \App\Tools\GameSet::specClasses();

        return DB::table('arena_round_players')
            ->selectRaw('name, realm, spec_external_id, count(distinct played_at) rounds, max(mmr) best, max(played_at) last')
            ->whereNotNull('spec_external_id')
            ->groupBy('name', 'realm', 'spec_external_id')
            ->havingRaw('count(distinct played_at) >= ?', [self::MIN_ROUNDS])
            ->orderByDesc('rounds')
            ->get()
            ->map(fn ($r) => [
                'character' => $r->name.'-'.$r->realm, 'name' => $r->name, 'realm' => $r->realm,
                'specId' => (int) $r->spec_external_id, 'spec' => $specs[$r->spec_external_id] ?? '', 'class' => $classes[$r->spec_external_id] ?? '',
                'rounds' => (int) $r->rounds, 'best' => $r->best ? (int) $r->best : null, 'last' => substr((string) $r->last, 0, 10),
            ])
            ->all();
    }

    /**
     * V2's Players tab: one row a person, from four lists the current site shows on four tabs. Your
     * characters (Improve's pages), your teammates (Teammates' pages), the strongest player of each
     * spec you met (Classes' pages) and everyone else with MIN_ROUNDS rounds of a spec (no page yet,
     * but they can be compared). A person is a name and realm, so a teammate who is also the best
     * of a spec is one row, opening the teammate page.
     *
     * @param  array  $index  the built index.json of Your Games (BuildCoachPages)
     * @return list<array> you first, then teammates by games together, then everyone by rounds
     */
    public static function people(array $index): array
    {
        $norm = fn (string $s) => preg_replace('/[^\p{L}\p{N}]/u', '', mb_strtolower($s));
        $colors = config('wow_classes.colors', []);
        $colorOf = fn (?string $class) => $colors[str_replace(' ', '', strtolower((string) $class))] ?? '#B3B3B3';
        $order = ['you' => 0, 'mate' => 1, 'met' => 2];
        $people = [];
        $person = function (string $name, string $realm, string $group) use (&$people, $norm, $order) {
            $key = $norm($name).'|'.$norm($realm);
            // The log writes realms without spaces ("EarthenRing"); shown as the game shows them.
            $people[$key] ??= ['key' => $key, 'name' => $name, 'realm' => preg_replace('/(?<=\p{Ll})(?=\p{Lu})/u', ' ', $realm), 'group' => $group, 'color' => null, 'file' => null,
                'lines' => [], 'specs' => [], 'rounds' => 0, 'best' => null, 'last' => null, 'together' => 0];
            if ($order[$group] < $order[$people[$key]['group']]) {
                $people[$key]['group'] = $group;
            }

            return $key;
        };

        foreach (self::players() as $p) {
            $k = $person($p['name'], $p['realm'], 'met');
            $people[$k]['specs'][] = ['id' => $p['specId'], 'name' => $p['spec'], 'rounds' => $p['rounds'], 'character' => $p['character']];
            $people[$k]['rounds'] += $p['rounds'];
            $people[$k]['best'] = max($people[$k]['best'] ?? 0, $p['best'] ?? 0) ?: null;
            $people[$k]['last'] = max($people[$k]['last'] ?? '', $p['last']);
            $people[$k]['color'] ??= $colorOf($p['class']);
        }

        $mine = [];
        foreach (collect($index['characters'] ?? [])->sortByDesc('games') as $full => $c) {
            [$name, $realm] = array_pad(explode('-', (string) $full), 2, '');
            $k = $person($name, $realm, 'you');
            $people[$k]['file'] = $c['file'] ?? null;
            $people[$k]['together'] = (int) $c['games'];
            $people[$k]['lines'][] = $c['spec'].', '.$c['games'].' games';
            $mine[$c['spec']] ??= $name.'-'.$realm;
        }

        foreach ($index['teammates'] ?? [] as $key => $m) {
            if ($key === 'all') {
                continue;
            }
            [, $realm, $name] = array_pad(explode('|', (string) $key), 3, '');
            $k = $person($m['name'] ?? $name, $realm, 'mate');
            if ($people[$k]['group'] === 'mate') {
                $people[$k]['file'] = $m['file'] ?? null;
            }
            $people[$k]['together'] = (int) $m['games'];
            $people[$k]['lines'][] = 'With you in '.$m['games'].' games, '.$m['won'].'-'.$m['lost'];
            $people[$k]['color'] ??= $m['color'] ?? null;
        }

        foreach ($index['classes'] ?? [] as $full => $c) {
            [$name, $realm] = array_pad(explode('-', (string) $full), 2, '');
            $k = $person($c['name'] ?? $name, $realm, 'met');
            $people[$k]['file'] ??= $c['file'] ?? null;
            $people[$k]['lines'][] = 'The best '.$c['spec'].' you met, '.$c['why'];
            $people[$k]['color'] ??= $c['color'] ?? null;
        }

        // Compare: each spec they played that you play too, against your character of it.
        $mineIds = [];
        foreach (\App\Tools\GameSet::specNames() as $id => $spec) {
            if (isset($mine[$spec])) {
                $mineIds[$id] = $mine[$spec];
            }
        }
        foreach ($people as &$p) {
            usort($p['specs'], fn ($a, $b) => $b['rounds'] <=> $a['rounds']);
            $p['compare'] = $p['group'] === 'you' ? [] : array_values(array_map(
                fn ($s) => ['character' => $s['character'], 'spec' => $s['id'], 'label' => $s['name'], 'yours' => explode('-', $mineIds[$s['id']])[0]],
                array_filter($p['specs'], fn ($s) => isset($mineIds[$s['id']])),
            ));
            if ($p['group'] === 'met' && $p['specs'] && ! $p['lines']) {
                $p['lines'][] = implode(', ', array_map(fn ($s) => $s['name'], $p['specs'])).', '.$p['rounds'].' rounds in your games';
            }
            $p['color'] ??= '#B3B3B3';
        }
        unset($p);

        $people = array_values($people);
        usort($people, fn ($a, $b) => [$order[$a['group']], -$a['together'], -$a['rounds']] <=> [$order[$b['group']], -$b['together'], -$b['rounds']]);

        if (isset($index['teammates']['all'])) {
            $all = $index['teammates']['all'];
            array_splice($people, count(array_filter($people, fn ($p) => $p['group'] === 'you')), 0, [[
                'key' => 'all-teammates', 'name' => 'All your teammates', 'realm' => '', 'group' => 'mate', 'color' => '#E8B84B',
                'file' => $all['file'], 'lines' => [$all['games'].' games, '.$all['won'].'-'.$all['lost']], 'specs' => [], 'compare' => [],
                'rounds' => 0, 'best' => null, 'last' => null, 'together' => (int) $all['games'],
            ]]);
        }

        return $people;
    }
}
