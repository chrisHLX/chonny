<?php

namespace App\Livewire\V2;

use App\Support\V2;
use App\Tools\CompareTool;
use App\Tools\GameSet;
use App\Tools\WhatHolds;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * V2's Tools tab (docs/tools.md): Compare two players, in three steps. Who (one of your characters
 * against another player of its spec), which games (a bracket, and any round left out by hand), and
 * what's different (the differences that hold under every fair match first, everything measured
 * folded away below).
 *
 * The matching is not a control: WhatHolds runs every fair match itself, so a difference shown here
 * has already survived them. Nothing heavy runs until Compare is pressed, and a change after that
 * marks the result out of date rather than running again, so ticking rounds stays instant.
 */
class Workbench extends Component
{
    /**
     * The shelf (2026-12-02, Chriso: "visualise the tools a little more like use some icons from wow;
     * how would the tools page look with multiple tools ... like a market place"). Two kinds, as in
     * docs/tools.md: gatherers build a set of games, readers run on sets. `open` names the built tool a
     * card opens; null is not built, drawn grey like an unlearned spell. Icons are spell icons the site
     * already hosts (storage/app/public/spell-icons). No prices or makers: credits aren't live, and the
     * only rule decided is free on your own games, paid to the recorders on anyone else's (VISION.md).
     */
    public const TOOLS = [
        ['kind' => 'gather', 'name' => 'Same situation as mine', 'icon' => 'ability_rogue_shadowstep.jpg', 'open' => 'compare',
            'what' => 'Keeps only the games both sides played with the same teammates or against the same opponents, paired by rating.', 'note' => 'Runs inside Compare'],
        ['kind' => 'gather', 'name' => 'Games against a comp', 'icon' => 'ability_hunter_markedshot.jpg', 'open' => null,
            'what' => 'Every shared game against the comp you name, at the rating you pick.'],
        ['kind' => 'gather', 'name' => 'Top-rated games of a spec', 'icon' => 'ability_pvp_gladiatormedallion.jpg', 'open' => null,
            'what' => 'The highest-rated games recorded for a spec, from everyone who shares theirs.'],
        ['kind' => 'gather', 'name' => 'Games at my rating', 'icon' => 'achievement_arena_3v3_7.jpg', 'open' => null,
            'what' => 'Games of your spec within a rating band of yours, to see what the players around you do.'],
        ['kind' => 'read', 'name' => 'Compare two players', 'icon' => 'spell_holy_mindvision.jpg', 'open' => 'compare',
            'what' => 'Two players of one spec on the games you pick: what each pressed, and the differences that hold whoever they played.'],
        ['kind' => 'read', 'name' => 'How a team gets kills', 'icon' => 'ability_rogue_kidneyshot.jpg', 'open' => null,
            'what' => 'What lands in the seconds before each kill: the crowd control, the cooldowns, who was targeted.'],
        ['kind' => 'read', 'name' => 'How someone does their burst', 'icon' => 'spell_nature_bloodlust.jpg', 'open' => null,
            'what' => 'Their goes: what they press, in what order, and what the other team presses back.'],
        ['kind' => 'read', 'name' => 'Defensives against a go', 'icon' => 'ability_warrior_defensivestance.jpg', 'open' => null,
            'what' => 'When each defensive went out, against what was coming in, and what was still ready.'],
        ['kind' => 'read', 'name' => 'How people make gold', 'icon' => 'inv_misc_coin_02.jpg', 'open' => null,
            'what' => 'WoW: Forever Auction House scans: what sells, for how much, and when.', 'note' => 'WoW: Forever'],
    ];

    /** The tool open on the bench; '' is the shelf. */
    public string $open = '';

    /** The shelf's filter: '', 'gather' or 'read'. */
    public string $kind = '';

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

    public function openTool(string $tool): void
    {
        $this->open = in_array($tool, array_filter(array_column(self::TOOLS, 'open')), true) ? $tool : '';
    }

    /** From Players: this player, against your character of their spec. */
    #[On('v2-pick')]
    public function pick(string $character, int $spec): void
    {
        $this->open = 'compare';
        $own = collect($this->mine)->search(fn ($c) => $c['specId'] === $spec);
        if ($own !== false) {
            $this->yours = $own;
        }
        $this->them = $character;
        $this->leaveOut = [];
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

    public function render()
    {
        $own = $this->own();
        $sides = null;
        $result = null;
        $holds = null;

        if ($this->open === 'compare' && $own && trim($this->them) !== '') {
            $base = new GameSet($own['character'], specId: $own['specId'], bracket: GameSet::parseBracket($this->bracket), exclude: $this->leaveOut);
            $sets = [$base, $base->copy(character: trim($this->them))];

            // Each side's rounds, the ones left out by hand included, so they can go back in.
            $sides = [];
            foreach ($sets as $set) {
                $rows = (new GameSet($set->character, specId: $set->specId, bracket: $set->bracket))->rows()->sortByDesc('played_at')->values();
                $rosters = GameSet::rosters($rows);
                $sides[] = [
                    'name' => explode('-', $set->character)[0],
                    'in' => $rows->whereNotIn('arena_round_id', $this->leaveOut)->count(),
                    'rounds' => $rows->map(fn ($r) => [
                        'round' => (int) $r->arena_round_id,
                        'played' => (string) $r->played_at,
                        'won' => $r->won === null ? null : (bool) $r->won,
                        'mmr' => $r->mmr,
                        'with' => GameSet::compName($rosters[$r->arena_round_id]['with'] ?? []),
                        'against' => GameSet::compName($rosters[$r->arena_round_id]['against'] ?? []),
                        'left' => in_array((int) $r->arena_round_id, $this->leaveOut, true),
                    ])->all(),
                ];
            }

            if ($this->ran && $sides[0]['in'] > 0 && $sides[1]['in'] > 0) {
                $compare = app(CompareTool::class);
                $result = $compare->run(...$sets);
                $holds = (new WhatHolds($compare))->run(...$sets);
            }
        }

        return view('livewire.v2.workbench', [
            'own' => $own,
            'sides' => $sides,
            'result' => $result,
            'holds' => $holds,
            'tools' => collect(self::TOOLS)->when($this->kind, fn ($t) => $t->where('kind', $this->kind))->groupBy('kind')->all(),
            'players' => $this->open === 'compare' && $own ? collect(V2::players())->where('specId', $own['specId'])->where('character', '!=', $own['character'])->values()->all() : [],
        ]);
    }
}
