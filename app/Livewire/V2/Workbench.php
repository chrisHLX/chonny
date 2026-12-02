<?php

namespace App\Livewire\V2;

use App\Support\V2;
use App\Tools\CompareTool;
use App\Tools\GameSet;
use App\Tools\SameSituation;
use App\Tools\WhatHolds;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * V2's Tools tab (docs/tools.md, "V2"): a shelf of tools and a bench to snap them onto.
 *
 * Gatherers build the games a reader reads; readers run on them. On the shelf a click snaps a tool
 * onto the bench: any number of gatherers, each narrowing the games further, then one reader. Open
 * runs the reader on what the gatherers kept. Compare is the one reader built; it reads in three steps,
 * who, which games (each snapped gatherer's settings, then each side's rounds to untick) and what's
 * different (the differences that hold under every fair match first, everything measured folded away).
 *
 * Nothing heavy runs until Compare is pressed, and a change after that marks the result out of date
 * rather than running again, so ticking rounds stays instant.
 */
class Workbench extends Component
{
    /**
     * The shelf (2026-12-02, Chriso: "visualise the tools a little more like use some icons from wow;
     * how would the tools page look with multiple tools ... like a market place"; then "do the gather
     * and read snapping"). `built` tools snap onto the bench; the rest are drawn grey like an unlearned
     * spell. Icons are spell icons the site already hosts (storage/app/public/spell-icons). No prices
     * or makers: credits aren't live, and the only rule decided is free on your own games, paid to the
     * recorders on anyone else's (VISION.md).
     */
    public const TOOLS = [
        'situation' => ['kind' => 'gather', 'name' => 'Same situation as mine', 'icon' => 'ability_rogue_shadowstep.jpg', 'built' => true,
            'what' => 'Pairs their games one to one: the same teammates or the same opponents, closest rating first.'],
        'comp' => ['kind' => 'gather', 'name' => 'Games against a comp', 'icon' => 'ability_hunter_markedshot.jpg', 'built' => true,
            'what' => 'Only the games against a comp you pick, from the comps both players met.'],
        'rating' => ['kind' => 'gather', 'name' => 'Games at my rating', 'icon' => 'achievement_arena_3v3_7.jpg', 'built' => true,
            'what' => 'Only the games within a band of your usual team MMR, on both sides.'],
        'top' => ['kind' => 'gather', 'name' => 'Top-rated games of a spec', 'icon' => 'ability_pvp_gladiatormedallion.jpg', 'built' => false,
            'what' => 'The highest-rated games recorded for a spec, from everyone who shares theirs.'],
        'compare' => ['kind' => 'read', 'name' => 'Compare two players', 'icon' => 'spell_holy_mindvision.jpg', 'built' => true,
            'what' => 'Two players of one spec: what each pressed, and the differences that hold whoever they played.'],
        'kills' => ['kind' => 'read', 'name' => 'How a team gets kills', 'icon' => 'ability_rogue_kidneyshot.jpg', 'built' => false,
            'what' => 'What lands in the seconds before each kill: the crowd control, the cooldowns, who was targeted.'],
        'burst' => ['kind' => 'read', 'name' => 'How someone does their burst', 'icon' => 'spell_nature_bloodlust.jpg', 'built' => false,
            'what' => 'Their goes: what they press, in what order, and what the other team presses back.'],
        'defensives' => ['kind' => 'read', 'name' => 'Defensives against a go', 'icon' => 'ability_warrior_defensivestance.jpg', 'built' => false,
            'what' => 'When each defensive went out, against what was coming in, and what was still ready.'],
        'gold' => ['kind' => 'read', 'name' => 'How people make gold', 'icon' => 'inv_misc_coin_02.jpg', 'built' => false,
            'what' => 'WoW: Forever Auction House scans: what sells, for how much, and when.', 'note' => 'WoW: Forever'],
    ];

    /** Rating bands offered by Games at my rating, either side of your median team MMR. */
    public const BANDS = [50, 100, 200];

    /** The comps offered by Games against a comp, the most played by both first. */
    private const COMPS = 8;

    /** '' is the shelf; otherwise the reader open on the bench. */
    public string $open = '';

    /** The shelf's filter: '', 'gather' or 'read'. */
    public string $kind = '';

    /** @var list<string> gatherers on the bench, in the order snapped */
    public array $gather = [];

    /** The reader on the bench, '' for none. */
    public string $reader = '';

    /** Games against a comp: the opponents' DPS specs, "62+259"; '' until one is picked. */
    public string $comp = '';

