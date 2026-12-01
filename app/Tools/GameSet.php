<?php

namespace App\Tools;

use App\Http\Services\RealmDirectory;
use App\Models\Specialization;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The games a tool reads: one character's stored rounds, narrowed by spec, bracket, who they played
 * with and against, rating and dates, then by hand (rounds left out, or only the rounds named).
 *
 * A tool never chooses its own games. The person running it does, because a set can skew a read: a
 * Disc Priest's purges beside a Feral say as much about the comp as about the Priest. docs/tools.md.
 *
 * Read from arena_round_players, so building a set decodes no payloads. A round stored twice (two
 * uploaders recorded the same game) counts once: one character is never in two rounds at the same
 * moment.
 */
final class GameSet
{
    /**
     * @param  string  $character  "Name" or "Name-Realm"
     * @param  list<int>  $with  specs a teammate played, every one of them (external spec ids)
     * @param  list<int>  $against  specs an opponent played, every one of them
     * @param  list<int>  $exclude  arena round ids left out by hand
     * @param  list<int>|null  $only  when given, only these arena round ids (an empty list is no rounds)
     */
    public function __construct(
        public readonly string $character,
        public readonly ?int $specId = null,
        public readonly ?string $bracket = null,
        public readonly array $with = [],
        public readonly array $against = [],
        public readonly ?int $minMmr = null,
        public readonly ?int $maxMmr = null,
        public readonly ?string $from = null,
        public readonly ?string $to = null,
        public readonly array $exclude = [],
        public readonly ?array $only = null,
    ) {}

    /** The same filters for another character, with the spec filled in, or narrowed to the rounds named. */
    public function copy(?string $character = null, ?int $specId = null, ?array $only = null): self
    {
        return new self($character ?? $this->character, $specId ?? $this->specId, $this->bracket, $this->with, $this->against,
            $this->minMmr, $this->maxMmr, $this->from, $this->to, $this->exclude, $only ?? $this->only);
    }

    /** @return Collection<int, object> the character's arena_round_players rows, one a round, oldest first */
    public function rows(): Collection
    {
        [$name, $realm] = array_pad(explode('-', $this->character, 2), 2, null);

        $q = DB::table('arena_round_players as p')
            ->where('p.name', $name)
            ->when($realm, fn (Builder $q) => $q->where('p.realm_key', RealmDirectory::key($realm)))
            ->when($this->specId, fn (Builder $q) => $q->where('p.spec_external_id', $this->specId))
            ->when($this->bracket, fn (Builder $q) => $q->where('p.bracket', $this->bracket))
            ->when($this->minMmr, fn (Builder $q) => $q->where('p.mmr', '>=', $this->minMmr))
            ->when($this->maxMmr, fn (Builder $q) => $q->where('p.mmr', '<=', $this->maxMmr))
            ->when($this->from, fn (Builder $q) => $q->where('p.played_at', '>=', $this->from))
            ->when($this->to, fn (Builder $q) => $q->where('p.played_at', '<', date('Y-m-d', strtotime($this->to.' +1 day'))))
            ->when($this->exclude, fn (Builder $q) => $q->whereNotIn('p.arena_round_id', $this->exclude))
            ->when($this->only !== null, fn (Builder $q) => $q->whereIn('p.arena_round_id', $this->only));

        foreach (['=' => $this->with, '!=' => $this->against] as $side => $specs) {
            foreach ($specs as $spec) {
                $q->whereExists(fn (Builder $s) => $s->from('arena_round_players as t')
                    ->whereColumn('t.arena_round_id', 'p.arena_round_id')
                    ->whereColumn('t.side', $side, 'p.side')
                    ->whereColumn('t.guid', '!=', 'p.guid')
                    ->where('t.spec_external_id', $spec));
            }
        }

        return $q->orderBy('p.played_at')->get(['p.*'])
            ->unique(fn ($r) => $r->played_at.'|'.$r->guid)
            ->values();
    }