    /** Games at my rating: team MMR either side of your median. */
    public int $band = 100;

    /** @var list<string> Same situation: SameSituation keys that must match */
    public array $match = ['opponent-dps'];

    /** @var list<array{character: string, name: string, spec: string, specId: ?int}> the signed-in player's characters */
    #[Locked]
    public array $mine = [];

    /** Games you recorded, for the shelf's top line. */
    #[Locked]
    public int $recorded = 0;

    /** Which of $mine is your side. */
    public int $yours = 0;

    /** Their side, "Name-Realm". */
    public string $them = '';

    public string $bracket = '3v3';

    /** @var list<int> arena round ids left out by hand, either side */
    public array $leaveOut = [];

    public bool $ran = false;

    public bool $stale = false;

    public function mount(array $characters = []): void
    {
        abort_unless(V2::on(), 404);
        // Games as Your games lists them: a Solo Shuffle lobby is one game, not six.
        $this->recorded = (int) \App\Models\ArenaRound::where('user_id', auth()->id())->distinct()->count('lobby_id');
        $ids = array_flip(GameSet::specNames());
        $this->mine = collect($characters)->sortByDesc('games')->map(fn ($c, $full) => [
            'character' => implode('-', array_slice(explode('-', (string) $full), 0, 2)),
            'name' => (string) ($c['name'] ?? explode('-', (string) $full)[0]),
            'spec' => (string) ($c['spec'] ?? ''),
            'specId' => $ids[$c['spec'] ?? ''] ?? null,
        ])->filter(fn ($c) => $c['specId'])->values()->all();
    }

    /** On the shelf: a built tool onto the bench, or off it if it's there already. */
    public function snap(string $key): void
    {
        $tool = self::TOOLS[$key] ?? null;
        if (! $tool || ! $tool['built']) {
            return;
        }
        if ($tool['kind'] === 'gather') {
            $this->gather = in_array($key, $this->gather, true) ? array_values(array_diff($this->gather, [$key])) : [...$this->gather, $key];
        } else {
            $this->reader = $this->reader === $key ? '' : $key;
        }
        $this->outOfDate();
    }

    public function openBench(): void
    {
        $this->open = $this->reader;
    }

    public function shelf(): void
    {
        $this->open = '';
    }

    /** From Players: this player, against your character of their spec, on whatever is on the bench. */
    #[On('v2-pick')]
    public function pick(string $character, int $spec): void
    {
        $this->reader = $this->open = 'compare';
        $own = collect($this->mine)->search(fn ($c) => $c['specId'] === $spec);
        if ($own !== false) {
            $this->yours = $own;
        }
        $this->them = $character;
        $this->leaveOut = [];
        $this->comp = '';
        $this->outOfDate();
    }

    public function toggleMatch(string $key): void
    {
        if (! isset(SameSituation::KEYS[$key])) {
            return;
        }
        $next = in_array($key, $this->match, true) ? array_values(array_diff($this->match, [$key])) : [...$this->match, $key];
        $this->match = $next ?: $this->match; // one at least: matching on nothing is every game
        $this->outOfDate();
    }

    public function toggleRound(int $id): void
    {
        $this->leaveOut = in_array($id, $this->leaveOut, true) ? array_values(array_diff($this->leaveOut, [$id])) : [...$this->leaveOut, $id];
        $this->outOfDate();
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['yours', 'them', 'bracket'], true)) {
            $this->leaveOut = [];
            $this->comp = '';
        }
        $this->outOfDate();
    }

    public function run(): void
    {
        $this->ran = true;
        $this->stale = false;
    }

    private function outOfDate(): void
    {
        $this->stale = $this->ran;
    }

    /** @return ?array{character: string, name: string, spec: string, specId: int} */
    private function own(): ?array
    {
        return $this->mine[$this->yours] ?? $this->mine[0] ?? null;
    }

    private function snapped(string $key): bool
    {
        return in_array($key, $this->gather, true);
    }

    public function render()
    {
        $own = $this->own();
        $sides = null;
        $result = null;
        $holds = null;
        $settings = [];

        if ($this->open === 'compare' && $own && trim($this->them) !== '') {
            $bracket = GameSet::parseBracket($this->bracket);
            $characters = [$own['character'], trim($this->them)];
            $set = fn (string $character, array $against = [], ?int $min = null, ?int $max = null, array $exclude = []) => new GameSet(
                $character, specId: $own['specId'], bracket: $bracket, against: $against, minMmr: $min, maxMmr: $max, exclude: $exclude);

            // Games at my rating: a band around your median team MMR in this bracket, both sides.
            [$min, $max] = [null, null];
            if ($this->snapped('rating')) {
                $mmrs = $set($characters[0])->rows()->pluck('mmr')->filter()->sort()->values();
                $median = $mmrs->isEmpty() ? null : (int) $mmrs[intdiv($mmrs->count(), 2)];
                if ($median) {
                    [$min, $max] = [$median - $this->band, $median + $this->band];
                }
                $settings['rating'] = ['median' => $median, 'min' => $min, 'max' => $max];
            }

            // Games against a comp: the opponents' DPS both players met, most rounds for the rarer side first.
            $against = [];
            if ($this->snapped('comp')) {
                $met = [[], []];
                foreach ($characters as $i => $c) {
                    $rows = $set($c, [], $min, $max)->rows();
                    foreach (GameSet::rosters($rows) as $r) {
                        $specs = $r['againstDps'] ?? [];
                        sort($specs);
                        $key = implode('+', $specs);
                        if ($key !== '') {
                            $met[$i][$key] = ($met[$i][$key] ?? 0) + 1;
                        }
                    }
                }
                $comps = collect(array_intersect_key($met[0], $met[1]))
                    ->map(fn ($n, $key) => ['key' => (string) $key, 'name' => GameSet::compName(array_map('intval', explode('+', (string) $key))), 'a' => $met[0][$key], 'b' => $met[1][$key]])
                    ->sortByDesc(fn ($c) => min($c['a'], $c['b']))->take(self::COMPS)->values()->all();
                $settings['comp'] = ['comps' => $comps];
                if ($this->comp !== '') {
                    $against = array_map('intval', explode('+', $this->comp));
                }
            }

            $gathered = array_map(fn ($c) => $set($c, $against, $min, $max), $characters);
            $sets = array_map(fn ($c) => $set($c, $against, $min, $max, $this->leaveOut), $characters);

            // Same situation, last: it pairs what the others kept.
            $read = $sets;
            $paired = null;
            if ($this->snapped('situation')) {
                ['sets' => $read, 'report' => $report] = (new SameSituation($this->match))->gather(...$sets);
                $paired = [array_column(array_column($report['pairs'], 'a'), 'round'), array_column(array_column($report['pairs'], 'b'), 'round')];
                $settings['situation'] = ['kept' => $report['kept'], 'from' => $report['from'], 'situations' => count($report['situations']), 'gap' => $report['medianMmrGap']];
            }

            // Each side's rounds as gathered, the ones left out by hand included so they can go back in.
            $sides = [];
            foreach ($gathered as $i => $g) {
                $rows = $g->rows()->sortByDesc('played_at')->values();
                $rosters = GameSet::rosters($rows);
                $sides[] = [
                    'name' => explode('-', $g->character)[0],
                    'gathered' => $rows->count(),
                    'in' => $paired ? count($paired[$i]) : $rows->whereNotIn('arena_round_id', $this->leaveOut)->count(),
                    'rounds' => $rows->map(fn ($r) => [
                        'round' => (int) $r->arena_round_id,
                        'played' => (string) $r->played_at,
                        'won' => $r->won === null ? null : (bool) $r->won,
                        'mmr' => $r->mmr,
                        'with' => GameSet::compName($rosters[$r->arena_round_id]['with'] ?? []),
                        'against' => GameSet::compName($rosters[$r->arena_round_id]['against'] ?? []),
                        'left' => in_array((int) $r->arena_round_id, $this->leaveOut, true),
                        'unpaired' => $paired !== null && ! in_array((int) $r->arena_round_id, $paired[$i], true),
                    ])->all(),
                ];
            }

            if ($this->ran && $sides[0]['in'] > 0 && $sides[1]['in'] > 0) {
                $compare = app(CompareTool::class);
                $result = $compare->run(...$read);
                // Every fair match of what the other gatherers kept: Same situation is one of them.
                $holds = (new WhatHolds($compare))->run(...$sets);
            }
        }

        return view('livewire.v2.workbench', [
            'own' => $own,
            'sides' => $sides,
            'settings' => $settings,
            'result' => $result,
            'holds' => $holds,
            'tools' => collect(self::TOOLS)->map(fn ($t, $k) => $t + ['key' => $k])
                ->when($this->kind, fn ($t) => $t->where('kind', $this->kind))->groupBy('kind')->all(),
            'players' => $this->open === 'compare' && $own ? collect(V2::players())->where('specId', $own['specId'])->where('character', '!=', $own['character'])->values()->all() : [],
        ]);
    }
}