    /**
     * Who each row's character played with and against, as external spec ids, by arena round id;
     * `againstDps` is the opponents without their healer.
     *
     * @return array<int, array{with: list<int>, against: list<int>, againstDps: list<int>}>
     */
    public static function rosters(Collection $rows): array
    {
        $mine = $rows->keyBy('arena_round_id');
        $out = [];
        foreach ($mine->keys()->chunk(500) as $ids) {
            foreach (DB::table('arena_round_players')->whereIn('arena_round_id', $ids->all())->get(['arena_round_id', 'guid', 'side', 'spec_external_id', 'healer']) as $p) {
                $me = $mine[$p->arena_round_id];
                if ($p->guid === $me->guid || ! $p->spec_external_id) {
                    continue;
                }
                $spec = (int) $p->spec_external_id;
                if ($p->side === $me->side) {
                    $out[$p->arena_round_id]['with'][] = $spec;

                    continue;
                }
                $out[$p->arena_round_id]['against'][] = $spec;
                if (! $p->healer) {
                    $out[$p->arena_round_id]['againstDps'][] = $spec;
                }
            }
        }

        return array_map(fn ($r) => ['with' => $r['with'] ?? [], 'against' => $r['against'] ?? [], 'againstDps' => $r['againstDps'] ?? []], $out);
    }

    /** @var array<int, string>|null external spec id => "Feral Druid" */
    private static ?array $names = null;

    /** @return array<int, string> */
    public static function specNames(): array
    {
        return self::$names ??= Specialization::with('gameClass')->whereNotNull('external_spec_id')->get()
            ->mapWithKeys(fn (Specialization $s) => [(int) $s->external_spec_id => trim($s->name.' '.($s->gameClass?->name ?? ''))])
            ->all();
    }

    /** @var array<int, string>|null external spec id => "Druid" */
    private static ?array $classes = null;

    /** @return array<int, string> */
    public static function specClasses(): array
    {
        return self::$classes ??= Specialization::with('gameClass')->whereNotNull('external_spec_id')->get()
            ->mapWithKeys(fn (Specialization $s) => [(int) $s->external_spec_id => (string) ($s->gameClass?->name ?? '')])
            ->all();
    }

    /** A comp as words, sorted so the same three specs always read the same: "Feral Druid + Frost Mage". */
    public static function compName(array $specIds): string
    {
        $names = array_map(fn ($id) => self::specNames()[$id] ?? "spec $id", $specIds);
        sort($names);

        return $names ? implode(' + ', $names) : 'nobody';
    }

    /**
     * Specs written the way a person types them: "feral", "feral-druid", "frost mage", or an id.
     * A name two classes share ("frost", "holy") needs its class.
     *
     * @return list<int>
     */
    public static function parseSpecs(?string $text): array
    {
        if ($text === null || trim($text) === '') {
            return [];
        }
        $specs = Specialization::with('gameClass')->whereNotNull('external_spec_id')->get();
        $ids = [];
        foreach (preg_split('/\s*,\s*/', trim($text)) as $token) {
            $key = str_replace([' ', '_'], '-', strtolower($token));
            if (ctype_digit($key)) {
                $ids[] = (int) $key;

                continue;
            }
            $hits = $specs->filter(fn (Specialization $s) => in_array($key, [
                $s->slug,
                $s->slug.'-'.$s->gameClass?->slug,
                $s->slug.'-'.str_replace(' ', '-', strtolower((string) $s->gameClass?->name)),
            ], true));
            if ($hits->count() !== 1) {
                $which = $hits->map(fn ($s) => $s->slug.'-'.$s->gameClass?->slug)->implode(' or ');
                throw new InvalidArgumentException($hits->isEmpty() ? "No spec called \"$token\"." : "\"$token\" could be $which.");
            }
            $ids[] = (int) $hits->first()->external_spec_id;
        }

        return $ids;
    }

    /** "3v3", "2v2", or "shuffle" for Rated Solo Shuffle, as the rounds store it. */
    public static function parseBracket(?string $text): ?string
    {
        return match (strtolower(trim((string) $text))) {
            '' => null,
            'shuffle', 'solo', 'solo shuffle', 'rated solo shuffle' => 'Rated Solo Shuffle',
            default => $text,
        };
    }
}
