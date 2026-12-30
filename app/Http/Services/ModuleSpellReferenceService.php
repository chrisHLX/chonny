<?php

namespace App\Http\Services;

use App\Models\GameClass;
use App\Models\ModuleGameBuild;
use App\Models\Specialization;
use App\Models\Spell;
use App\Models\SpellClassAvailability;
use App\Models\SpellEffect;
use App\Models\SpellRelationship;
use App\Models\TalentNodeEntry;
use App\Models\TalentTree;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Resolves a canonical context module's "Spells" reference section — see the
 * ModuleGameBuild/module_spell_references migrations and CLAUDE.md's Canonical Context
 * Module Template section. Two distinct jobs, deliberately kept separate:
 *
 * - resolveSpellByName() — seed-time only, used once when a module's curated spell list is
 *   authored, to turn a name from the module's prose into a concrete spell_id.
 * - modifiersFor() / buildKitSpellIds() — render-time, called on every page load so the
 *   details (cooldown, description, modifiers) always reflect whatever is currently imported,
 *   never a frozen snapshot.
 *
 * Cross-class extension (2026-07-27): a module's curated spell list isn't always drawn
 * entirely from its own declared class — e.g. a Discipline Priest matchup-timing module
 * legitimately documents a Hunter's Freezing Trap or a Paladin's Hammer of Justice. Every
 * "in-build" check below (modifier scoping, description-conditional resolution) now resolves
 * its own class/spec/hero-tree *context* per spell via resolveKitContext(), rather than
 * assuming the module's own ModuleGameBuild always applies. For a spell that IS in the
 * module's own class, this is a no-op — identical behavior to before this change. For a
 * spell from a different class, it falls back to that spell's own class with no assumed
 * spec/hero-tree (we have no way of knowing an opponent's exact build), so modifier lookups
 * for it stay scoped to its own class's baseline/spec-agnostic kit rather than being checked
 * against the wrong class entirely (or silently returning nothing).
 */
class ModuleSpellReferenceService
{
    /**
     * Per-instance memoization for the handful of lookups that depend only on a
     * (class_id, spec_id, hero_tree_id) build context, or on a (spell, build class) pair —
     * never on the specific spell being rendered otherwise. Added 2026-08-06 after measuring
     * a real 3-spec page (WowComps) taking 45s / ~5,000 queries: buildKitSpellIdsFor(),
     * buildTreeIdsFor(), genericBaselineAuraCheckerFor(), and resolveKitContext() were each
     * being recomputed from scratch for every single spell in a spec's ~100-spell kit, even
     * though their result is identical across every one of those spells (or, for
     * resolveKitContext(), identical across its two call sites — modifiersFor() and
     * resolveDescription() — for the same spell+build). Keyed by plain string keys built from
     * the actual inputs, so a genuinely different context (a different spec, a different
     * spell) still gets its own correctly-computed entry — this only removes *redundant*
     * recomputation of an identical input, never changes what any of these methods return.
     * Cleared automatically per request/property-computation since the service is resolved
     * fresh each time (not bound as a singleton) — no stale-across-requests risk.
     */
    private array $kitSpellIdsMemo = [];

    private array $treeIdsMemo = [];

    private array $baselineCheckerMemo = [];

    private array $kitContextMemo = [];

    /** @var array<string, ?SpellEffect> keyed by "{spell_id}:{index}" — see findEffectByIndex(). */
    private array $effectByIndexMemo = [];

    /** @var array<string, ?Spell> keyed by "{spell_id}:{patch_id}" — see findSpellBySpellId(). */
    private array $spellBySpellIdMemo = [];

    /** @var array<string, bool> keyed by "{spell->id}:{classId}:{specId}:{treeIds}" — see isConfidentlyInBuild(). */
    private array $confidentlyInBuildMemo = [];

    /** @var array<string, ?Spell> keyed by "{spell->id}:{classId}:{specId}:{treeIds}" — see findConfidentSibling(). */
    private array $confidentSiblingMemo = [];

    /**
     * @var array<string, Collection<int, int>> keyed by treeIds (comma-joined) — the set of
     *                                          spell_ids that ARE a talent pick in those trees, bulk-fetched once. See
     *                                          talentPickSpellIdsFor() / isConfidentlyInBuild()'s "bulk-preload" fix, 2026-09-01.
     */
    private array $talentPickSpellIdsMemo = [];

    /**
     * @var array<string, Collection<int, int>> keyed by "{classId}:{specId}" — the set of
     *                                          spell_ids explicitly available to that class/spec, bulk-fetched once. See
     *                                          classAvailabilitySpellIdsFor().
     */
    private array $classAvailabilitySpellIdsMemo = [];

    /**
     * @var array<int, Collection<int, int>> keyed by classId — the set of spell_ids available
     *                                       to that class at all (any spec_id, including class-wide NULL rows), bulk-fetched once.
     *                                       See classSpellIdsFor() / resolveKitContext()'s "own-class?" check.
     */
    private array $classSpellIdsMemo = [];

    /** @var array<int, array{seconds: ?float, charges: ?int, duration: ?float}> keyed by spell->id — see resolveBaseCooldownCharges(). */
    private array $baseCooldownChargesMemo = [];

    /** @var array<int, string> keyed by spell->id — see categorize(). */
    private array $categorizeMemo = [];

    /**
     * @var array<string, Collection<int, Spell>> keyed by "{classId}:{specId}:{heroTreeId}" —
     *                                            see kitSpellsFor(). Full Spell rows (all columns — not a trimmed id/name/description
     *                                            select, since a text-scan match's Spell object is handed straight into $classify() and
     *                                            from there into every downstream caller that needs cooldown/charges/dr_category/etc.
     *                                            columns, same as a structurally-found candidate).
     */
    private array $kitSpellsMemo = [];

    /**
     * @var array<string, array{named: Collection, baseline: Collection, potential: Collection}>
     *                                                                                           keyed by "{spell->id}:{contextKey}:{selectionSignature}" — see modifiersFor()'s own
     *                                                                                           docblock ("recomputed 2-3x per spell" fix, 2026-09-01). Found via a real profiling pass:
     *                                                                                           effectiveCooldown()/effectiveCharges() each call modifiersFor() fresh via
     *                                                                                           effectiveScalarValue(), so a single main entry's cooldown+charges alone already invoked it
     *                                                                                           3 TIMES (once directly in the caller's own per-entry loop, once via each of those two
     *                                                                                           methods) with byte-for-byte identical inputs — confirmed: 696 effectiveCooldown/Charges
     *                                                                                           calls for only 181 distinct spells in one spec's render.
     *
     * REAL BUG, caught and fixed 2026-09-01, same day: this memo was originally keyed by
     * spl_object_id($selectedSpellIds)/spl_object_id($selectedRanks) instead of their actual
     * content, on the (wrong) assumption that "a different spec always passes a different
     * Collection object, so entries never collide." PHP recycles object ids once an object is
     * garbage-collected, and BOTH WowComps::getCompProperty() (3 slots, one shared
     * ModuleSpellReferenceService instance across all of them, live in production) and
     * wow:precompute-spell-kits (all 40 specs, one shared instance across the whole command)
     * reuse a single service instance across MULTIPLE specs' own compute() calls — each spec's
     * $selectedSpellIds/$selectedRanks Collections go out of scope and get freed the moment that
     * spec's computation finishes, freeing their object ids for the NEXT spec's freshly-created
     * Collections to reuse. Reproduced directly: processing all 40 specs with shared instances
     * (matching the precompute command's own pattern) returned a WRONG, silently-corrupted
     * modifier set for Frost Mage's Ice Block (150s/1 charge/4 modifiers, missing Glacial
     * Bulwark's contribution entirely) versus the correct, verified-by-hand value (120s/2
     * charges/6 modifiers) that four independent fresh-instance runs all agreed on. Fixed by
     * keying on the Collections' own CONTENT (sorted spell ids / sorted spell_id=>rank pairs,
     * joined into a plain string) instead of object identity — immune to GC recycling by
     * construction, at the cost of one cheap sort+join per modifiersFor() call.
     */
    private array $modifiersForMemo = [];

    /** @var array<string, array{text: string, uncertain: bool}> keyed by "{spell->id}:{contextKey}" — see resolveDescription(). */
    private array $resolveDescriptionMemo = [];

    /**
     * Resolves a spell name to a concrete Spell for this build, disambiguating the same way
     * validated by hand against real data (Warrior Arms spot-check, 2026-07-25; the
     * not_in_spellbook step below added 2026-08-01 after a Priest Spellbook cross-check found
     * Penance/Ultimate Penitence each resolve to several same-name spell_id records): first drop
     * internal SimC sub-spells when a real one exists (preferVisible()), then prefer a copy
     * that's an actual talent pick in one of this build's own trees (zero ambiguity), then a
     * copy whose availability row matches this spec specifically, then one that actually
     * carries cooldown/charge data, else just the first. Not expected to be perfect — a wrong
     * resolution is a one-line fix in the seeder's attach() call, not a system failure.
     *
     * Falls back to resolveSpellByNameAnyClass() when nothing matches the build's own class —
     * covers a mentioned spell that belongs to a different class entirely (an opponent's
     * ability documented for matchup timing).
     */
    public function resolveSpellByName(string $name, ModuleGameBuild $build): ?Spell
    {
        $candidates = Spell::where('name', $name)
            ->whereHas('classAvailability', fn ($q) => $q->where('class_id', $build->class_id))
            ->with('classAvailability')
            ->get();

        if ($candidates->isEmpty()) {
            return $this->resolveSpellByNameAnyClass($name);
        }

        $candidates = $this->preferVisible($candidates);

        if ($candidates->count() === 1) {
            return $candidates->first();
        }

        $treeIds = $this->buildTreeIds($build);

        $talentMatch = $candidates->first(
            fn (Spell $c) => $c->talentNodeEntries()
                ->whereHas('talentNode', fn ($q) => $q->whereIn('talent_tree_id', $treeIds))
                ->exists()
        );
        if ($talentMatch) {
            return $talentMatch;
        }

        $specMatch = $candidates->first(
            fn (Spell $c) => $c->classAvailability->contains('spec_id', $build->specialization_id)
        );
        if ($specMatch) {
            return $specMatch;
        }

        $withCooldown = $candidates->first(
            fn (Spell $c) => $c->cooldown_seconds !== null || $c->charges !== null
        );

        return $withCooldown ?? $candidates->first();
    }

    /**
     * Narrows a same-name candidate set to only the "real", player-facing spells when at least
     * one exists — found 2026-08-01 by cross-checking the in-game Spellbook UI against this data:
     * Penance and Ultimate Penitence are each actually several spell_id records sharing one
     * display name (the real talent plus internal damage-bolt/heal-bolt/visual-effect helper
     * spells with no independent meaning), and without this step a curated module spell
     * reference could resolve to one of the hidden duplicates instead of the real ability. Never
     * drops every candidate down to zero — if everything sharing this name is flagged
     * not_in_spellbook (shouldn't happen for a name a module author would ever curate, but not
     * assumed), the original set is returned unchanged rather than resolving to nothing.
     *
     * @param  Collection<int, Spell>  $candidates
     * @return Collection<int, Spell>
     */
    private function preferVisible(Collection $candidates): Collection
    {
        $visible = $candidates->reject(fn (Spell $c) => $c->not_in_spellbook);

        return $visible->isNotEmpty() ? $visible : $candidates;
    }

    /**
     * Fallback when a mentioned spell doesn't belong to the module's own class at all — an
     * opponent's ability documented for matchup timing (e.g. Hammer of Justice on a
     * Discipline Priest module). Matches purely by name across every class's spell data.
     * Same "not expected to be perfect" posture as the own-class resolver above: on a
     * same-name collision across classes (rare — Blizzard mostly avoids exact name reuse)
     * this returns the first match and logs a warning rather than guessing which one was
     * meant; fixing a wrong pick is a one-line change to the seeder's curated name list, not
     * a system failure.
     */
    private function resolveSpellByNameAnyClass(string $name): ?Spell
    {
        $candidates = Spell::where('name', $name)
            ->whereHas('classAvailability')
            ->with('classAvailability')
            ->get();

        if ($candidates->isEmpty()) {
            return null;
        }

        $candidates = $this->preferVisible($candidates);

        if ($candidates->count() === 1) {
            return $candidates->first();
        }

        // Added 2026-08-02, mirroring resolveSpellByName()'s own-class disambiguation chain:
        // prefer a candidate with real cooldown/charges data over one without. Found via a real
        // module reference resolving Hunter's "Intimidation" to spell_id 24394 (an internal
        // pet-stun effect referenced only inside the real ability's own description text, no
        // cooldown) instead of 19577 (the real talent — has a Talent Entry, Cooldown: 60
        // seconds) — and "Freezing Trap" to 3355 (the stun aura applied once trapped, no
        // cooldown) instead of 187650 (the real throw ability, Cooldown: 30 seconds). Neither
        // wrong candidate is flagged not_in_spellbook, so preferVisible() above can't catch this
        // class of duplicate — this fallback previously had no equivalent to the own-class
        // path's $withCooldown tier at all.
        $withCooldown = $candidates->first(
            fn (Spell $c) => $c->cooldown_seconds !== null || $c->charges !== null
        );
        if ($withCooldown) {
            return $withCooldown;
        }

        Log::warning('ModuleSpellReferenceService: ambiguous cross-class spell name match, using first', [
            'name' => $name,
            'candidate_ids' => $candidates->pluck('id')->all(),
        ]);

        return $candidates->first();
    }

    /**
     * Which class/spec/hero-tree kit a given mentioned spell should be checked against for
     * modifiers/description-conditionals. Defaults to the module's own build — identical
     * behavior to before the 2026-07-27 cross-class extension for every spell that's
     * actually in the module's own kit. For a spell belonging to a DIFFERENT class (an
     * opponent's ability), falls back to that spell's own class with no assumed spec or
     * hero-tree, since we have no way of knowing an opponent's exact build.
     *
     * @return array{class_id: ?int, spec_id: ?int, hero_tree_id: ?int}
     */
    private function resolveKitContext(Spell $spell, ModuleGameBuild $build): array
    {
        // REAL BUG, caught and fixed 2026-09-01: this key used to be just "{spell->id}:{class_id}"
        // — missing spec_id/hero_tree_id entirely, even though the cached VALUE below is
        // spec/hero-tree-specific ('spec_id' => $build->specialization_id, 'hero_tree_id' =>
        // $build->hero_talent_tree_id). Any two specs of the SAME class share a class_id, so
        // whichever spec was resolved FIRST for a given spell (in own-class) silently "won" and
        // stuck for every other same-class spec's later lookup of that same spell, for as long as
        // one service instance's memo lived. Invisible before today: WowComps' 3-slot comps rarely
        // pick two specs of the same class, and SpellExplorer/Modules\Show only ever process one
        // spec per request — wow:precompute-spell-kits (all 40 specs, one shared instance, same-
        // class specs adjacent in the loop) is what actually triggered it and made it visible,
        // reproduced directly: Frost Mage's Ice Block silently lost 2 of its 3 real modifiers
        // (missing Glacial Bulwark) once a same-class Mage spec was processed first in the same
        // run. Fixed by keying on the full resolved context, not just class_id.
        $key = $spell->id.':'.$build->class_id.':'.$build->specialization_id.':'.$build->hero_talent_tree_id;

        if (array_key_exists($key, $this->kitContextMemo)) {
            return $this->kitContextMemo[$key];
        }

        // Bulk-preloaded 2026-09-01 (see classSpellIdsFor()) — was a fresh `->exists()` query per
        // distinct spell, the largest remaining query bucket once isConfidentlyInBuild() got the
        // same treatment (profiled: 185 of these for one spec's render, ~83ms).
        $inOwnClass = $this->classSpellIdsFor($build->class_id)->has($spell->id);

        $context = $inOwnClass
            ? [
                'class_id' => $build->class_id,
                'spec_id' => $build->specialization_id,
                'hero_tree_id' => $build->hero_talent_tree_id,
            ]
            : [
                'class_id' => $spell->classAvailability()->value('class_id'),
                'spec_id' => null,
                'hero_tree_id' => null,
            ];

        return $this->kitContextMemo[$key] = $context;
    }

    /**
     * The build's full candidate universe — same scoping as GameDataBrowser's Top Cooldowns/
     * Baseline Abilities properties (baseline/talent/pvp_talent spell_class_availability, spec_id
     * null or matching, plus this build's hero tree's talent_node_entries). Used both to scope
     * which incoming relationships count as "in this build" and as the search space for the
     * textual mention scan in modifiersFor().
     *
     * 'pvp_talent' was added to the source list 2026-07-30 alongside the new modifies_cooldown
     * relationship type (see ImportSpellData::importPvpTalentRelationships()) — without it, a
     * PvP talent's own spell (e.g. Ultimate Radiance) could never appear as a candidate source
     * here at all, silently dropping every PvP-talent-derived modifier regardless of selection.
     *
     * @return Collection<int, int> spell ids
     */
    public function buildKitSpellIds(ModuleGameBuild $build): Collection
    {
        return $this->buildKitSpellIdsFor($build->class_id, $build->specialization_id, $build->hero_talent_tree_id);
    }

    /** @return Collection<int, int> spell ids */
    private function buildKitSpellIdsFor(?int $classId, ?int $specId, ?int $heroTreeId): Collection
    {
        if ($classId === null) {
            return collect();
        }

        $key = $classId.':'.$specId.':'.$heroTreeId;
        if (array_key_exists($key, $this->kitSpellIdsMemo)) {
            return $this->kitSpellIdsMemo[$key];
        }

        $availabilityIds = Spell::whereHas('classAvailability', function ($q) use ($classId, $specId) {
            $q->where('class_id', $classId)
                ->whereIn('source', ['baseline', 'talent', 'pvp_talent'])
                ->where(fn ($q2) => $q2->whereNull('spec_id')->orWhere('spec_id', $specId));
        })->pluck('id');

        $heroTreeIds = collect();
        if ($heroTreeId) {
            $heroTreeIds = Spell::whereHas(
                'talentNodeEntries.talentNode',
                fn ($q) => $q->where('talent_tree_id', $heroTreeId)
            )->pluck('id');
        }

        return $this->kitSpellIdsMemo[$key] = $availabilityIds->merge($heroTreeIds)->unique()->values();
    }

    /**
     * Full Spell rows for buildKitSpellIdsFor()'s id set, fetched ONCE per kit context and
     * memoized — see modifiersFor()'s docblock, "text-scan hot spot" (found 2026-09-01 via a
     * real user report of WoW Comps taking 5-8s cold). Before this existed, modifiersFor()'s
     * text-scan fallback pass ran a fresh `Spell::whereIn(...)->where('description', 'like', ...)`
     * query once per DISPLAY ENTRY (up to ~175 times for one spec) even though the scanned set —
     * nearly the whole kit — barely changes between entries. Measured directly: those queries
     * were only 13.7% of modifiersFor()'s total query COUNT but 81% of its DB TIME (unindexed
     * leading-wildcard LIKE against a text column, run repeatedly). Fetching the kit's rows once
     * and matching in PHP thereafter turns ~175 near-duplicate queries into 1.
     *
     * @return Collection<int, Spell>
     */
    private function kitSpellsFor(?int $classId, ?int $specId, ?int $heroTreeId): Collection
    {
        $key = $classId.':'.$specId.':'.$heroTreeId;
        if (array_key_exists($key, $this->kitSpellsMemo)) {
            return $this->kitSpellsMemo[$key];
        }

        $kitIds = $this->buildKitSpellIdsFor($classId, $specId, $heroTreeId);

        if ($kitIds->isEmpty()) {
            return $this->kitSpellsMemo[$key] = collect();
        }

        return $this->kitSpellsMemo[$key] = Spell::whereIn('id', $kitIds)->get()->keyBy('id');
    }

    /**
     * What modifies/enhances a mentioned spell, split into two groups per the user's explicit
     * request (2026-07-25): 'named' — real talent/spell modifiers worth surfacing per-row, and
     * 'baseline' — the generic always-on class-wide passive auras (e.g. "Priest", "Discipline
     * Priest") that show up on nearly everything and would otherwise repeat under every single
     * spell. Both a structural pass (spell_relationships, catches things like Weal and Woe on
     * Power Word: Shield) and a textual pass (description-text scan, catches proc-relationships
     * with no spell_id link at all, e.g. Borrowed Time -> Power Word: Shield) are needed —
     * confirmed against real data that neither alone covers both known cases.
     *
     * The 'named' bucket deliberately uses a *stricter* in-build check than buildKitSpellIds()'s
     * general membership test (isConfidentlyInBuild(), below) — confirmed against real data
     * (2026-07-25) that the loose "class-wide, spec_id null" fallback lets Shadow-only mechanics
     * (Shadowy Insight, Twilight Equilibrium, most Voidform copies) leak into a Discipline
     * module's modifier list, because those spells only exist in baseline.txt with a bare
     * "Class: Priest" tag and no spec qualifier at all — the same data limitation already known
     * from the Vampiric Embrace/Premonition cases, not a new bug. buildKitSpellIds() itself stays
     * unchanged (GameDataBrowser's admin-exploration use case correctly wants the loose,
     * err-on-the-side-of-showing behavior) — only this player-facing curation path tightens it.
     * Anything that fails the strict check, and isn't the generic baseline-aura bucket either,
     * is silently dropped rather than shown as an unexplained "named" modifier — an honest
     * omission, not a guess. A small denylist filters out tier-set-bonus noise (e.g. "Priest -
     * Midnight PrePatch - 11.2 Class Set 2pc") before either bucket, since those aren't talents
     * at all and would show with zero useful explanation regardless of spec-scoping.
     *
     * Since 2026-07-27, the kit/tree/baseline-aura context used for all of this is resolved per
     * spell via resolveKitContext() rather than always assuming the module's own build — see the
     * class docblock. A spell from an opponent class therefore gets modifiers scoped to ITS OWN
     * class's baseline/spec-agnostic kit, not incorrectly checked against the module's build.
     *
     * Since 2026-07-30, the 'named' bucket also requires the candidate to be in
     * $selectedSpellIds — a talent that's a valid kit member but not currently selected no
     * longer shows as if it were actively applying (see TalentSelectionService, which resolves
     * what "currently selected" means for a user/guest). Pass an empty collection to get the
     * old, selection-blind "everything possible" behavior. The 'baseline' bucket (always-on
     * class passives) is deliberately NOT gated — those aren't optional picks.
     *
     * Since 2026-08-06, $selectedRanks additionally lets a rank-scaled modifier (see
     * SpellRelationship's docblock and resolveRankAwareMagnitude()) resolve to the magnitude for
     * the rank the current build actually selected, rather than showing no number at all for a
     * talent ImportSpellData deliberately left un-computed at import time.
     *
     * Since 2026-09-01, a third bucket — 'potential' — surfaces exactly the candidates the
     * comment above used to describe as silently dropped: real, structurally-confirmed
     * modifiers (isConfidentlyInBuild() passes) whose talent simply isn't selected in the
     * current build. Motivating report: a player clicking a mobility spell (e.g. a gap-closer)
     * sees its unmodified cooldown with no indication a talent exists that would reduce it,
     * because default/admin builds are curated for damage output and routinely don't take
     * mobility-flavoured talents. "Not shown as active" (the existing, correct 'named'/
     * effectiveCooldown() behaviour) and "not shown to exist at all" (the actual gap) are two
     * different problems — this bucket closes the second without touching the first. Uses the
     * SAME resolveRankAwareMagnitude() call as 'named' — since the candidate has no entry in
     * $selectedRanks, that method's own documented highest-rank fallback applies, so the number
     * shown is "the best case if this rank were taken," not a guess at an unselected rank.
     *
     * @return array{named: Collection, baseline: Collection, potential: Collection}
     */
    public function modifiersFor(Spell $spell, ModuleGameBuild $build, ?Collection $selectedSpellIds = null, ?Collection $selectedRanks = null): array
    {
        $selectedSpellIds ??= collect();
        $selectedRanks ??= collect();
        $context = $this->resolveKitContext($spell, $build);

        // Content-based, NOT spl_object_id()-based — see this property's own docblock
        // ($modifiersForMemo) for the real bug this replaced. Cheap: both collections are
        // small (a spec's own selections), sorting/joining costs microseconds against the
        // DB round-trips this memo exists to avoid.
        $selectionSignature = $selectedSpellIds->sort()->implode(',')
            .'|'.$selectedRanks->sortKeys()->map(fn ($rank, $id) => "{$id}:{$rank}")->implode(',');

        $memoKey = $spell->id.':'.$context['class_id'].':'.$context['spec_id'].':'.$context['hero_tree_id']
            .':'.$selectionSignature;
        if (array_key_exists($memoKey, $this->modifiersForMemo)) {
            return $this->modifiersForMemo[$memoKey];
        }

        $kitIds = $this->buildKitSpellIdsFor($context['class_id'], $context['spec_id'], $context['hero_tree_id']);
        $isBaseline = $this->genericBaselineAuraCheckerFor($context['class_id'], $context['spec_id']);
        $treeIds = $this->buildTreeIdsFor($context['class_id'], $context['spec_id'], $context['hero_tree_id']);

        $named = collect();
        $baseline = collect();
        $potential = collect();
        $seenIds = collect([$spell->id]);

        $classify = function (Spell $candidate, string $relationshipType, ?SpellRelationship $rel = null) use (
            &$named, &$baseline, &$potential, $isBaseline, $context, $treeIds, $selectedSpellIds, $selectedRanks
        ) {
            if ($this->isKnownJunk($candidate)) {
                return;
            }

            [$modifierValue, $modifierUnit] = $rel
                ? $this->resolveRankAwareMagnitude($rel, $candidate, $selectedRanks)
                : [null, null];

            $entry = [
                'spell' => $candidate,
                'relationship_type' => $relationshipType,
                'modifier_value' => $modifierValue,
                'modifier_unit' => $modifierUnit,
            ];

            if ($isBaseline($candidate)) {
                $baseline->push($entry);

                return;
            }

            // $selectionCheckSpell is normally $candidate itself — the sibling fallback only
            // kicks in when $candidate structurally CANNOT be confirmed (no talent_node_entry, no
            // baseline row), which happens when a talent's relationship data was captured against
            // a different internal spell_id than the one actually reachable via the talent tree
            // (see findConfidentSibling()'s own docblock — confirmed real via Ashamane's
            // Guidance/Incarnation: Avatar of Ashamane, 2026-09-0x). The entry itself keeps
            // $candidate as its 'spell' (still carries the real modifier_value/relationship_type);
            // only the SELECTION check below uses the sibling's id instead.
            $selectionCheckSpell = $candidate;
            if (! $this->isConfidentlyInBuild($candidate, $context['class_id'], $context['spec_id'], $treeIds)) {
                $selectionCheckSpell = $this->findConfidentSibling($candidate, $context['class_id'], $context['spec_id'], $treeIds);
                if ($selectionCheckSpell === null) {
                    // Ambiguous class-wide tag, not an actual talent in this build's trees (and no
                    // same-named sibling is either) — dropped rather than shown as unexplained
                    // noise, regardless of selection state.
                    return;
                }
            }

            // The id the gate below actually tests — usually $candidate's own, but a sibling when
            // the fallback above kicked in. Exposed on the entry (2026-09-06) so a caller driving
            // selection from outside, like the detail view's talent toggles, flips the id this
            // check reads rather than $candidate->id, which would silently do nothing in exactly
            // the cases the sibling fallback exists for.
            $entry['selection_spell_id'] = $selectionCheckSpell->id;

            if (! $selectedSpellIds->contains($selectionCheckSpell->id)) {
                // Not currently selected — a real, structurally-confirmed modifier, just not
                // applying right now. Kept in 'potential' (see docblock above) rather than
                // 'named', so the numeric math (effectiveCooldown()/effectiveCharges(), which
                // reuse this same selection gate) never treats it as active.
                $potential->push($entry);

                return;
            }

            $named->push($entry);
        };

        foreach ($spell->incomingRelationships as $rel) {
            $source = $rel->sourceSpell;

            if (! $source || ! $kitIds->contains($source->id)) {
                continue;
            }

            // $seenIds is still populated here (even though it's no longer used to gate this
            // loop) so the later text-scan pass below doesn't re-detect a source spell that's
            // already been found structurally. Fixed 2026-08-02: this used to also gate the loop
            // above (`$seenIds->contains($source->id)` as a skip condition), which meant a
            // source spell's FIRST relationship row to $spell won and every other row from that
            // same source (a different relationship_type — e.g. a generic 'modifies' row from
            // the Affecting-Spells pass alongside a magnitude-bearing 'modifies_cooldown' row
            // from the Category pass) was silently dropped. Confirmed on Discipline Priest ->
            // Mind Blast: two real rows exist (id 30352 'modifies', id 46366 'modifies_cooldown'
            // +19s) and only the first was ever classified. A source spell having multiple
            // distinct relationship types to the same target is a normal, expected pattern, not
            // a duplicate to collapse.
            $seenIds->push($source->id);
            $classify($source, $rel->relationship_type, $rel);
        }

        $textCandidateIds = $kitIds->diff($seenIds);
        if ($textCandidateIds->isNotEmpty()) {
            // Matched against kitSpellsFor()'s per-kit-context memoized rows, not a fresh query —
            // see that method's docblock (the "text-scan hot spot" fix, 2026-09-01). stripos(),
            // not str_contains(), to preserve the exact same case-INsensitive match the original
            // `where('description', 'like', ...)` got for free from MySQL's default collation —
            // switching to a case-sensitive PHP check would silently drop real matches that only
            // differ by case.
            $kitSpells = $this->kitSpellsFor($context['class_id'], $context['spec_id'], $context['hero_tree_id']);
            $textMatches = $textCandidateIds
                ->map(fn ($id) => $kitSpells->get($id))
                ->filter(fn (?Spell $s) => $s !== null && $s->description !== null && stripos($s->description, $spell->name) !== false);

            foreach ($textMatches as $match) {
                $seenIds->push($match->id);
                $classify($match, 'mentions');
            }
        }

        return $this->modifiersForMemo[$memoKey] = [
            'named' => $this->dedupeGenericModifies($named),
            'baseline' => $this->dedupeGenericModifies($baseline),
            'potential' => $this->dedupeGenericModifies($potential),
        ];
    }

    /**
     * Drops a redundant bare 'modifies' entry when the SAME source spell also has a more
     * specific relationship (e.g. 'modifies_cooldown') to the same target — found 2026-08-09
     * investigating a real report ("Improved Traps doesn't give a number, but Freezing Trap's
     * cooldown IS correctly reduced" — same shape independently reported for Territorial
     * Instincts -> Intimidation). Root cause: a source spell commonly has TWO separate
     * spell_relationships rows to the same target — one 'modifies' (no magnitude, from the
     * Affecting-Spells text pass) and one 'modifies_cooldown' (real magnitude, from the
     * Category-effect pass). The 2026-08-02 "Bug 1" fix deliberately stopped deduping by
     * source alone so a source with two genuinely DIFFERENT effect types (e.g. damage% AND
     * cooldown) still shows both — correct. But it also means this literal-duplicate-signal
     * case (same source, same target, one row just less specific than the other) renders as
     * two list rows for the same ability, one confusingly numberless, instead of being
     * recognized as the same fact stated twice at different precision. Fixed here rather than
     * in classify()/the relationship loop, since the decision needs to see a source's full set
     * of relationship types to this target before deciding whether 'modifies' is redundant —
     * that set isn't known until the loop finishes.
     *
     * A source with ONLY a bare 'modifies' relationship (no more specific type exists at all)
     * keeps that entry — it's still the only signal we have that the source affects the
     * target, just without a known number.
     */
    private function dedupeGenericModifies(Collection $entries): Collection
    {
        return $entries
            ->groupBy(fn (array $entry) => $entry['spell']->id)
            ->flatMap(function (Collection $group) {
                $hasSpecific = $group->contains(fn (array $entry) => $entry['relationship_type'] !== 'modifies');

                return $hasSpecific
                    ? $group->reject(fn (array $entry) => $entry['relationship_type'] === 'modifies')
                    : $group;
            })
            ->values();
    }

    /**
     * Resolves a relationship's magnitude, filling in the rank-scaled case ImportSpellData
     * deliberately left un-computed at import time (see modifiesRelationshipMapping()/
     * categoryRelationshipMapping()'s docblocks, and SpellDataFileParser's rank_scaling capture,
     * 2026-08-06). Two cases:
     *
     * - $rel already has a magnitude (the common case — a fixed, not rank-dependent modifier) —
     *   returned as-is, no extra query.
     * - $rel has no magnitude but does have an effect_index — look up that specific effect on
     *   $source. If it's rank-scaled (SpellEffect.rank_op set), resolve the number for the rank
     *   $selectedRanks says this build actually has: 'set' means rank_values[rank-1] IS the
     *   value (replaces base_value); 'mul' means base_value × rank_values[rank-1]. The rank
     *   itself comes from $selectedRanks (built by TalentSelectionService::selectedRanks(), only
     *   ever populated for PvE picks — by the time this runs, $source is already confirmed
     *   selected via $selectedSpellIds' gate in modifiersFor(), so a missing rank here means the
     *   data is present but the specific rank wasn't captured for some other reason, not that
     *   nothing was selected — falls back to the highest rank in rank_values ("assume full
     *   investment") rather than showing no number for a talent that IS selected, flagged via the
     *   fallback's own comment below rather than silently guessed).
     *
     * The unit conversion (÷1000 for seconds, none for charges) is driven by $rel->relationship_type
     * — already correctly classified at import time regardless of rank — not re-derived from the
     * effect's type string a second time.
     *
     * @return array{0: ?float, 1: ?string}
     */
    private function resolveRankAwareMagnitude(SpellRelationship $rel, Spell $source, Collection $selectedRanks): array
    {
        if ($rel->modifier_value !== null) {
            return [(float) $rel->modifier_value, $rel->modifier_unit];
        }

        if ($rel->effect_index === null) {
            return [null, null];
        }

        $effect = $this->findEffectByIndex($source, $rel->effect_index);

        if (! $effect || $effect->rank_op === null || empty($effect->rank_values)) {
            return [null, null];
        }

        $rank = $selectedRanks->get($source->id);
        $rankValues = $effect->rank_values;
        // Missing rank despite a confirmed selection (see docblock) — assume the highest
        // available rank rather than showing nothing for a talent that IS selected.
        $rankIndex = $rank !== null ? max(0, $rank - 1) : count($rankValues) - 1;
        $rankIndex = min($rankIndex, count($rankValues) - 1);

        $rawValue = $effect->rank_op === 'mul'
            ? ($effect->base_value ?? 0) * $rankValues[$rankIndex]
            : $rankValues[$rankIndex];

        return match ($rel->relationship_type) {
            'modifies_cooldown' => [$rawValue / 1000, 'seconds'],
            'modifies_charges' => [$rawValue, 'charges'],
            default => [null, null],
        };
    }

    /**
     * Resolves $spell's own base cooldown_seconds/charges/duration_seconds, falling back
     * independently (each field on its own — a spell can be missing one and not the other) —
     * first to a same-named sibling in the same patch, then (added 2026-08-17) to whatever
     * spell_id the description's own `$<id>d`/`$<id>s<n>` tokens explicitly reference. Same
     * sibling-recovery pattern as categorize()'s effect merge and findEffectByIndex() — added
     * 2026-08-10 after a real case: Rogue's Smoke Bomb reaches display via a PvP-talent-selected
     * spell_id (212182/359053) that carries no cooldown data at all, while a separate same-named
     * baseline record (76577) has the real "180" — same "one ability, split across multiple
     * spell_id records, only one carries the real number" shape already seen for Angelic
     * Bulwark/Anti-Magic Zone/Void Bolt's icon, just affecting the base cooldown/charges fields
     * this time instead of description/category/icon.
     *
     * The description-reference tier was added after a real, confirmed gap the name-matching
     * tier structurally can't catch: Axe Toss's displayed copy (id 10853, suffixed "(desc=
     * Command Demon Ability)") has null cooldown/duration, and its real data lives on a
     * DIFFERENTLY-named sibling (id 10815, "Axe Toss (desc=Special Ability)") — same-name
     * matching finds nothing, because the names genuinely differ. But Axe Toss's own
     * description text says "...for $89766d" — Blizzard's own explicit pointer to spell_id
     * 89766, which resolves to exactly that record. This is a *more* reliable signal than
     * name-matching (an authored reference, not a heuristic), so it's tried as an additional
     * fallback tier after the same-name pass — reusing resolveValueToken()'s own `$<id>d`/
     * `$<id>s<n>` regex shape and findSpellBySpellId(), not a new parsing mechanism.
     *
     * Never guesses a value — only borrows a real, non-null field from a sibling or an
     * explicitly-referenced record of the SAME ability (see findDescriptionReferencedSpells() for
     * why "same ability" matters — Ferocious Bite once wore Incarnation's 180s); a spell with
     * neither carrying either field stays exactly as unresolved as before.
     *
     * @return array{seconds: ?float, charges: ?int, duration: ?float}
     */
    private function resolveBaseCooldownCharges(Spell $spell): array
    {
        if (array_key_exists($spell->id, $this->baseCooldownChargesMemo)) {
            return $this->baseCooldownChargesMemo[$spell->id];
        }

        $siblings = Spell::where('name', $spell->name)
            ->where('patch_id', $spell->patch_id)
            ->where('id', '!=', $spell->id)
            ->get();

        return $this->baseCooldownChargesMemo[$spell->id] = $this->resolveBaseCooldownChargesFromSiblings($spell, $siblings);
    }

    /**
     * Bulk-primes resolveBaseCooldownCharges()'s memo for every spell in $spells in ONE query
     * per patch, instead of one query per spell as each is resolved individually later. Added
     * 2026-08-19 after direct profiling of a cold WowComps render (a spec with 175 display
     * entries): this exact per-spell sibling query was the single largest contributor, ~563 of
     * ~1800 total queries, to a 3.2s cold-cache render. The per-spell memoization above was
     * already correct — it just can't help when most of the ~175+ spells genuinely are each
     * being resolved for the first time in a request; the actual fix is fewer round trips, not
     * more caching. Reuses the exact same resolution logic via
     * resolveBaseCooldownChargesFromSiblings() — this only changes WHERE the sibling data comes
     * from (one bulk query grouped by name, vs. one query per spell), never the resolution
     * rules. Safe to call with any subset of spells (e.g. only the main display entries, not
     * their modifier spells) — anything not covered here simply falls back to
     * resolveBaseCooldownCharges()'s own per-spell query when first needed, same as before this
     * existed; already-memoized spells are skipped without a query.
     */
    public function preloadBaseCooldownCharges(Collection $spells): void
    {
        $pending = $spells->reject(fn (Spell $s) => array_key_exists($s->id, $this->baseCooldownChargesMemo));

        if ($pending->isEmpty()) {
            return;
        }

        foreach ($pending->groupBy('patch_id') as $patchId => $group) {
            $names = $group->pluck('name')->unique()->values();

            $byName = Spell::where('patch_id', $patchId)
                ->whereIn('name', $names)
                ->get()
                ->groupBy('name');

            foreach ($group as $spell) {
                if (array_key_exists($spell->id, $this->baseCooldownChargesMemo)) {
                    continue;
                }

                $siblings = ($byName[$spell->name] ?? collect())
                    ->reject(fn (Spell $s) => $s->id === $spell->id)
                    ->values();

                $this->baseCooldownChargesMemo[$spell->id] = $this->resolveBaseCooldownChargesFromSiblings($spell, $siblings);
            }
        }
    }

    /**
     * The actual seconds/charges/duration resolution rules, shared by both the per-spell path
     * (resolveBaseCooldownCharges()) and the bulk-preload path (preloadBaseCooldownCharges())
     * above — kept as one method so the two call sites can never drift into different behavior.
     *
     * @param  Collection<int, Spell>  $siblings  same-named, same-patch spells other than $spell itself
     * @return array{seconds: ?float, charges: ?int, duration: ?float}
     */
    private function resolveBaseCooldownChargesFromSiblings(Spell $spell, Collection $siblings): array
    {
        $seconds = $spell->cooldown_seconds !== null ? (float) $spell->cooldown_seconds : null;
        $charges = $spell->charges;
        $duration = $spell->duration_seconds !== null ? (float) $spell->duration_seconds : null;

        $applyCandidate = function (?Spell $candidate) use (&$seconds, &$charges, &$duration): void {
            if (! $candidate) {
                return;
            }
            if ($seconds === null && $candidate->cooldown_seconds !== null) {
                $seconds = (float) $candidate->cooldown_seconds;
            }
            if ($charges === null && $candidate->charges !== null) {
                $charges = $candidate->charges;
            }
            if ($duration === null && $candidate->duration_seconds !== null) {
                $duration = (float) $candidate->duration_seconds;
            }
        };

        if ($seconds === null || $charges === null || $duration === null) {
            foreach ($siblings as $sibling) {
                $applyCandidate($sibling);
                if ($seconds !== null && $charges !== null && $duration !== null) {
                    break;
                }
            }
        }

        if ($seconds === null || $charges === null || $duration === null) {
            foreach ($this->findDescriptionReferencedSpells($spell) as $referenced) {
                $applyCandidate($referenced);
                if ($seconds !== null && $charges !== null && $duration !== null) {
                    break;
                }
            }
        }

        return ['seconds' => $seconds, 'charges' => $charges, 'duration' => $duration];
    }

    /**
     * Every distinct record OF THE SAME ABILITY that $spell's own description references via a
     * `$<id>d` or `$<id>s<n>` token — Blizzard's pointer to another spell_id's duration or effect
     * value, the same token shape resolveValueToken() already parses for text substitution. Used
     * by resolveBaseCooldownCharges() as a scalar-field fallback. Order-preserving, deduplicated.
     *
     * SAME ABILITY = the same name once Blizzard's "(desc=…)" suffix is stripped, and that
     * restriction is load-bearing. The first version accepted any referenced spell, and a
     * description references OTHER abilities all the time — a talent's value in a conditional
     * ("$?a102543[${$s2*(1+$102543s3/100)}]"), a proc it triggers, the spell a passive modifies.
     * Reported 2026-09-15: Ferocious Bite showed a 180s cooldown in the guide builder. It has none;
     * its description mentions Incarnation: Avatar of Ashamane for the extra Energy it can spend,
     * and Incarnation's 180s was borrowed. Measured across the current patch before narrowing:
     * 119 cooldowns and 25 charge counts were being borrowed from a DIFFERENT ability (47 and 13
     * on abilities a user can see — Create Healthstone took Healthstone's 60s, Inner Peace took
     * Tranquility's 180s), against 8 cooldowns from genuinely the same ability. Every one of the
     * same-ability cases is the shape this fallback was built for: Axe Toss's displayed copy
     * ("Axe Toss (desc=Command Demon Ability)") pointing at the record carrying its real 30s
     * ("Axe Toss (desc=Special Ability)"), and likewise Master's Call, Lightning Lasso and the
     * weapon imbues.
     *
     * @return array<int, Spell>
     */
    private function findDescriptionReferencedSpells(Spell $spell): array
    {
        if (! $spell->description) {
            return [];
        }

        preg_match_all('/\$(\d+)(?:s\d+|d)\b/', $spell->description, $matches);

        $referenced = [];
        foreach (array_unique($matches[1]) as $externalSpellId) {
            $other = $this->findSpellBySpellId((int) $externalSpellId, $spell->patch_id);
            if ($other && $other->id !== $spell->id && $other->display_name === $spell->display_name) {
                $referenced[] = $other;
            }
        }

        return $referenced;
    }

    /**
     * Computes $spell's effective cooldown given which talents are actually selected —
     * $spell->cooldown_seconds (the base value, sibling-recovered via
     * resolveBaseCooldownCharges() when the spell's own copy has none) with every selected,
     * magnitude-bearing 'modifies_cooldown' modifier applied: flat seconds first, then percent
     * (the layering order validated by hand against a real in-game report in game-data.md's
     * Mind Blast worked example). Modifiers without a computable magnitude
     * (modifier_value/modifier_unit null — see SpellRelationship's docblock) still show up in
     * modifiersFor()'s 'named' list descriptively, they just don't change this number — never
     * guessed.
     *
     * @return array{seconds: ?float, base_seconds: ?float, applied: Collection}
     */
    public function effectiveCooldown(Spell $spell, ModuleGameBuild $build, Collection $selectedSpellIds, ?Collection $selectedRanks = null): array
    {
        $base = $this->resolveBaseCooldownCharges($spell)['seconds'];
        $result = $this->effectiveScalarValue($spell, $build, $selectedSpellIds, $base, 'modifies_cooldown', 'seconds', $selectedRanks);

        return ['seconds' => $result['value'], 'base_seconds' => $result['base'], 'applied' => $result['applied']];
    }

    /**
     * Blizzard's own single-value "Mechanic" classification (spells.mechanic, captured 2026-08-06
     * — see SpellDataFileParser) mapped to categorize()'s five buckets. Checked before the
     * effect-type regex fallback below since it's Blizzard's own authoritative tag, not an
     * inference from effect-type strings — found while investigating a real miscategorization:
     * Mind Control (a Priest Charm effect) showed as Offensive because its core mechanic effect
     * type is literally "Possess" (not recognized by the old regex), while its incidental "Modify
     * Damage Done%" side effect happened to match the Offensive pattern instead. Mind Control's
     * own record carries `Mechanic: Charm`, which this map resolves correctly with no regex
     * guessing at all.
     *
     * Built from a full survey of every distinct Mechanic value in the dataset (2026-08-06) —
     * not guessed. A few are genuine judgment calls, flagged here rather than hidden: 'Snare' and
     * 'Knockback' are movement-control tools used both offensively and defensively — filed under
     * Utility rather than Crowd Control (a snare/knockback isn't "hard" CC the way a stun/root/
     * fear is, and lumping every slow into the CC bucket would dilute it). 'Heal' is filed under
     * Defensive since every spell carrying this tag in practice is a self-preservation cooldown,
     * not a dedicated healer spell (this dataset has no distinct "Healing" bucket).
     *
     * @var array<string, string>
     */
    /**
     * A category for a spell whose own effects do not say it, keyed by EXTERNAL spell_id.
     * Gladiator's Medallion (the PvP trinket) is hand-written in data/spelldata/manual-spells.txt and
     * carries no effects. The rest (2026-12-30) are defensives the effects mislabel: they read as Other
     * because the effect is a dummy or one categorizeFromEffects() does not know (Nether Ward's Spell
     * Reflection), or as Offensive because they also change damage done.
     */
    private const CURATED_CATEGORY_BY_SPELL_ID = [
        336126 => 'Defensive', // Gladiator's Medallion
        3411 => 'Defensive',   // Intervene
        1160 => 'Defensive',   // Demoralizing Shout
        31821 => 'Defensive',  // Aura Mastery
        97462 => 'Defensive',  // Rallying Cry
        203720 => 'Defensive', // Demon Spikes
        212295 => 'Defensive', // Nether Ward
        342245 => 'Defensive', // Alter Time
        386208 => 'Defensive', // Defensive Stance
    ];

    private const MECHANIC_CATEGORY_MAP = [
        'Stun' => 'Crowd Control',
        'Root' => 'Crowd Control',
        'Silence' => 'Crowd Control',
        'Sleep' => 'Crowd Control',
        'Freeze' => 'Crowd Control',
        'Charm' => 'Crowd Control',
        'Incapacitate' => 'Crowd Control',
        'Disorient' => 'Crowd Control',
        'Sap' => 'Crowd Control',
        'Polymorph' => 'Crowd Control',
        'Horrify' => 'Crowd Control',
        'Banish' => 'Crowd Control',
        'Shackle' => 'Crowd Control',
        'Flee' => 'Crowd Control',
        'Turn' => 'Crowd Control',
        'Invulnerable' => 'Defensive',
        'Invulnerable 2' => 'Defensive',
        'Shield' => 'Defensive',
        'Heal' => 'Defensive',
        'Bleed' => 'Offensive',
        'Enrage' => 'Offensive',
        'Taunt' => 'Utility',
        'Interrupt' => 'Utility',
        'Distract' => 'Utility',
        'Knockback' => 'Utility',
        'Snare' => 'Utility',
        // 2026-11-23, for WoW Forever's Disarm (mechanic 3): retail's Disarm reaches Crowd Control by
        // its curated dr_category, and no retail spell's data names this mechanic, so retail is unchanged.
        'Disarm' => 'Crowd Control',
    ];

    /**
     * Blizzard's internal numeric mechanic-id enum, as seen in a "Mechanic Immunity" effect's
     * `misc_value` (see the 2026-09-02 migration on spell_effects and SpellDataFileParser's
     * "Misc Value" capture). Deliberately a PARTIAL map — only codes actually cross-validated
     * against a real spell's own description text are included; every other code renders as an
     * honest "Unknown mechanic (code N)" via ccImmunityGrantedBy() below rather than trusting an
     * unverified guess at the full enum. Verified codes, each checked against a real spell whose
     * own tooltip states the effect in plain English:
     *   5  = Fear        — Berserker Rage: "immunity to Fear, Sap, and some Incapacitate effects"
     *   9  = Silence      — Unending Resolve: "immunity to interrupt, silence, and pushback effects"
     *   12 = Stun         — Icebound Fortitude: "granting immunity to Stun effects"
     *   14 = Incapacitate — Berserker Rage (see above)
     *   26 = Interrupt    — Unending Resolve (see above)
     *   30 = Sapped       — Berserker Rage (see above, "Sap" specifically — a narrower Incapacitate
     *                       subtype used only by Rogue's Sap)
     * Codes 23 ("Turned") and others appear in the raw data (e.g. also on Berserker Rage) but
     * were not independently confirmed against a second, unambiguous source — left unmapped.
     *
     * @var array<int, string>
     */
    private const MECHANIC_IMMUNITY_CODE_MAP = [
        5 => 'Fear',
        9 => 'Silence',
        12 => 'Stun',
        14 => 'Incapacitate',
        26 => 'Interrupt',
        30 => 'Sap',
    ];

    /**
     * Every CC-mechanic-type this spell's own effects grant immunity to, once active — reads
     * $spell->effects (must be eager-loaded by the caller) for any 'Mechanic Immunity' effect
     * and maps its misc_value through MECHANIC_IMMUNITY_CODE_MAP above. Distinct from
     * spells.usable_while_cc (which answers "can this be CAST while already under CC X" — a
     * separate Attribute-flag-derived fact, see SpellDataFileParser) — this answers "does
     * casting this GRANT immunity to CC X for its duration." A spell can have either, both, or
     * neither; they are not the same fact. An unmapped misc_value renders as an honest
     * "Unknown mechanic (code N)" string rather than being silently dropped, so a gap in
     * MECHANIC_IMMUNITY_CODE_MAP's coverage is visible rather than invisible.
     *
     * @return Collection<int, string>
     */
    public function ccImmunityGrantedBy(Spell $spell): Collection
    {
        return $spell->effects
            ->filter(fn ($e) => $e->type === 'Mechanic Immunity' && $e->misc_value !== null)
            ->map(fn ($e) => self::MECHANIC_IMMUNITY_CODE_MAP[$e->misc_value] ?? "Unknown mechanic (code {$e->misc_value})")
            ->unique()
            ->values();
    }

    /**
     * The real mechanic names MECHANIC_IMMUNITY_CODE_MAP can produce — the single vocabulary any
     * curated immunity override has to be written in, so the two sources union cleanly with no
     * translation layer between them.
     *
     * Exposed so ImportSpellData can validate data/spelldata/cc-immunity-overrides.txt against
     * this map rather than keeping a second hand-copied list that could silently drift from it.
     *
     * @return array<int, string>
     */
    public static function immunityMechanicNames(): array
    {
        return array_values(self::MECHANIC_IMMUNITY_CODE_MAP);
    }

    /**
     * The valid spell-school names, as they appear in spell_effects.affected_schools. Used to
     * validate data/spelldata/school-immunity-overrides.txt at import so a typo can never be
     * stored as a school nothing will ever match.
     *
     * `All` is deliberately absent: it is a wildcard the effect data uses, not a school, and
     * grantedSchoolImmunityFor() already treats it as "everything". A curator stating a real
     * all-schools immunity should list the schools, or leave the line out and let the effect data
     * say it.
     *
     * @return array<int, string>
     */
    public static function immunitySchoolNames(): array
    {
        return ['Physical', 'Holy', 'Fire', 'Nature', 'Frost', 'Shadow', 'Arcane'];
    }

    /**
     * Everything this spell grants immunity to: its own 'Mechanic Immunity' effects UNION any
     * hand-curated override.
     *
     * The union is the whole point — the two sources answer the same question for disjoint sets
     * of spells. Effects cover normal abilities; the override covers the 220 of 250 PvP talents
     * that have no effect rows at all and no structured source anywhere (measured 2026-09-07; see
     * the 2026_09_07 migration docblock). A spell can legitimately have both, so neither replaces
     * the other.
     *
     * Deliberately NOT gated on cc_immunity_gating_spell_id. What a spell CAN grant is a
     * build-independent fact about the spell, which is what makes materializing it correct and
     * what spell_counters is built on; whether a given viewer has the gating talent is a
     * display-time question, answered separately by SpellProfile against the active build.
     *
     * @return Collection<int, string>
     */
    public function ccImmunityFor(Spell $spell): Collection
    {
        // toBase() is load-bearing, not tidying: ccImmunityGrantedBy() maps off $spell->effects,
        // so it hands back an ELOQUENT Collection that happens to hold strings, and
        // Eloquent\Collection::merge() calls getKey() on every incoming item — it throws outright
        // on a plain array of mechanic names. Demoting to a base collection first is what makes
        // the union legal.
        return $this->ccImmunityGrantedBy($spell)
            ->toBase()
            ->merge($spell->grants_cc_immunity_override ?? [])
            ->unique()
            ->values();
    }

    /**
     * True when this spell's own effects grant School Immunity covering $school (e.g. "Physical",
     * "Shadow") — a real, DIFFERENT immunity mechanism from ccImmunityGrantedBy()'s Mechanic
     * Immunity, added 2026-09-04 after a real report: Cloak of Shadows/Divine Shield/Blessing of
     * Protection all use School Immunity, and none of them were showing up as counters to a
     * Physical-school Stun like Kidney Shot because this effect's own payload (which schools it
     * covers) was never captured at all — see the 2026_09_04 migration on spell_effects.
     *
     * Deliberately keyed off the CC spell's own `school` column, not dr_category — unlike the
     * Mechanic Immunity correspondence (which needed a hand-verified per-category mapping, see
     * DR_CATEGORY_TO_IMMUNITY_MECHANIC in ClaudesCounters), School Immunity applies uniformly to
     * ANY CC spell with a real school value, since "Affected School(s)" is a literal school-name
     * match — no judgment call, no guessed correspondence needed.
     *
     * "All" is matched for every non-null school (a spell with no school data can't be matched
     * against anything, honestly). A specific school list (e.g. "Arcane, Fire, Frost, Holy,
     * Nature, Shadow") is matched via substring containment against $school.
     *
     * Falls back to a same-name, same-patch sibling when the spell's own effects come back empty
     * — the same "one real ability split across multiple internal spell_id records" pattern
     * already handled elsewhere in this service (findEffectByIndex(), categorize()'s sibling
     * merge). Confirmed real for Cloak of Shadows specifically: the player-cast, talent-linked
     * copy (31224) has no School Immunity effect of its own at all — it fires a "Trigger Spell"
     * pointing at a separate hidden aura record (35729) that carries the real immunity effects.
     */
    public function grantsSchoolImmunityFor(Spell $spell, ?string $school): bool
    {
        if ($school === null) {
            return false;
        }

        $granted = $this->grantedSchoolImmunityFor($spell);

        if ($granted === null || $granted === '') {
            return false;
        }

        return $granted === 'All' || str_contains($granted, $school);
    }

    /**
     * The schools this spell really grants immunity to, as an "Affected School(s)"-shaped string
     * ('All', or a comma-separated list), or null when it grants none.
     *
     * THE SINGLE SOURCE OF TRUTH for that question. It used to be answered by three separate
     * implementations — this class's own effect+sibling scan, plus a private
     * resolveGrantedSchoolImmunity() duplicated verbatim into BOTH ImportSpellData and
     * RebuildSpellCounters — which is exactly the drift risk this codebase keeps having to clean
     * up. Both commands now delegate here (2026-09-09), so the column they materialize and the
     * answer the counter indexer acts on cannot disagree.
     *
     * Resolution order:
     *   1. spells.school_immunity_override — hand-curated, REPLACES the derived answer outright.
     *      An empty string means a curator explicitly said "no school immunity at all", which is
     *      why the null-vs-empty distinction is preserved rather than collapsed.
     *   2. the spell's own School Immunity effects.
     *   3. a same-named sibling's — the standard recovery here, needed because the pressable copy
     *      of an ability often carries none of its own (Cloak of Shadows' castable 31224 triggers
     *      hidden aura 35729, which is where the effects live).
     *
     * Step 1 exists because step 3 is indiscriminate: it inherits ALL of a sibling's school
     * immunity effects, including ones that are implementation artifacts rather than defensive
     * windows. See the 2026_09_09 migration docblock for the measured Cloak of Shadows case.
     */
    public function grantedSchoolImmunityFor(Spell $spell): ?string
    {
        if ($spell->school_immunity_override !== null) {
            return $spell->school_immunity_override;
        }

        $fromOwn = $this->mergeSchoolImmunityEffects($spell->effects);

        if ($fromOwn !== null) {
            return $fromOwn;
        }

        $siblingEffects = Spell::where('name', $spell->name)
            ->where('patch_id', $spell->patch_id)
            ->where('id', '!=', $spell->id)
            ->with('effects')
            ->get()
            ->flatMap(fn (Spell $s) => $s->effects);

        return $this->mergeSchoolImmunityEffects($siblingEffects);
    }

    /**
     * Merge every School Immunity effect in a set into ONE "Affected School(s)" string.
     *
     * Merging, not first-match, is load-bearing: a spell routinely splits its immunity across
     * several effects because Blizzard's school mask is per-effect. Ice Block carries `Physical`
     * AND `All`; Divine Shield carries `All` AND the six magic schools; Cloak of Shadows'
     * hidden aura carries the six magic schools AND `Physical`. Reading only the first would
     * make Ice Block immune to physical damage alone — silently wrong, and wrong in a direction
     * nothing would flag.
     *
     * @param  Collection<int, mixed>  $effects
     */
    private function mergeSchoolImmunityEffects(Collection $effects): ?string
    {
        $relevant = $effects->filter(
            fn ($e) => $e->type === 'School Immunity' && $e->affected_schools !== null
        );

        if ($relevant->isEmpty()) {
            return null;
        }

        if ($relevant->contains(fn ($e) => $e->affected_schools === 'All')) {
            return 'All';
        }

        return $relevant
            ->flatMap(fn ($e) => array_map('trim', explode(',', $e->affected_schools)))
            ->filter()
            ->unique()
            ->values()
            ->implode(', ');
    }

    /**
     * Best-effort display grouping (Crowd Control / Defensive / Utility / Offensive / Other) for
     * the Spells table — added 2026-08-02, purely a view-layer heuristic over each spell's
     * already-captured `spell_effects.type` strings ($spell->effects must be eager-loaded by the
     * caller). No new data, no parser changes, nothing written anywhere.
     *
     * Deliberately NOT authoritative — spot-checked against real spells before shipping (same
     * "verify before trusting" posture as everywhere else in this codebase) and several
     * multi-purpose spells genuinely don't fit one bucket cleanly: Avatar carries both a damage%
     * buff and a damage-taken% reduction; Fade mixes a threat-drop (Utility) with a damage-taken%
     * dip. Checked in priority order below — the first matching bucket wins — CC first since a
     * Stun/Fear/Root effect is the least ambiguous signal available, Other last as the catch-all
     * for anything that doesn't match any keyword (a passive/proc-only spell, mostly).
     *
     * Two layers, added 2026-08-06: `spells.mechanic` (MECHANIC_CATEGORY_MAP above) is checked
     * first when present — Blizzard's own tag, more reliable than inferring from effect-type
     * strings. When absent or unmapped, falls through to the original effect-type regex — and,
     * if that alone comes back 'Other', to the SAME same-named-sibling recovery
     * findEffectByIndex() already uses elsewhere in this file. Found via a real case: Anti-Magic
     * Zone is split across two spell_id records (the talent-tree entry, whose only effect is
     * "Create Area Trigger" — no categorizable signal at all — and a separate baseline record
     * that carries the real "Absorb Damage" effect, with its own description pointing back at
     * the talent entry via `$@spelldesc`). Neither record has a Mechanic tag, so only the sibling
     * merge closes this one — without it, the talent-tree entry (the one actually selected by a
     * build, and therefore the one actually rendered) permanently reads as 'Other' regardless of
     * what the ability actually does.
     *
     * Sibling merge hardened 2026-08-08 after a real misfire: Breath of Sindragosa's own record
     * has no categorizable effect at all (just Trigger Spell/Periodic Trigger Spell — it's a
     * wrapper that ticks a separate damage spell), so it fell through to sibling recovery across
     * its 9 same-named internal records. That pool correctly contains the real
     * "School Damage: frost" effect — but it ALSO contains a "Direct Heal, Base Value: 1,
     * Target: Self" effect on a different sibling (spell_id 155168, referenced by real talents
     * like "A Feast of Souls" — real data, though its actual connection to Breath of Sindragosa
     * itself is unconfirmed; the real in-game tooltip has no self-heal at all, so 155168 sharing
     * this display name may just be a coincidental internal-record collision, the same pattern
     * already seen elsewhere in this file for Divine Star/Penance). Whichever it is, a
     * `Base Value: 1` effect isn't meaningful gameplay signal either way, and because Defensive
     * is checked before Offensive in the match arms below, it silently overrode the real damage
     * signal, showing the DK's biggest offensive channel as "Defensive". Fixed by
     * categorizeFromEffects() below now receiving full SpellEffect objects (not bare type
     * strings) so it can filter out exactly this shape (a Direct/Periodic Heal whose own
     * base_value and scaled_value are both <= 1, AND has no sp_coefficient) before building the
     * match string — scoped narrowly to healing effects specifically, since that's the only
     * confirmed case of this failure mode; not a general "ignore small numbers" rule. The
     * sp_coefficient check is required, not optional — a first version of this fix rejected on
     * base_value/scaled_value alone and broke Swiftmend/Wild Growth/Riptide, whose real heal
     * effects also show base_value=0/scaled_value=0 (the normal signature of a real SP-scaled
     * effect, see resolveDescription()'s SP Coefficient work — the actual magnitude lives in
     * sp_coefficient, not these two flat fields, for exactly these kinds of spells). Confirmed
     * directly: Swiftmend/Wild Growth/Riptide all carry a real, nonzero sp_coefficient (10.37,
     * 0.36, 4.80); Breath of Sindragosa's bookkeeping effect has sp_coefficient = NULL. Requiring
     * "no sp_coefficient either" is what correctly separates the two cases.
     *
     * 'Mobility' added 2026-09-01 — carved out of what used to be part of 'Utility' (see
     * categorizeFromEffects()'s docblock: Blink/Sprint/Heroic Leap-type effects previously
     * bucketed identically to Kick/Dispel Magic under one label). Same "curated flag outranks
     * inference" precedent as is_interrupt above.
     *
     * @return string One of: 'Crowd Control', 'Defensive', 'Utility', 'Mobility', 'Offensive', 'Other'
     */
    public function categorize(Spell $spell): string
    {
        if (array_key_exists($spell->id, $this->categorizeMemo)) {
            return $this->categorizeMemo[$spell->id];
        }

        $ownCategory = $this->categorizeFromOwnEffects($spell);

        if ($ownCategory !== null) {
            return $this->categorizeMemo[$spell->id] = $ownCategory;
        }

        $siblingEffects = Spell::where('name', $spell->name)
            ->where('patch_id', $spell->patch_id)
            ->where('id', '!=', $spell->id)
            ->with('effects')
            ->get()
            ->flatMap(fn (Spell $sibling) => $sibling->effects);

        return $this->categorizeMemo[$spell->id] = ($siblingEffects->isEmpty() ? 'Other' : $this->categorizeFromEffects($siblingEffects));
    }

    /**
     * The query-free half of categorize() — mechanic map + the spell's own (already eager-
     * loaded) effects, no DB access. Returns null when both come back 'Other', meaning the
     * caller needs the sibling-effects query to possibly upgrade it. Split out so
     * preloadCategorize() below can find which spells actually need that query WITHOUT calling
     * categorize() itself for each one first (which would just run the very queries this exists
     * to batch away).
     *
     * Public since 2026-11-23 so WoW Forever's abilities (`forever:abilities`, built from that
     * game's own tables, never stored as Spell rows) are sorted by exactly these rules.
     */
    public function categorizeFromOwnEffects(Spell $spell): ?string
    {
        // Curated, verified columns outrank any effect-string inference (added 2026-08-28 after
        // a full RMP-spell audit found categorize() never consulted them). dr_category is
        // hand-curated per spell (cc-synergies-overrides.txt) — a spell that has one IS crowd
        // control no matter what incidental damage/other effects it also carries. Real misfires
        // this fixes: Dragon's Breath (School Damage + Disorient) read as Offensive; Dismantle
        // (Disarm — its own effects are just a Dummy) read as Other.
        //
        // 'Slow' is deliberately excluded: it's the softest DR category (a snare, not hard CC),
        // and several damage nukes carry a slow/root-on-impact rider whose point is still the
        // damage — Glacial Spike is Offensive, not Crowd Control. Same judgment
        // MECHANIC_CATEGORY_MAP already applies to 'Snare'/'Knockback' mechanics. A pure slow
        // with no damage signal falls through to the effect check below.
        if (isset(self::CURATED_CATEGORY_BY_SPELL_ID[$spell->spell_id])) {
            return self::CURATED_CATEGORY_BY_SPELL_ID[$spell->spell_id];
        }

        if ($spell->dr_category !== null && $spell->dr_category !== 'Slow') {
            return 'Crowd Control';
        }

        if ($spell->is_interrupt) {
            return 'Utility';
        }

        // Curated $is_mobility outranks the effect-signal split below for the same reason
        // is_interrupt does — a hand-verified flag beats inference. Checked before the mechanic
        // map too: a mobility spell can incidentally carry a Snare/Root mechanic tag on itself
        // (e.g. a leap that also snares on landing) and this must not lose to that.
        if ($spell->is_mobility) {
            return 'Mobility';
        }

        if ($spell->mechanic !== null && isset(self::MECHANIC_CATEGORY_MAP[$spell->mechanic])) {
            return self::MECHANIC_CATEGORY_MAP[$spell->mechanic];
        }

        $category = $this->categorizeFromEffects($spell->effects);

        return $category !== 'Other' ? $category : null;
    }

    /**
     * Bulk-primes categorize()'s memo for every spell in $spells whose OWN effects don't already
     * resolve to a real category (i.e. would otherwise fall through to the per-spell sibling
     * query in categorize()) — one query per patch instead of one per such spell. Added
     * 2026-08-19 alongside preloadBaseCooldownCharges()/ArenaLogService::preloadPrioritySpells(),
     * after profiling found this was the largest single remaining cost once those two were fixed
     * (~386 of ~1477 total queries in a cold WowComps render). categorize() had no memoization
     * at all before this — added here too, so a modifier spell shared across several main
     * entries is only ever categorized once per request either way.
     */
    public function preloadCategorize(Collection $spells): void
    {
        $pending = $spells->filter(function (Spell $spell) {
            if (array_key_exists($spell->id, $this->categorizeMemo)) {
                return false;
            }

            $ownCategory = $this->categorizeFromOwnEffects($spell);

            if ($ownCategory !== null) {
                $this->categorizeMemo[$spell->id] = $ownCategory;

                return false;
            }

            return true;
        });

        if ($pending->isEmpty()) {
            return;
        }

        foreach ($pending->groupBy('patch_id') as $patchId => $group) {
            $names = $group->pluck('name')->unique()->values();

            $byName = Spell::where('patch_id', $patchId)
                ->whereIn('name', $names)
                ->with('effects')
                ->get()
                ->groupBy('name');

            foreach ($group as $spell) {
                $siblingEffects = ($byName[$spell->name] ?? collect())
                    ->reject(fn (Spell $s) => $s->id === $spell->id)
                    ->flatMap(fn (Spell $sibling) => $sibling->effects);

                $this->categorizeMemo[$spell->id] = $siblingEffects->isEmpty() ? 'Other' : $this->categorizeFromEffects($siblingEffects);
            }
        }
    }

    /**
     * @param  \Illuminate\Support\Collection<int, SpellEffect>  $effects
     *
     * Defensive/Utility patterns extended 2026-08-06 after surveying every currently-selected
     * *active* ability (has a cooldown or charges — i.e. actually shows under "Active Abilities",
     * not "Buffs & Passives") still falling into 'Other': 86 of 2,485. Two real, clean clusters
     * found, both added below — 'Interrupt Cast' (7 confirmed real interrupts: Mind Freeze,
     * Quell, Counter Shot, Muzzle, Spear Hand Strike, Rebuke, Wind Shear, none previously
     * recognized) and healing/armor effect types (Direct Heal/Periodic Heal/Heal Max Health%/
     * Modify Armor — Swiftmend, Wild Growth, Lay on Hands, Riptide, Power Word: Radiance, etc.),
     * filed under Defensive for the same reason MECHANIC_CATEGORY_MAP's 'Heal' entry already is
     * (this dataset has no distinct "Healing" bucket, and every one of these in practice is a
     * self/ally-preservation cooldown). The remaining ~79 "Other" active abilities after this
     * pass are overwhelmingly summons (Summon Guardian/Pet — genuinely ambiguous, could be
     * offensive, defensive, or utility depending on the specific pet) and generic stat/haste/
     * cooldown-modifier cooldowns (Trueshot, Power Infusion, Nature's Swiftness) whose own effect
     * types don't say enough to safely guess a bucket — left as 'Other' rather than force a
     * confident-looking label onto a genuinely ambiguous case.
     *
     * Offensive pattern extended 2026-08-08: Trueshot (crit chance/damage cooldown) was exactly
     * this kind of "Other" case — its effects are all Modify Critical Strike%/Add Percent
     * Modifier: Spell Critical Bonus Multiplier, none of which matched the old pattern
     * (School Damage%/Damage Done%/Energize). A pure crit-chance-and-damage cooldown is
     * unambiguously offensive (a DPS increase, nothing else), so "Critical Strike%"/"Critical
     * Bonus" were added rather than left as an unresolved "Other" alongside the genuinely
     * ambiguous summon/generic-stat cases.
     */
    public function categorizeFromEffects(Collection $effects): string
    {
        $meaningfulTypes = $effects
            ->reject(function (SpellEffect $effect) {
                $isHealType = str_contains((string) $effect->type, 'Direct Heal') || str_contains((string) $effect->type, 'Periodic Heal');

                if ($isHealType
                    && (float) ($effect->base_value ?? 0) <= 1
                    && (float) ($effect->scaled_value ?? 0) <= 1
                    && $effect->sp_coefficient === null) {
                    return true;
                }

                // A zero-magnitude "Increase Speed%" effect is a real, common shape: a
                // defensive/utility ability that also has a purely talent-conditional movement
                // bonus riding on it, base 0 unless that specific (often rare) talent is known —
                // e.g. Barkskin's own Increase Speed% effect is 0/0 by default, only becoming
                // real when the "Flower Walk" talent is selected (confirmed directly in the raw
                // data — "Modified By: Flower Walk"). Unlike a genuine movement ability (Stampeding
                // Roar, base_value 60, no talent gate needed to matter), this contributes nothing
                // for the vast majority of viewers, so it must not out-rank Barkskin's own real,
                // unconditional Damage Taken% effect in categorizeFromEffects()'s priority match
                // below — found 2026-09-03 via a real report (Barkskin showing "Mobility" instead
                // of "Defensive" for Balance Druid). `modified_by` itself isn't persisted onto
                // spell_effects (only used transiently to build spell_relationships at import
                // time), so a bare zero-magnitude check is the available signal — safe here
                // specifically because a real, always-on speed boost never legitimately sits at a
                // flat 0 (confirmed against Stampeding Roar/Sprint-shaped abilities).
                $isInertSpeedBoost = str_contains((string) $effect->type, 'Increase Speed%')
                    && (float) ($effect->base_value ?? 0) === 0.0
                    && (float) ($effect->scaled_value ?? 0) === 0.0;

                return $isInertSpeedBoost;
            })
            ->pluck('type');

        $joined = $meaningfulTypes->implode(' | ');

        // Reworked 2026-08-28 from an ordered first-match `match` to explicit signal detection.
        // The old order tested CC-string, then Defensive, then Utility, all BEFORE Offensive, so
        // any hybrid spell whose point is damage but which also carried a small heal / threat-drop
        // / resource gain / stun-on-impact rider got mislabelled: Penance & Ultimate Penitence ->
        // Defensive (incidental heal effect); Shadow Dance -> Utility (a "Spell Direct Amount +%"
        // damage amp lost to an incidental Threat Reduction); Vanish -> Offensive (an incidental
        // combo-point Energize); Metamorphosis / Heroic Leap -> Crowd Control (a stun-on-landing
        // sibling effect). Now: real damage output or an unambiguous damage amp wins over every
        // co-occurring signal — so an uncurated CC-effect string only ever classifies as CC when
        // the spell isn't primarily a damage press (a real hard-CC spell almost always has a
        // hand-curated dr_category, which categorizeFromOwnEffects() already resolved above this).
        // A plain teleport wins over its own incidental mechanic-immunity (Blink/Shimmer/Heroic
        // Leap). `Energize` and `Threat Reduction`/`Aggro` are dropped entirely — a resource gain
        // or a threat drop is never itself the point of a cooldown.
        // `Weapon Damage` since 2026-11-23: the old `Weapon % Damage` matched no type the data has
        // ("Weapon Damage% (31)", "Weapon Damage (17)", "Normalized Weapon Damage (121)"), so a strike
        // with only weapon damage read as Other (retail's Auto Shot, Warbreaker, Windlash; in WoW
        // Forever, Sinister Strike and Heroic Strike). Retail's stored category follows at the next import.
        $dealsDamage = (bool) preg_match('/School Damage|Periodic Damage|Weapon Damage|Damage Done%/i', $joined);
        $ampsDamage = (bool) preg_match('/Auto Attack Speed%|Modify All Haste%|Critical Strike%|Critical Bonus|Empower/i', $joined);
        $hasCcString = (bool) preg_match('/Stun|Fear|Root|Silence|Incapacitate|Disorient|Charm|Polymorph|Freeze|Sleep|Horror|Confuse|Possess|Banish/i', $joined);
        // Split out of $utility 2026-09-01 (own bucket, previously folded into 'Utility' below —
        // meant Blink/Sprint/Heroic Leap showed under the same header as Kick/Dispel Magic, with
        // no way to tell "escape/reposition" tools apart from "interrupt/dispel" tools). Own-
        // effect self-mobility signal only — gap-closers/escapes both count (a Leap toward a
        // target and a Leap away from one are the same effect-string shape; direction isn't
        // knowable from effect data alone, and per direct instruction both count anyway).
        $isMobility = (bool) preg_match('/\bLeap\b|Teleport|Jump Charge|Increase Speed%/i', $joined);
        $defends = (bool) preg_match('/Damage Taken%|Absorb|Immunity|Sanctuary|Block%|Parry%|Dodge%|Damage Reduction|Direct Heal|Periodic Heal|Heal Max Health%|Modify Armor/i', $joined);
        $utility = (bool) preg_match('/Dispel|Interrupt Cast|Redirect Threat/i', $joined);

        return match (true) {
            $dealsDamage || $ampsDamage => 'Offensive',
            $hasCcString => 'Crowd Control',
            $isMobility => 'Mobility',
            $defends => 'Defensive',
            $utility => 'Utility',
            default => 'Other',
        };
    }

    /**
     * The charge-count counterpart to effectiveCooldown(), added 2026-08-01 alongside
     * ImportSpellData's modifies_charges split (see game-data.md and SpellRelationship's
     * docblock) — $spell->charges (the base value) with every selected, magnitude-bearing
     * 'modifies_charges' modifier applied (e.g. Protector of the Frail granting Pain Suppression
     * +1 charge). Same "flag, don't guess" posture: a modifier with no computable magnitude still
     * shows up in modifiersFor()'s 'named' list descriptively without changing this number.
     *
     * @return array{charges: ?int, base_charges: ?int, applied: Collection}
     */
    public function effectiveCharges(Spell $spell, ModuleGameBuild $build, Collection $selectedSpellIds, ?Collection $selectedRanks = null): array
    {
        $resolvedCharges = $this->resolveBaseCooldownCharges($spell)['charges'];
        $base = $resolvedCharges !== null ? (float) $resolvedCharges : null;
        $result = $this->effectiveScalarValue($spell, $build, $selectedSpellIds, $base, 'modifies_charges', 'charges', $selectedRanks);

        return [
            'charges' => $result['value'] !== null ? (int) round($result['value']) : null,
            'base_charges' => $resolvedCharges,
            'applied' => $result['applied'],
        ];
    }

    /**
     * Defensive shape check run on a `wow_spell_references:*` payload before WowComps/
     * SpellExplorer trust a cached copy — second layer of protection alongside
     * TalentSelectionService::deployedCodeFingerprint()'s automatic cache-busting, added
     * 2026-08-31 after the real "Undefined array key 'cooldown'" production incident (see
     * DEPLOY.md). The fingerprint fix addresses the actual root cause (stale bytecode writing
     * a bad entry); this is the backstop for anything else that could still produce a
     * malformed entry (a crashed write mid-flight, a future shape change nobody remembered to
     * account for, manual Redis tampering) — an entry that fails this check is treated as a
     * cache miss and recomputed, so a viewer sees a slightly slower page load instead of a 500.
     *
     * Deliberately narrow: only checks for the exact failure this codebase has actually hit
     * (a top-level entry missing its own 'cooldown'/'charges' keys), not a full schema
     * validation — a broader check would need updating every time this shape legitimately
     * grows a new field, which risks becoming exactly the kind of forgotten-maintenance trap
     * this exists to guard against. Wrapped in try/catch so a payload weird enough to confuse
     * the validator itself is treated as invalid rather than crashing here instead of in the
     * blade.
     *
     * $requireEnrichedModifiers additionally checks that every modifier in the 'named'/
     * 'baseline' buckets has its OWN 'cooldown' key — true for WowComps (its private
     * enrichModifiers() adds this so the "Modifies / Enhances" accordion can show a modifier's
     * own effective cooldown; the real 2026-08-28 incident was specifically this key going
     * missing) but NOT for SpellExplorer, whose cached modifiers array is the raw
     * ModuleSpellReferenceService::modifiersFor() shape ({spell, relationship_type,
     * modifier_value, modifier_unit} only, by design — SpellExplorer's own modal reads a
     * spell's cooldown fresh via SpellDetailModal, never from this cached array). Passing
     * true for SpellExplorer's cache would make every entry fail validation permanently,
     * silently defeating its cache rather than protecting it.
     */
    public function spellReferencesCacheIsValid(mixed $value, bool $requireEnrichedModifiers = false): bool
    {
        if (! is_array($value)) {
            return false;
        }

        try {
            foreach ($value as $entry) {
                // A SpellProfile carries cooldown/charges by construction — its constructor is
                // the only way to make one and the fields are declared, so there is no "wrong
                // shape" variant to defend against. Checked explicitly because the plain
                // is_array() test below is false for an object: without this, every cached entry
                // written after the 2026-09-06 consolidation would be judged invalid and silently
                // recomputed on every request. That is a performance cliff, not a crash, so it
                // would not have surfaced as an error anywhere.
                if ($entry instanceof \App\Support\SpellProfile) {
                    if (! $requireEnrichedModifiers) {
                        continue;
                    }

                    if (! $this->modifiersAreEnriched($entry['modifiers'] ?? null)) {
                        return false;
                    }

                    continue;
                }

                if (! is_array($entry) || ! array_key_exists('cooldown', $entry) || ! array_key_exists('charges', $entry)) {
                    return false;
                }

                if (! $requireEnrichedModifiers) {
                    continue;
                }

                if (! $this->modifiersAreEnriched($entry['modifiers'] ?? null)) {
                    return false;
                }
            }
        } catch (\Throwable) {
            return false;
        }

        return true;
    }

    /** True when every named/baseline modifier carries the enriched 'cooldown' key. */
    private function modifiersAreEnriched(mixed $modifiers): bool
    {
        foreach (['named', 'baseline'] as $bucket) {
            $bucketModifiers = $modifiers[$bucket] ?? null;

            if ($bucketModifiers === null) {
                continue;
            }

            foreach ($bucketModifiers as $mod) {
                if (! is_array($mod) || ! array_key_exists('cooldown', $mod)) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Shared implementation behind effectiveCooldown()/effectiveCharges() — both are the same
     * shape (start from a spell's base value for one scalar field, apply every selected,
     * magnitude-bearing modifier of one relationship_type: flat unit first, then percent) and
     * previously existed only as effectiveCooldown(), copy-pasted rather than generalized. Only
     * two relationship_types currently ever carry a magnitude (see SpellRelationship's docblock),
     * so the percent branch is presently inert for 'modifies_charges' — kept for whenever a
     * percent-based charge-rate conversion (e.g. 'modifies_charge_rate') is eventually verified
     * and threaded through, so that case doesn't need a third copy-pasted method.
     *
     * @return array{value: ?float, base: ?float, applied: Collection}
     */
    private function effectiveScalarValue(
        Spell $spell,
        ModuleGameBuild $build,
        Collection $selectedSpellIds,
        ?float $base,
        string $relationshipType,
        string $flatUnit,
        ?Collection $selectedRanks = null
    ): array {
        if ($base === null || $selectedSpellIds->isEmpty()) {
            return ['value' => $base, 'base' => $base, 'applied' => collect()];
        }

        $modifiers = $this->modifiersFor($spell, $build, $selectedSpellIds, $selectedRanks);

        // Fixed 2026-08-02: this used to read only ['named'], silently excluding
        // ['baseline'] — the generic always-on class/spec identity passives (e.g. "Discipline
        // Priest"). That's backwards: 'baseline' entries apply unconditionally (no talent
        // selection needed — you have them by virtue of being that spec), which makes them the
        // *safest* category to include, not the one to drop. Confirmed on Mind Blast: its
        // Discipline-only cooldown override (+19s, "Modify Recharge Time (Category)" on the
        // always-on Discipline Priest passive) never reached this sum, so effectiveCooldown()
        // returned the spell's raw 9s base — the number every viewer of the Discipline Priest
        // Oracle module was actually shown — even though 28s (9 base + 19 baseline) is correct.
        // The relationship_type/modifier_unit filter below is unchanged and applies identically
        // to both buckets, so this doesn't relax which modifiers can contribute — only where
        // they're allowed to come from.
        $named = $modifiers['named']->merge($modifiers['baseline'])
            ->filter(fn (array $entry) => $entry['relationship_type'] === $relationshipType
                && $entry['modifier_value'] !== null && $entry['modifier_unit'] !== null);

        $value = $base;

        foreach ($named->where('modifier_unit', $flatUnit) as $entry) {
            $value += (float) $entry['modifier_value'];
        }

        foreach ($named->where('modifier_unit', 'percent') as $entry) {
            $value *= 1 + ((float) $entry['modifier_value'] / 100);
        }

        return [
            'value' => max($value, 0.0),
            'base' => $base,
            'applied' => $named->values(),
        ];
    }

    /**
     * Stricter than buildKitSpellIds()'s general membership test — see modifiersFor()'s
     * docblock for why. True only when the spell is an actual talent pick in one of the given
     * trees, or its availability is explicitly tagged to this class/spec (not the ambiguous
     * class-wide-with-no-spec-qualifier fallback). Takes class/spec ids directly (rather than a
     * ModuleGameBuild) since 2026-07-27 — the caller resolves the right context per spell via
     * resolveKitContext(), which may differ from the module's own build for an opponent-class
     * spell.
     *
     * @param  array<int, int>  $treeIds
     */
    /**
     * Bulk-preloaded 2026-09-01 (see the two helpers below) — this used to run two fresh
     * `->exists()` queries per NEW candidate spell (a talent-pick check, a class-availability
     * check), which the existing per-(spell,context) memo above only saves on a REPEAT
     * candidate. Profiled directly: 549 spell_class_availability + 483 talent_node_entries
     * queries for one spec's render, almost entirely first-time candidate checks, not redundant
     * ones — the per-spell memo was already doing its job, the underlying per-candidate query
     * itself was the remaining cost. Now both checks are plain in-memory set-membership tests
     * against a set fetched once per tree/class/spec context, same "fetch the whole context
     * once" pattern as kitSpellsFor()'s text-scan fix just above it.
     */
    private function isConfidentlyInBuild(Spell $spell, ?int $classId, ?int $specId, array $treeIds): bool
    {
        if ($classId === null) {
            return false;
        }

        $key = $spell->id.':'.$classId.':'.$specId.':'.implode(',', $treeIds);
        if (array_key_exists($key, $this->confidentlyInBuildMemo)) {
            return $this->confidentlyInBuildMemo[$key];
        }

        if ($this->talentPickSpellIdsFor($treeIds)->has($spell->id)) {
            return $this->confidentlyInBuildMemo[$key] = true;
        }

        return $this->confidentlyInBuildMemo[$key] = $this->classAvailabilitySpellIdsFor($classId, $specId)->has($spell->id);
    }

    /**
     * Same-named-sibling fallback for isConfidentlyInBuild() — found via a real bug report
     * (2026-09-0x, Feral Druid): Incarnation: Avatar of Ashamane wasn't showing Ashamane's
     * Guidance's -30s cooldown reduction, while Feral Frenzy's own equivalent talent (Focused
     * Frenzy) worked fine. Traced to the exact "one ability split across multiple internal
     * spell_id records" pattern already documented throughout this project (Penance, Angelic
     * Bulwark, Roar of Sacrifice, Mind Blast, ...) — just showing up in the SELECTION-CONFIRMATION
     * step instead of description/categorization/icon resolution this time: "Ashamane's Guidance"
     * exists as 3 separate spell_id records for this patch. The one actually linked to a real
     * talent_node_entry (and therefore reachable/selectable via the talent tree) has ZERO outgoing
     * spell_relationships rows. The one carrying the real `-30 seconds` modifies_cooldown
     * relationship to Incarnation has NO talent_node_entry at all, so isConfidentlyInBuild()
     * correctly (per its own existing logic) never treats it as real. Confirmed via direct query,
     * not assumed: 391548 (tree-linked, node_id=1938, actually selected in the real admin-default
     * build) — 0 outgoing relationships; 1244546 (the -30s relationship's real source) — no
     * talent_node_entry anywhere. Focused Frenzy has no such split (a single spell_id record does
     * both jobs), which is exactly why it never showed this bug.
     *
     * Returns the first same-named sibling that IS confidently in the build (has a real
     * talent_node_entry or class-availability row) — the caller then checks THAT sibling's
     * presence in $selectedSpellIds instead of the original candidate's, since the original
     * candidate structurally cannot ever be "selected" (nothing in the talent tree points at it).
     * Returns null (no fallback found) when every same-named copy is equally unreachable — that
     * case stays correctly dropped as unexplained noise, per isConfidentlyInBuild()'s own
     * documented behavior, not force-matched to something unrelated.
     */
    private function findConfidentSibling(Spell $spell, ?int $classId, ?int $specId, array $treeIds): ?Spell
    {
        $key = $spell->id.':'.$classId.':'.$specId.':'.implode(',', $treeIds);
        if (array_key_exists($key, $this->confidentSiblingMemo)) {
            return $this->confidentSiblingMemo[$key];
        }

        $siblings = Spell::where('patch_id', $spell->patch_id)
            ->where('name', $spell->name)
            ->where('id', '!=', $spell->id)
            ->get();

        foreach ($siblings as $sibling) {
            if ($this->isConfidentlyInBuild($sibling, $classId, $specId, $treeIds)) {
                return $this->confidentSiblingMemo[$key] = $sibling;
            }
        }

        return $this->confidentSiblingMemo[$key] = null;
    }

    /** @return Collection<int, true> a set (values unused, keyed by spell_id) — see isConfidentlyInBuild(). */
    private function talentPickSpellIdsFor(array $treeIds): Collection
    {
        $key = implode(',', $treeIds);
        if (array_key_exists($key, $this->talentPickSpellIdsMemo)) {
            return $this->talentPickSpellIdsMemo[$key];
        }

        if (empty($treeIds)) {
            return $this->talentPickSpellIdsMemo[$key] = collect();
        }

        return $this->talentPickSpellIdsMemo[$key] = TalentNodeEntry::whereHas(
            'talentNode',
            fn ($q) => $q->whereIn('talent_tree_id', $treeIds)
        )->pluck('spell_id')->unique()->flip();
    }

    /** @return Collection<int, true> a set (values unused, keyed by spell_id) — see resolveKitContext(). */
    private function classSpellIdsFor(?int $classId): Collection
    {
        if (array_key_exists($classId, $this->classSpellIdsMemo)) {
            return $this->classSpellIdsMemo[$classId];
        }

        if ($classId === null) {
            return $this->classSpellIdsMemo[$classId] = collect();
        }

        return $this->classSpellIdsMemo[$classId] = SpellClassAvailability::where('class_id', $classId)
            ->pluck('spell_id')->unique()->flip();
    }

    /** @return Collection<int, true> a set (values unused, keyed by spell_id) — see isConfidentlyInBuild(). */
    private function classAvailabilitySpellIdsFor(?int $classId, ?int $specId): Collection
    {
        $key = $classId.':'.$specId;
        if (array_key_exists($key, $this->classAvailabilitySpellIdsMemo)) {
            return $this->classAvailabilitySpellIdsMemo[$key];
        }

        if ($classId === null) {
            return $this->classAvailabilitySpellIdsMemo[$key] = collect();
        }

        return $this->classAvailabilitySpellIdsMemo[$key] = SpellClassAvailability::where('class_id', $classId)
            ->where('spec_id', $specId)
            ->pluck('spell_id')->unique()->flip();
    }

    /**
     * Tier-set bonuses and similar internal/build-labeled entries (e.g. "Priest - Midnight
     * PrePatch - 11.2 Class Set 2pc") — not talents, would show with zero useful explanation
     * regardless of spec-scoping. A small, explicit denylist rather than a cleverer parse,
     * matching this dataset's known covenant/artifact "(desc=X)" pattern precedent: some noise
     * has to be recognized by name, not derived.
     */
    private function isKnownJunk(Spell $spell): bool
    {
        return (bool) preg_match('/Class Set|PrePatch/i', $spell->name);
    }

    /**
     * Resolves SimC's tooltip placeholder syntax into real numbers: $s1/$s2/... (this spell's
     * own effect values), $d (its own duration), $<id>s1/$<id>d (cross-spell references, e.g.
     * Angelic Bulwark's "$114214d"), ${...} arithmetic expressions, and $?a<id>/$?s<id>
     * conditional branches (resolved by checking whether that spell/aura belongs to this
     * spell's own kit context — see resolveKitContext(), sound for a page that's about one
     * specific, fixed build, or one specific opponent-class ability).
     *
     * $?c<n> is the spec's position in its class (SPEC_POSITION), confirmed 2026-11-01: 317 of 362
     * branches naming a spec-only spell matched, and each exception read checked out by hand. A
     * spell with no spec in its context still can't say which branch applies. Some descriptions in
     * this dataset are genuinely truncated at the source (confirmed by hand, 2026-07-25 — Mind
     * Blast's raw record ends mid-conditional with no closing brackets, verified against the
     * literal source file, not a parsing bug on our end). Both of those get honest player-facing
     * copy ("varies by condition — check in-game") instead of a guessed number or raw token, and
     * get logged so they're discoverable rather than silently wrong — see modifiersFor()'s
     * docblock for the same "flag, don't guess" posture applied to modifier scoping.
     *
     * @return array{text: string, uncertain: bool}
     */
    /**
     * resolveDescription() runs fresh on every page load for every spell rendered (by design —
     * see its own docblock), so a page like WowComps (up to ~300 spells across 3 specs in one
     * request) can hit the same permanent, already-known data gap (a $?c code, an unresolved
     * token) hundreds of times per view. Logging each occurrence at WARNING severity flooded
     * the Log Viewer — a single page view could evict 800 lines of real log history, burying
     * genuine errors. These gaps don't change until the underlying SimC dump does, so once a
     * given (spell, gap) pair has been recorded it's genuinely not new information — downgraded
     * to debug (invisible to the Log Viewer's default filter) and deduped for 30 days per key,
     * added 2026-08-08.
     */
    private function logGapOnce(string $key, string $message, array $context): void
    {
        $cacheKey = 'mspell-ref-gap:'.$key;
        if (Cache::has($cacheKey)) {
            return;
        }
        Cache::put($cacheKey, true, now()->addDays(30));
        Log::debug($message, $context);
    }

    /**
     * Character stats a tooltip formula can name (2026-10-18). Their values exist only for a real
     * character, so Pass 2 reads a formula built on one as a share of it ("${$MHP*$s2/100}" is
     * "≈30% of maximum health"), the same footing as a Spell Power coefficient. Mastery ($mas) is
     * not here: it is a percentage added to 1, not a quantity the result is a share of.
     */
    private const STAT_TOKENS = [
        'AP' => 'Attack Power', 'ap' => 'Attack Power',
        'SP' => 'Spell Power', 'sp' => 'Spell Power',
        'MHP' => 'maximum health', 'mhp' => 'maximum health',
        'AGI' => 'Agility', 'agi' => 'Agility',
        'STR' => 'Strength', 'str' => 'Strength',
        'INT' => 'Intellect', 'int' => 'Intellect',
    ];

    /**
     * Thin memoizing wrapper — the real work is resolveDescriptionUncached() below. Added
     * 2026-09-01 alongside the modifiersFor() memo (see that one's own docblock for the full
     * profiling context): confirmed 342 of 523 resolveDescription() calls in one spec's render
     * were the exact same (spell, context) pair recomputed from scratch — the same spell being a
     * modifier of several different display entries re-runs this method's full regex pipeline
     * (color-code stripping, conditional-branch resolution, sibling-effect recovery, SP
     * coefficient display, etc.) once per occurrence instead of once per spell. The result
     * depends only on $spell and the resolved kit context (never on which talents are selected —
     * resolveDescriptionUncached() takes no $selectedSpellIds/$selectedRanks at all), so a plain
     * (spell->id, context) key is sufficient — no object-identity trick needed here, unlike
     * modifiersFor()'s memo.
     */
    public function resolveDescription(Spell $spell, ModuleGameBuild $build): array
    {
        $context = $this->resolveKitContext($spell, $build);
        $memoKey = $spell->id.':'.$context['class_id'].':'.$context['spec_id'].':'.$context['hero_tree_id'];

        if (array_key_exists($memoKey, $this->resolveDescriptionMemo)) {
            return $this->resolveDescriptionMemo[$memoKey];
        }

        // Set around the call and put back, because a description can pull in another spell's.
        $outer = $this->specPosition;
        $this->specPosition = $this->positionOfSpec($context['spec_id']);

        try {
            return $this->resolveDescriptionMemo[$memoKey] = $this->resolveDescriptionUncached($spell, $build, $context);
        } finally {
            $this->specPosition = $outer;
        }
    }

    /** A spec's place in its class, by Blizzard's spec id: what a $?c<n> tooltip condition tests. Monk is out of id order. */
    private const SPEC_POSITION = [
        250 => 1, 251 => 2, 252 => 3,
        577 => 1, 581 => 2, 1480 => 3,
        102 => 1, 103 => 2, 104 => 3, 105 => 4,
        1467 => 1, 1468 => 2, 1473 => 3,
        253 => 1, 254 => 2, 255 => 3,
        62 => 1, 63 => 2, 64 => 3,
        268 => 1, 270 => 2, 269 => 3,
        65 => 1, 66 => 2, 70 => 3,
        256 => 1, 257 => 2, 258 => 3,
        259 => 1, 260 => 2, 261 => 3,
        262 => 1, 263 => 2, 264 => 3,
        265 => 1, 266 => 2, 267 => 3,
        71 => 1, 72 => 2, 73 => 3,
    ];

    /** The position of the spec the description being resolved is for; null when it has none. */
    private ?int $specPosition = null;

    /** @var array<int, ?int> */
    private array $specPositionMemo = [];

    private function positionOfSpec(?int $specId): ?int
    {
        if ($specId === null) {
            return null;
        }

        return $this->specPositionMemo[$specId] ??= self::SPEC_POSITION[(int) Specialization::whereKey($specId)->value('external_spec_id')] ?? null;
    }

    private function resolveDescriptionUncached(Spell $spell, ModuleGameBuild $build, array $context): array
    {
        $text = $spell->description ?? '';

        if ($text === '') {
            return ['text' => '', 'uncertain' => false];
        }

        $uncertain = false;
        $kitIds = $this->buildKitSpellIdsFor($context['class_id'], $context['spec_id'], $context['hero_tree_id']);

        // Pass 0: truncate a dangling, unterminated conditional at the very end of the string
        // (confirmed a real source-data artifact, not something every description has) rather
        // than leave broken "$?s137033[" syntax visible.
        $truncated = preg_replace('/\$\?[acs]\d+\[[^\]]*$/', '', $text);
        if ($truncated !== $text) {
            $uncertain = true;
            $this->logGapOnce("truncated:{$spell->spell_id}", 'ModuleSpellReferenceService: truncated an unterminated trailing conditional', [
                'spell_id' => $spell->spell_id,
            ]);
            $text = rtrim($truncated);
        }

        // Pass 0.5: strip WoW's in-game chat/tooltip color-code markup ("|cAARRGGBB...|r") —
        // pure client-side text-color formatting from the real tooltip, never meaningful data.
        // Found 2026-08-10 leaking raw into displayed prose (e.g. Breath of Sindragosa's
        // "|cFFFFFFFFGrants a charge of Empower Rune Weapon...|r"). Keeps the wrapped text,
        // drops only the color markers. A second pass mops up any unpaired |c.../|r left behind
        // by a malformed/truncated source string, same defensive posture as Pass 0's truncation
        // above — never leaves a raw pipe-code visible even in a source-data edge case.
        //
        // Case-insensitive ("i" modifier) — found 2026-08-13 that 97 spells (Master
        // Shapeshifter, Tree of Life, etc.) use uppercase "|C...|R" instead of "|c...|r", which
        // the original lowercase-only regex silently passed straight through as raw text.
        // Both cases render identically in-game (WoW's own client treats the marker
        // case-insensitively), so there's no data to lose by stripping either.
        $text = preg_replace('/\|c[0-9A-Fa-f]{8}(.*?)\|r/si', '$1', $text);
        $text = preg_replace('/\|c[0-9A-Fa-f]{8}|\|r/i', '', $text);

        // Pass 1: conditional branches. $?a<id>/$?s<id> resolved via this spell's own kit
        // context membership, $?c<n> by the spec's position in its class. A spell with no spec
        // in its context can't say which branch of a $?c<n> applies, so that is flagged.
        // The "\]?" tolerates a stray closing bracket between the id and the first branch —
        // "$?a137008][$s3 charges of Bone Shield][Killing Machine]". Exactly two spells in the
        // 12.1.0.69933 dumps are written this way (the other is "$?s400254][Raze][Maul]"), and
        // both were leaking the whole token as raw text onto the page, 30 times across the
        // committed kits once duplicated per spec. Not a guess about what they mean: a condition
        // followed by [A][B] has one reading, and both sentences are only grammatical under it.
        // The "\s*" between the two branch groups is the same kind of source variation: three
        // descriptions write "$?a137010[...] [...]" with a space, which the adjacent-only form
        // could not match either. Both tolerances are anchored on "$?<letter><digits>", so no
        // ordinary bracketed prose can be swept up by them.
        //
        // A well-formed token is unaffected, and a shape that still doesn't match is left for
        // Pass 1a exactly as before.
        $text = preg_replace_callback(
            '/\$\?([acs])(\d+)\]?\[([^\[\]]*)\]\s*\[([^\[\]]*)\]/',
            function ($m) use (&$uncertain, $kitIds, $spell) {
                [, $letter, $id, $branchA, $branchB] = $m;

                if ($letter === 'c' && $this->specPosition !== null) {
                    return (int) $id === $this->specPosition ? $branchA : $branchB;
                }

                if ($letter === 'c') {
                    $uncertain = true;
                    $this->logGapOnce("cond:{$spell->spell_id}:{$id}", 'ModuleSpellReferenceService: unresolvable $?c condition code', [
                        'spell_id' => $spell->spell_id, 'code' => $id,
                    ]);

                    return '(varies by condition — check in-game)';
                }

                $other = $this->findSpellBySpellId((int) $id, null);

                return ($other && $kitIds->contains($other->id)) ? $branchA : $branchB;
            },
            $text
        );

        // Pass 1a: compound chained conditionals — "$?(a<id>&a<id>)[branch]?(!a<id>&a<id>)
        // [branch]...[fallback]" — a fundamentally different shape from Pass 1's simple
        // $?a<id>[A][B] (note the boolean expression right after $?, and an arbitrary number of
        // chained ?(cond)[branch] segments before the final bare [fallback]). Found 2026-08-10 on
        // Trueshot, which uses this to pick between "Applies Sentinel's Mark"/"Applies Spotter's
        // Mark" based on which hero talent is known.
        //
        // The wrapping parens around each condition are OPTIONAL — found 2026-08-13 on Painful
        // Invocation ("$?a137031&?s14914[Holy Fire]?a137031&!s14914[...][...]") and 70 other
        // spells: the exact same chained-compound shape, just without "(...)". The "?" prefix
        // on a term (as opposed to "!") is a real, distinct source-data marker too — confirmed
        // from Painful Invocation's own branch pairing ("?s14914" vs "!s14914" as logical
        // complements deciding between two mutually-exclusive branches) that it means the same
        // positive check as no prefix at all, not something else — evaluateConditionExpression()
        // strips it identically to how it already strips "!". Both forms (parenthesized and
        // bare) are matched by one regex and one resolver — see resolveChainedConditional()'s
        // updated docblock. Some cases found in this same batch (e.g. a bare "c<n>" condition
        // code mid-chain, on "Words of the Wise") aren't a recognized term shape at all —
        // evaluateConditionExpression() already returns null for those, which correctly falls
        // through to the same "(varies by condition)" placeholder Pass 1 uses for $?c<n>, rather
        // than guessing.
        //
        // PCRE can't capture a variable number of repeated groups, so the outer regex only
        // finds the token's boundaries; resolveChainedConditional() parses the segments in a
        // PHP loop. Naturally disjoint from Pass 1 above — that one requires exactly two bracket
        // groups immediately adjacent after the id ([A][B] with nothing between them), which a
        // genuinely-chained or multi-term condition never satisfies (there's always a "?" or a
        // "&"/"|" term in the way) — so match order between the two passes doesn't matter.
        $text = preg_replace_callback(
            '/\$\?\(?[^)\[\]]*\)?\[[^\[\]]*\](?:\?\(?[^)\[\]]*\)?\[[^\[\]]*\])*\[[^\[\]]*\]/',
            function ($m) use (&$uncertain, $kitIds, $spell) {
                return $this->resolveChainedConditional($m[0], $kitIds, $uncertain, $spell);
            },
            $text
        );

        // Pass 1c: a conditional with ONE branch and no else — "$?a137010[Maul, Raze, Mangle, or
        // Swipe]". The branch is inserted when the aura is in this kit and nothing is when it is
        // not, which is what an absent second group means.
        //
        // Runs AFTER Pass 1 and Pass 1a on purpose. Both of those need a second bracket group, so
        // by the time this runs every two-branch and every chained token is already gone and what
        // is left genuinely has one branch. Ordered the other way round it would tear the first
        // half off a well-formed "[A][B]" and silently drop B. Aggravate Wounds is the case that
        // found it: it writes two of these back to back and also a normal "[A][B]" in the same
        // sentence, so it exercises both paths at once.
        $text = preg_replace_callback(
            '/\$\?([acs])(\d+)\[([^\[\]]*)\]/',
            function ($m) use (&$uncertain, $kitIds, $spell) {
                [, $letter, $id, $branch] = $m;

                if ($letter === 'c' && $this->specPosition !== null) {
                    return (int) $id === $this->specPosition ? $branch : '';
                }

                if ($letter === 'c') {
                    $uncertain = true;
                    $this->logGapOnce("cond:{$spell->spell_id}:{$id}", 'ModuleSpellReferenceService: unresolvable $?c condition code', [
                        'spell_id' => $spell->spell_id, 'code' => $id,
                    ]);

                    return '(varies by condition — check in-game)';
                }

                $other = $this->findSpellBySpellId((int) $id, null);

                return ($other && $kitIds->contains($other->id)) ? $branch : '';
            },
            $text
        );

        // Pass 1b: $@spellname<id> / $@spellicon<id> — cross-spell name/icon references (e.g.
        // Trueshot's "$@spellicon19434 $@spellname19434" labeling which ability a bonus effect
        // applies to). An icon can't render inline in plain text, so that token — along with
        // one adjacent whitespace character — is stripped entirely; without also consuming the
        // trailing space the raw text always writes between the icon and name tokens, removing
        // just the token left a stray leading space in front of the resolved name (confirmed on
        // Trueshot's real output: "faster.  Aimed Shot Cooldown..." — a double space, not one).
        // The name token resolves to that spell's own display name.
        $text = preg_replace('/\$@spellicon\d+\s?/', '', $text);
        $text = preg_replace_callback(
            '/\$@spellname(\d+)/',
            function ($m) use (&$uncertain, $spell) {
                $other = $this->findSpellBySpellId((int) $m[1], $spell->patch_id);

                if ($other) {
                    return $other->display_name;
                }

                $uncertain = true;
                $this->logGapOnce("spellname:{$spell->spell_id}:{$m[1]}", 'ModuleSpellReferenceService: unresolved $@spellname reference', [
                    'spell_id' => $spell->spell_id, 'referenced_spell_id' => $m[1],
                ]);

                return '(unknown spell)';
            },
            $text
        );

        // Pass 2: ${...} arithmetic — substitute embedded value tokens, then safely evaluate.
        // A trailing ".N" immediately after the closing brace is SimC's decimal-precision
        // specifier (690 occurrences dataset-wide, effectively always ".1") — consumed and
        // dropped here; formatNumber() already renders sensible precision (whole when exact,
        // else one decimal). Before this it passed through as literal text ("lasts 3.1 sec"
        // where the real value is 3, "restore 0.5.1%" once a $<var> resolved to 0.5).
        // A REGULAR closure with `use (&$uncertain)`, never `fn () =>`. An arrow function
        // captures by value with no opt-out, so the inner callback's `&$uncertain` would bind to
        // the arrow function's own copy and the flag would never reach the caller: the text came
        // out right and `uncertain` silently stayed false. CLAUDE.md lists this as the first PHP
        // trap in the file for a reason — it has now caused a regression twice.
        $evaluateExpressions = function (string $input) use (&$uncertain, $spell): string {
            return preg_replace_callback(
                '/\$\{([^{}]*)\}(?:\.\d)?/',
                function ($m) use (&$uncertain, $spell) {
                    // An unresolved token substituted as 0 only produces a correct result when 0 is
                    // the arithmetic identity for its position: an ADDITIVE term (`+$s3`, `$d-$s1`)
                    // or a DIVIDEND (`$s2/100`). As a MULTIPLICAND (`$m1*3`) it annihilates the
                    // product; as a DIVISOR (`$s1/$s2`) it breaks the expression. So a null token in
                    // a poisoning position discards the whole ${...} to "(varies)" — matching what
                    // effectValue()/Pass 3 already do for the bare-token case (game-data.md Gap 1) —
                    // while a null token in a safe additive/dividend position is genuinely "no
                    // modifier applied" and 0 is kept.
                    // Found 2026-09-06: Eviscerate's ${$m1*N} rendered "1 point : 0 damage ...";
                    // 21 kit entries affected. Additive carve-out added same day so Alter Time
                    // (${$110909d+$s3}) keeps its real "10 seconds" and Nature's Guardian
                    // (${$Xs1*(1+$s2/100)}) keeps its real base %.
                    // "(1+$@versadmg)": the player's Versatility, which this system does not have.
                    // As an added term it is exactly "before Versatility" at 0, the same footing
                    // as every coefficient here (Anti-Magic Shell, 2026-10-18). Only the added
                    // form is read; anywhere else it stays unresolved and the expression with it.
                    $expr = preg_replace('/\+\s*\$@versa(?:dmg|heal)\b/', '+0', $m[1]);
                    $poisoned = false;
                    $count = 0;
                    $labels = [];

                    // Evaluated at three sizes of whatever the expression scales with: each
                    // coefficient (Spell Power, Attack Power) and each stat token ($AP, $SP, $MHP,
                    // $AGI...) multiplied by $scale. At 1 it gives the share; at 0 and 2 it proves
                    // the share is real: a value proportional to the stat is 0 at 0 and doubles at
                    // 2, while "40% of Spell Power plus 500" does neither. Every flag set inside is
                    // a one-way latch, so the extra runs cannot change the verdict of the first.
                    //
                    // A REGULAR CLOSURE. Written as `fn () =>` this captures the flags by value, the
                    // inner callback's references then bind to that copy, and they never reach the
                    // code below: Penance came out as a bare "2.8–9.8" with the "% of Spell Power"
                    // silently dropped. Same trap as the settle loop below, and the first one
                    // CLAUDE.md lists.
                    $substitute = function (float $scale) use (&$poisoned, &$uncertain, &$labels, &$count, $spell, $expr): ?string {
                        return preg_replace_callback(
                            '/\$(\d*[a-zA-Z]+\d*)/',
                            function ($mm) use (&$poisoned, &$uncertain, &$labels, $spell, $expr, $scale) {
                                // PREG_OFFSET_CAPTURE: $mm[n] is [string, byteOffset].
                                [$full, $offset] = $mm[0];
                                $token = $mm[1][0];

                                // A character stat: the number exists only for a real character, so
                                // it stands for one unit of itself and the result is read as a share.
                                $stat = self::STAT_TOKENS[$token] ?? null;
                                if ($stat !== null) {
                                    $labels[$stat] = true;

                                    return (string) $scale;
                                }

                                // The coefficient is tried FIRST, because resolveValueToken() ends in
                                // findEffectByIndex()'s sibling recovery and that fires before any
                                // coefficient would be reached. ownScaling() answers null whenever
                                // the named effect holds a real value, so the order that actually runs
                                // is: this effect's own value, then this effect's own coefficient,
                                // then a sibling's value, which is the order of decreasing certainty.
                                $coefficient = $this->coefficientFor($token, $spell);

                                if ($coefficient !== null) {
                                    $labels[$coefficient[1]] = true;

                                    return (string) ($coefficient[0] * $scale);
                                }

                                $value = $this->resolveValueToken($token, $spell);

                                if ($value !== null) {
                                    return (string) $value;
                                }

                                $uncertain = true;

                                // Operators immediately flanking this token in the raw expression.
                                $before = rtrim(substr($expr, 0, $offset));
                                $after = ltrim(substr($expr, $offset + strlen($full)));
                                $prevOp = $before === '' ? '' : substr($before, -1);
                                $nextOp = $after === '' ? '' : substr($after, 0, 1);

                                // 0 annihilates a product and breaks division-by; it's the identity for
                                // an additive term or a dividend.
                                //
                                // It is NOT the identity for a MINUEND either: "$x1-1" collapses to
                                // "0-1" and renders a confident "-1". Found 2026-09-10 while fixing the
                                // signed-reduction prose below: this is what was left rendering "jumping
                                // to -1 additional nearby enemies" (Avenger's Shield), "once every -1
                                // sec" (Earth Shield) and "strikes up to -3 nearby targets" (Blade
                                // Flurry). The tokens involved ($x chain-targets, $u max-stacks, $i
                                // targets) aren't captured in this schema at all, so there is nothing to
                                // resolve them to: "(varies)" is the honest answer, and a negative count
                                // of targets is the confidently-wrong one. A 0 SUBTRAHEND ("$d-$s1" where
                                // $s1 is null) stays safe and is deliberately still allowed through.
                                if ($prevOp === '*' || $prevOp === '/' || $nextOp === '*' || $nextOp === '-') {
                                    $poisoned = true;
                                }

                                return '0';
                            },
                            $expr,
                            -1,
                            $count,
                            PREG_OFFSET_CAPTURE
                        );
                    };

                    $inner = $substitute(1.0);

                    if ($poisoned) {
                        return '(varies)';
                    }

                    $result = $this->safeEval($inner);
                    if ($result === null) {
                        $uncertain = true;

                        return '(varies)';
                    }

                    if ($labels === []) {
                        return $this->formatNumber($result);
                    }

                    // One thing to be a share of: "x% of Spell Power plus y% of maximum health" has
                    // no single honest rendering. Then the proportionality check described above.
                    //
                    // Penance's own formula is why the cruder test (refuse any expression mixing a
                    // coefficient with a real effect value) was wrong: its multipliers (1.3 for
                    // Power of the Dark Side, 1.15 for Twilight Equilibrium) and its bolt count are
                    // all real effect values, and the product is still a clean multiple of Spell Power.
                    $atZero = $this->safeEval($substitute(0.0));
                    $atTwo = $this->safeEval($substitute(2.0));

                    if (count($labels) !== 1 || $atZero === null || abs($atZero) > 0.0001
                        || $atTwo === null || abs($atTwo - 2 * $result) > 0.0001 * max(1.0, abs($result))) {
                        $uncertain = true;

                        return '(varies)';
                    }

                    return '≈'.$this->formatNumber($result * 100).'% of '.array_key_first($labels);
                },
                $input
            );
        };

        // Applies the pass above until the text stops changing, because one round only peels off
        // the innermost brace level. Shared by Pass 1.5 and the main run below so the two cannot
        // disagree about how deep an expression is allowed to nest.
        $settle = function (callable $evaluate, string $input): string {
            for ($depth = 0; $depth < 4; $depth++) {
                $next = $evaluate($input);

                if ($next === $input) {
                    break;
                }

                $input = $next;
            }

            return $input;
        };

        // Run until it settles, because Pass 1.5 can hand this pass a NESTED expression.
        //
        // "[^{}]*" cannot span an inner brace, so on "${$361237s1*${$s2/100}}" the regex fails at
        // the outer "${", matches the inner one, and carries on past the outer closer — leaving a
        // literal "${383,410*1}" on the page once Pass 3 formatted the leftover token inside it.
        // 43 raw descriptions inline a $<var> inside another ${...}, and 25 leaked this way across
        // the kits, including a plain "${10+20}". Each iteration resolves one more level, so two
        // are enough today; the cap is there so a malformed string cannot spin.
        // Pass 1.5: bare "$<varname>" references to a named Variables-block formula — Penance's
        // "$<penancedamage>", added 2026-08-02, widened 2026-09-24.
        //
        // It used to inline only a definition that was a single bare ${...}, and only when the
        // whole block was free of conditionals. Penance shows what that cost: Blizzard writes the
        // damage out in full,
        //
        //   $penancedamage=${$47666s1*$<darkside>*$<balanceofthings>*(3+$<castigation>+$<harsh>)}
        //
        // every term of which we hold, and the page still said "(varies) Holy damage".
        //
        // Each definition is now flattened by expandVariableDefinition() and evaluated here
        // rather than handed onward, TWICE: once taking every conditional's not-met branch, once
        // taking its met branch. Where the two agree there is a single number; where they differ
        // the pair is printed as a range. That is two computed values and no claim about which
        // one applies right now — see expandVariableDefinition() for why resolving the conditional
        // against kit membership would instead print Penance's fully-procced damage as its
        // ordinary damage.
        $varDefs = $this->parseVariableDefs($spell->variables);
        $text = preg_replace_callback(
            '/\$<([a-zA-Z0-9]+)>/',
            function ($m) use (&$uncertain, $varDefs, $evaluateExpressions, $settle, $spell) {
                $low = $this->expandVariableDefinition($m[1], $varDefs, 'low');
                $high = $this->expandVariableDefinition($m[1], $varDefs, 'high');

                if ($low === null) {
                    $uncertain = true;
                    $this->logGapOnce("var:{$spell->spell_id}:{$m[1]}", 'ModuleSpellReferenceService: unresolved $<var> reference', [
                        'spell_id' => $spell->spell_id, 'variable' => $m[1],
                    ]);

                    return '(varies)';
                }

                // ".N" is Pass 2's decimal-precision specifier and formatNumber() already renders
                // sensible precision, so it is dropped here exactly as Pass 2 drops it.
                $strip = fn (string $e): string => preg_replace('/(\})\.\d\b/', '$1', $e);

                $lowText = $settle($evaluateExpressions, $strip($low));
                $highText = ($high === null || $high === $low)
                    ? $lowText
                    : $settle($evaluateExpressions, $strip($high));

                $merged = $this->mergeRange($lowText, $highText);

                if (str_contains($merged, '(varies)')) {
                    $uncertain = true;
                }

                return $merged;
            },
            $text
        );

        $text = $settle($evaluateExpressions, $text);

        // Pass 2.5: set aside SimC's pluralisation tokens — "$lrune:runes;", "$LRune:Runes;" —
        // so Pass 3 cannot eat them, and resolve them once the numbers around them are real.
        //
        // This is a rendering bug, not a data gap, and it was visible in shipped output: Pass 3's
        // token regex matched the "$Lrune" half, failed to resolve a value token called "Lrune",
        // and returned "(varies)" — leaving the other half of the token stranded as literal text.
        // The committed spell kits held 1,028 of these, reading "(varies):stacks;",
        // "(varies):charges;", "(varies):points;". CLAUDE.md names "$lWord:Words;" in its own
        // definition of done for this data.
        //
        // The placeholder deliberately uses braces with no leading "$": every other pass in this
        // resolver anchors on "$", so nothing downstream can match it by accident.
        $plurals = [];
        $capture = function ($m) use (&$plurals) {
            $plurals[] = ['singular' => $m[1], 'plural' => $m[2]];

            return '{{PLURAL:'.(count($plurals) - 1).'}}';
        };

        // The usual form, "$ltarget:targets;".
        $text = preg_replace_callback('/\$[lL]([^:;$]*):([^;$]*);/', $capture, $text);

        // "$ghe:she;" is the same shape for gender, and leaked the same way — "(varies):she;" on
        // a pet's auto-cast line. The game fills it from the reading character's own gender and
        // this site has no character, so there is no right answer to pick: the first form is
        // used, as the game's own words rather than an invention, and the limitation is recorded
        // in knowledge-gaps.md. Three descriptions in the current patch use it, none of them an
        // arena ability. Captured through the same list so the sentinel logic is shared; the
        // number test ahead of it simply never matches a pronoun, so the first form wins.
        $text = preg_replace_callback('/\$[gG]([^:;$]*):([^;$]*);/', function ($m) use (&$plurals) {
            $plurals[] = ['singular' => $m[1], 'plural' => $m[1]];

            return '{{PLURAL:'.(count($plurals) - 1).'}}';
        }, $text);

        // And a second form, "$ltarget;targets", where the separator is the semicolon and the
        // plural simply runs to the end of the word. Three descriptions use it — Shadowboxing
        // Treads among them, whose tooltip in game reads "strikes an additional 2 targets",
        // which is the reading this takes. Matched after the colon form, so there is no
        // "$lA:B;" left for it to bite into, and restricted to letters for the same reason.
        $text = preg_replace_callback('/\$[lL]([a-zA-Z]+);([a-zA-Z]+)/', $capture, $text);

        // Pass 3: remaining bare tokens ($s1, $d, $<id>s1, $<id>d) outside any braces.
        //
        // A bare token in prose renders its MAGNITUDE, never its sign — Blizzard stores a
        // reduction as a negative base value ("Modify Damage Taken%: -40") and carries the
        // direction in the prose around the token, so a signed render duplicates it: "Reduces
        // damage taken by -40%". Reported live 2026-09-10 on Bladestorm's damage reduction and
        // measured across the current patch: 1,069 spells were rendering a stray minus, Shield
        // Wall, Barkskin, Pain Suppression, Divine Protection, Spell Reflection and Ardent
        // Defender among them.
        //
        // Two independently-checkable in-game tooltips pin the rule down rather than leaving it
        // inferred: Hamstring (own effect base -50) reads "reducing the enemy's movement speed by
        // 50%", and Whiplash (base -50) reads "reducing movement speed by 50%". The same holds
        // when the prose inverts the framing — Curse of Tongues (base -30) reads "increasing the
        // casting time of all spells by 30%", so this is about the sign living in the prose, not
        // about the word "reduces" specifically. It also repairs the 12 spells whose prose writes
        // a RANGE as "$s1-$s2%" (Chaos Theory, Flurry Strikes), where a signed second token
        // rendered "14--30%".
        //
        // DELIBERATELY NOT APPLIED TO PASS 2's ${...} arithmetic, where the sign is load-bearing:
        // 392 expressions in this patch flip it explicitly ("${$81281s2*-1}", "${$m1/-1000}",
        // "${-$s1-$465s2}"), and dropping it there would invert every one of them. Same bare-in-
        // prose-only boundary the coefficient fallback just below already draws.
        $text = preg_replace_callback(
            '/\$(\d*[a-zA-Z]+\d*)/',
            function ($m) use (&$uncertain, $spell) {
                $value = $this->resolveValueToken($m[1], $spell);

                if ($value !== null) {
                    return $this->formatNumber(abs($value));
                }

                // Coefficient fallback (2026-08-02) — only for a bare bs-token directly in
                // description text, not inside Pass 2's arithmetic (see coefficientDisplay()'s
                // docblock for why). Covers both "$s1" (this spell's own effect) and "$<id>s1"
                // (a cross-spell reference, e.g. a description inherited from a different
                // spell_id whose own effects are what the token was really written against).
                $coefficientText = null;
                if (preg_match('/^([so])(\d+)$/', $m[1], $sm)) {
                    $coefficientText = $this->coefficientDisplay($spell, (int) $sm[2], $sm[1] === 'o');
                } elseif (preg_match('/^(\d+)([so])(\d+)$/', $m[1], $sm)) {
                    $other = $this->findSpellBySpellId((int) $sm[1], $spell->patch_id);
                    if ($other) {
                        $coefficientText = $this->coefficientDisplay($other, (int) $sm[3], $sm[2] === 'o');
                    }
                }

                $uncertain = true;

                if ($coefficientText !== null) {
                    return $coefficientText;
                }

                $this->logGapOnce("token:{$spell->spell_id}:{$m[0]}", 'ModuleSpellReferenceService: unresolved description token', [
                    'spell_id' => $spell->spell_id, 'token' => $m[0],
                ]);

                return '(varies)';
            },
            $text
        );

        // Pass 4: put the pluralisation tokens back, now that the numbers are real.
        //
        // The game picks the form from the last number written before the token, which is what
        // "refund 2 $lrune:runes;" means. So does this: the nearest preceding number decides, and
        // ONLY an exact 1 takes the singular.
        //
        // When nothing numeric precedes it — the value ahead of it resolved to "(varies)", or the
        // token opens the sentence — the plural is used. That is the form that reads correctly
        // next to an unresolved value ("stacking up to (varies) times") and next to a count the
        // reader has not seen yet, and unlike the number itself there is no honest third option:
        // a word has to be written one way or the other.
        if ($plurals !== []) {
            $text = preg_replace_callback(
                '/\{\{PLURAL:(\d+)\}\}/',
                function ($m) use ($plurals, $text) {
                    $forms = $plurals[(int) $m[1]];

                    // Each placeholder carries its own index, so strpos finds this one and no
                    // other. Earlier placeholders are stripped out of the preceding text before
                    // the number is read — "{{PLURAL:0}}" ends in a digit and would otherwise
                    // read as the nearest number.
                    $at = strpos($text, $m[0]);
                    $before = $at === false ? '' : preg_replace('/\{\{PLURAL:\d+\}\}/', '', substr($text, 0, $at));

                    $singular = preg_match('/(\d+(?:\.\d+)?)\D*$/', $before, $num) && (float) $num[1] === 1.0;

                    return $singular ? $forms['singular'] : $forms['plural'];
                },
                $text
            );
        }

        // Pass 5: inline "$@spelldesc<id>" — another spell's description, spliced into this one
        // mid-sentence ("infects all enemies with Blood Plague. Blood Plague $@spelldesc55078").
        //
        // SpellDataFileParser already handles the case where a description is ONLY this pointer:
        // it anchors on ^...$, stores description_ref, and ImportSpellData backfills the text
        // after every class is loaded. An inline one matches neither that anchor nor any pass
        // above — Pass 3's token regex needs a letter straight after the "$" and finds "@" — so
        // it travelled all the way to the page as raw text, 164 times across the committed kits.
        //
        // The referenced description is resolved in ITS OWN right, not spliced in raw, because
        // its $s1 means effect #1 of the spell it was written for. Inlining the raw text would
        // resolve those against the host spell and print a confident wrong number. Done last, so
        // the text that comes back is never put through the passes above a second time.
        //
        // A cycle would otherwise be infinite (A points at B, B points back at A), so a spell
        // already being resolved further up the stack drops its token instead. A dropped token
        // leaves a slightly thin sentence; a leaked one leaves "$@spelldesc55078" on the page.
        if (str_contains($text, '$@spelldesc')) {
            $text = preg_replace_callback(
                '/\$@spelldesc(\d+)/',
                function ($m) use (&$uncertain, $spell, $build) {
                    $referenced = (int) $m[1];
                    $other = $this->findSpellBySpellId($referenced, $spell->patch_id);

                    if (! $other || $other->id === $spell->id || in_array($other->id, $this->descriptionRefStack, true)) {
                        $uncertain = true;
                        $this->logGapOnce("spelldesc:{$spell->spell_id}:{$referenced}", 'ModuleSpellReferenceService: unresolved inline $@spelldesc reference', [
                            'spell_id' => $spell->spell_id, 'referenced_spell_id' => $referenced,
                        ]);

                        return '';
                    }

                    $this->descriptionRefStack[] = $other->id;

                    try {
                        $resolved = $this->resolveDescription($other, $build);
                    } finally {
                        array_pop($this->descriptionRefStack);
                    }

                    $uncertain = $uncertain || $resolved['uncertain'];

                    return $resolved['text'];
                },
                $text
            );

            // Splicing a sentence in can leave a doubled space or a space before punctuation.
            $text = preg_replace('/ {2,}/', ' ', $text);
            $text = preg_replace('/ +([.,;])/', '$1', $text);
        }

        return ['text' => $text, 'uncertain' => $uncertain];
    }

    /** Spell ids currently being resolved, so an inline $@spelldesc cycle terminates. */
    private array $descriptionRefStack = [];

    /**
     * Parses and resolves one "$?(cond)[branch]?(cond)[branch)...[fallback]" chained
     * compound-conditional token (see Pass 1a in resolveDescription() above) — walks the
     * segments left to right, returning the first branch whose condition is true, or the
     * trailing bare [fallback] if none are. A condition that can't be confidently evaluated
     * (an unrecognized term shape) immediately returns the same "(varies by condition)"
     * placeholder Pass 1 uses for $?c<n> codes, rather than guessing which branch applies —
     * same "flag, don't guess" posture as everywhere else in this resolver.
     *
     * The wrapping "(...)" around each condition is optional (see Pass 1a's docblock) — each
     * parse regex below uses an alternation to capture either the parenthesized or the bare
     * form into whichever group actually matched.
     */
    private function resolveChainedConditional(string $token, Collection $kitIds, bool &$uncertain, Spell $spell): string
    {
        if (! preg_match('/^\$\?(?:\(([^)]*)\)|([^\[\]()]*))\[([^\[\]]*)\](.*)$/s', $token, $m)) {
            $uncertain = true;

            return '(varies by condition — check in-game)';
        }

        [, $condParen, $condBare, $branch, $rest] = $m;
        $cond = $condParen !== '' ? $condParen : $condBare;

        while (true) {
            $result = $this->evaluateConditionExpression($cond, $kitIds);

            if ($result === null) {
                $uncertain = true;
                $this->logGapOnce("compoundcond:{$spell->spell_id}:{$cond}", 'ModuleSpellReferenceService: unparseable compound condition term', [
                    'spell_id' => $spell->spell_id, 'condition' => $cond,
                ]);

                return '(varies by condition — check in-game)';
            }

            if ($result === true) {
                return $branch;
            }

            if (! preg_match('/^\?(?:\(([^)]*)\)|([^\[\]()]*))\[([^\[\]]*)\](.*)$/s', $rest, $m)) {
                break;
            }

            [, $condParen, $condBare, $branch, $rest] = $m;
            $cond = $condParen !== '' ? $condParen : $condBare;
        }

        if (preg_match('/^\[([^\[\]]*)\]$/s', $rest, $m)) {
            return $m[1];
        }

        $uncertain = true;

        return '(varies by condition — check in-game)';
    }

    /**
     * Evaluates a boolean expression combining "a<id>"/"s<id>" kit-membership checks (optionally
     * negated with a leading "!") with a single & (AND) or | (OR) operator — the only two shapes
     * confirmed in real data so far, e.g. "a1253599&a470943" or "!a1253599&a470943". Returns
     * null (not false) when any term doesn't match the recognized shape, so the caller can
     * distinguish "confidently false" from "don't actually know" — the latter must never
     * silently fall through to the next branch as if it were false.
     *
     * A leading "?" (as opposed to "!") is stripped the same way and treated as a plain,
     * unnegated check — found 2026-08-13 on Painful Invocation ("a137031&?s14914" paired against
     * a second branch's "a137031&!s14914" as its exact logical complement), confirming "?" means
     * the same positive check as no prefix, not a distinct third operation. Not guessed — the
     * branch pairing is the evidence.
     */
    private function evaluateConditionExpression(string $cond, Collection $kitIds): ?bool
    {
        $operator = str_contains($cond, '|') ? '|' : '&';
        $terms = array_map('trim', explode($operator, $cond));

        $results = [];
        foreach ($terms as $term) {
            $negate = str_starts_with($term, '!');
            if ($negate || str_starts_with($term, '?')) {
                $term = substr($term, 1);
            }
            // Written with its own "$" after the first term: "a451029&$c2".
            $term = ltrim($term, '$');

            if (preg_match('/^c(\d+)$/', $term, $m)) {
                if ($this->specPosition === null) {
                    return null;
                }
                $results[] = $negate ? (int) $m[1] !== $this->specPosition : (int) $m[1] === $this->specPosition;

                continue;
            }

            if (! preg_match('/^[as](\d+)$/', $term, $m)) {
                return null;
            }

            $other = $this->findSpellBySpellId((int) $m[1], null);
            $known = $other !== null && $kitIds->contains($other->id);
            $results[] = $negate ? ! $known : $known;
        }

        return $operator === '&' ? ! in_array(false, $results, true) : in_array(true, $results, true);
    }

    /**
     * Parses a spell's raw Variables block into a name => right-hand-side map. Format is one
     * "$name=expression" per line (the block is "\n"-joined at parse time — see
     * SpellDataFileParser). Returns [] when there is no block OR when the block contains any
     * "$?" conditional anywhere — in that case no single definition could be trusted as
     * unconditional, so Pass 1.5 fell back to "(varies)" for the whole block. (2026-09-06)
     *
     * THAT BLANKET RULE IS GONE (2026-09-24). It is why Penance rendered "causing (varies) Holy
     * damage": one conditional definition made its four unconditional neighbours untrusted too.
     * A conditional is now handled per definition by expandVariableDefinition(), and an
     * unconditional definition sitting beside one resolves normally.
     *
     * @return array<string, string>
     */
    private function parseVariableDefs(?string $variables): array
    {
        if ($variables === null || $variables === '') {
            return [];
        }

        $defs = [];
        foreach (preg_split('/\r?\n/', $variables) as $line) {
            if (preg_match('/^\s*\$([a-zA-Z0-9]+)\s*=\s*(.+?)\s*$/', $line, $m)) {
                $defs[$m[1]] = $m[2];
            }
        }

        return $defs;
    }

    /**
     * One variable definition, flattened into plain arithmetic for Pass 2.
     *
     * Two things happen here. Nested `$<name>` references are inlined recursively — Penance's
     * `$penancedamage` is written in terms of four other variables — and each `$?` conditional is
     * resolved to ONE of its branches, chosen by $branch rather than by any lookup.
     *
     * WHY NOT RESOLVE THE CONDITIONAL AGAINST THE KIT, the way Pass 1 does for prose. Because
     * these two questions look identical in the syntax and are not the same question:
     *
     *   $?a193134[...]  — is Castigation TALENTED? a build fact
     *   $?a198069[...]  — is Power of the Dark Side PROCCED RIGHT NOW? a moment in a fight
     *
     * buildKitSpellIdsFor() answers "can this spec have it", and it includes every baseline
     * spell. All three of Penance's proc conditions are baseline, so kit resolution would report
     * every buff permanently active and print 975% of Spell Power as Penance's ordinary damage —
     * a 3.5x overstatement, and exactly the confidently-wrong failure coefficientDisplay()'s
     * docblock warned about when it declined to do this in the first place.
     *
     * So neither branch is asserted. The caller evaluates BOTH and reports the pair, which is two
     * computed numbers and no claim about which one applies today.
     *
     * Returns null when a definition cannot be reduced honestly — a $?c condition code, a
     * reference to a variable that does not exist, or a cycle.
     *
     * @param  array<string, string>  $varDefs
     * @param  'low'|'high'  $branch  which side of every conditional to take: 'low' the
     *                                condition-not-met branch, 'high' the condition-met one
     * @param  array<int, string>  $seen  names already being expanded, so a cycle terminates
     */
    private function expandVariableDefinition(string $name, array $varDefs, string $branch, array $seen = []): ?string
    {
        if (in_array($name, $seen, true) || ! array_key_exists($name, $varDefs)) {
            return null;
        }

        $seen[] = $name;
        $expr = $varDefs[$name];

        // A $?c code names a condition nobody here can evaluate, so the definition is dropped
        // rather than half-resolved — same posture as Pass 1.
        if (preg_match('/\$\?c\d+/', $expr)) {
            return null;
        }

        // Two-branch, then one-branch, in that order — reversed, the one-branch pattern would
        // tear the first half off "[A][B]" and silently drop B. Same ordering rule as Pass 1c.
        $expr = preg_replace_callback(
            '/\$\?!?[as]\d+\]?\[([^\[\]]*)\]\s*\[([^\[\]]*)\]/',
            fn ($m) => $branch === 'high' ? $m[1] : $m[2],
            $expr
        );

        $expr = preg_replace_callback(
            '/\$\?!?[as]\d+\[([^\[\]]*)\]/',
            fn ($m) => $branch === 'high' ? $m[1] : '',
            $expr
        );

        // Anything still carrying a "$?" is a shape this does not understand; do not guess at it.
        if (str_contains($expr, '$?')) {
            return null;
        }

        $failed = false;
        $expr = preg_replace_callback(
            '/\$<([a-zA-Z0-9]+)>/',
            function ($m) use ($varDefs, $branch, $seen, &$failed) {
                $nested = $this->expandVariableDefinition($m[1], $varDefs, $branch, $seen);

                if ($nested === null) {
                    $failed = true;

                    return '';
                }

                // FLATTENED, not nested: "${1+($198069s1/100)}" goes in as "(1+($198069s1/100))".
                //
                // Left nested, each level is evaluated separately and the inner result comes back
                // through formatNumber(), which rounds to one decimal for display. On Penance that
                // turned Twilight Equilibrium's 1.15 multiplier into 1.2 and inflated the top of
                // the range from 975.3% to 1,017.7% of Spell Power — a rounding error compounding
                // through the arithmetic, which is a quiet way to be wrong. Flat, it is evaluated
                // once at full precision.
                return preg_match('/^\$\{(.*)\}$/s', $nested, $inner) ? '('.$inner[1].')' : $nested;
            },
            $expr
        );

        return $failed ? null : $expr;
    }

    /**
     * Real talent/spell names referenced by this spell's own Variables block (the raw
     * "$var=$?a<id>[...][...]" formula text captured separately from description — see
     * SpellDataFileParser) — added 2026-08-02 as the practical fallback for a formula
     * resolveDescription() can't reduce to one number (Penance's damage/healing multiplies a
     * coefficient by several conditional talent factors — deliberately not resolved into
     * arithmetic, see coefficientDisplay()'s docblock). Rather than show nothing, this surfaces
     * WHICH real talents affect the calculation without asserting the exact math — some are
     * conditional percentage multipliers, some are conditional additions (Penance's Castigation
     * and Harsh Discipline add extra bolts, they don't multiply the coefficient) — a plain name
     * list avoids overclaiming a relationship this method doesn't verify.
     *
     * Matches $?a<id> (aura/talent known) and $?s<id> (spell known) conditionals — not $?c<n>
     * (unresolvable condition codes, same posture as resolveDescription()) and not raw stat
     * tokens ($AP, $INT, $@versadmg, ...), which don't reference a spell at all. Looked up by
     * spell_id directly (a real unique key per patch, unlike name-based lookups elsewhere in
     * this file) so there's no duplicate-name ambiguity to resolve here. An id not present in
     * this patch's imported data (confirmed real — e.g. Mage's "arctic1-4" chain references
     * spell_ids that don't exist anywhere in the current dataset) is silently skipped, never
     * guessed.
     *
     * @return Collection<int, Spell>
     */
    public function variablesModifiers(Spell $spell): Collection
    {
        if (! $spell->variables) {
            return collect();
        }

        preg_match_all('/\$\?[as](\d+)\[/', $spell->variables, $matches);
        $ids = array_unique(array_map('intval', $matches[1] ?? []));

        if (empty($ids)) {
            return collect();
        }

        return Spell::whereIn('spell_id', $ids)
            ->where('patch_id', $spell->patch_id)
            ->orderBy('name')
            ->get()
            ->unique('name')
            ->values();
    }

    /**
     * "s1"/"s2"/... -> this spell's own effect N (scaled_value, falling back to base_value);
     * "d" -> its own duration; "<id>s1"/"<id>d" -> the same, but on another spell entirely (e.g.
     * Angelic Bulwark's "$114214d"). Any other suffix (t/w/m/A/u/...) returns null — genuinely
     * uncertain rather than guessed, since we don't have confirmed semantics for those.
     *
     * Both "sN" branches route through findEffectByIndex() (2026-08-02) rather than a plain
     * "$spell->effects->firstWhere(...)" lookup — see that method's docblock for why: a
     * description's own spell_id record frequently doesn't carry the effect data its own text
     * references (Angelic Bulwark, Roar of Sacrifice — confirmed real, recoverable examples).
     */
    private function resolveValueToken(string $token, Spell $spell): ?float
    {
        if (preg_match('/^s(\d+)$/', $token, $m)) {
            $effect = $this->findEffectByIndex($spell, (int) $m[1]);

            return $effect ? $this->effectValue($effect) : null;
        }

        // $mN / $MN (effect min/max value) resolve against the spell's OWN effect only — never
        // findEffectByIndex()'s same-name sibling recovery. $mN backs "grant +N charges" talents
        // (Prosperity/Ice Ward/Focused Thunder: "${$m1+1} charges", own effect #1 Base Value 1 →
        // renders "2 charges" instead of the old "(varies)"). Sibling recovery is unsafe here:
        // a combo-point finisher like Eviscerate has its own effect #1 at 0/0 (real value is
        // AP-coefficient-scaled, uncaptured) but a same-name sibling carries an unrelated 35
        // (Energy cost) — pulling that in rendered a confident, wrong "35 damage per point".
        // Own-effect-only keeps the safe win and lets effectValue()'s 0/0 guard return null so
        // Pass 2's poison check falls back to "(varies)". (2026-09-06)
        if (preg_match('/^[mM](\d+)$/', $token, $m)) {
            $effect = $spell->effects->firstWhere('effect_index', (int) $m[1]);

            return $effect ? $this->effectValue($effect) : null;
        }

        if ($token === 'd') {
            return $spell->duration_seconds !== null ? (float) $spell->duration_seconds : null;
        }

        // $u / $U — "stacking up to $u times". Case-insensitive because the dumps use both.
        if ($token === 'u' || $token === 'U') {
            return $spell->max_stacks !== null ? (float) $spell->max_stacks : null;
        }

        // $proccooldown — "once every $proccooldown sec", the proc's internal cooldown; $r — the
        // spell's range, "within $r yards" (both 2026-10-18).
        if ($token === 'proccooldown') {
            return $spell->proc_cooldown_seconds !== null ? (float) $spell->proc_cooldown_seconds : null;
        }

        if ($token === 'r') {
            return $this->rangeOf($spell);
        }

        // $h — "has a $h% chance to". The percent sign is written in the prose around the token,
        // so only the number is substituted.
        if ($token === 'h') {
            return $spell->proc_chance !== null ? (float) $spell->proc_chance : null;
        }

        // $aN / $AN — effect N's radius, "all enemies within $A1 yards". Own effect only, no
        // sibling recovery: a same-named sibling is a DIFFERENT effect of the ability (the
        // damage bolt vs the visual), so its radius is a different number rather than a better
        // copy of this one, and substituting it would read as a confident wrong distance.
        if (preg_match('/^[aA](\d+)$/', $token, $m)) {
            $effect = $spell->effects->firstWhere('effect_index', (int) $m[1]);

            return $effect?->radius_yards !== null ? (float) $effect->radius_yards : null;
        }

        // $xN — effect N's chain target count, "Affects $x1 total targets".
        if (preg_match('/^x(\d+)$/', $token, $m)) {
            $effect = $spell->effects->firstWhere('effect_index', (int) $m[1]);

            return $effect?->chain_targets !== null ? (float) $effect->chain_targets : null;
        }

        // $tN — effect N's tick interval, "every $t1 sec"; $oN — its total over the duration,
        // "an additional $o1 Fire damage over $d" (2026-10-18). Own effect only, like $AN: the
        // period and the duration have to belong to the same record. A coefficient-only $oN (the
        // usual case for damage) is coefficientFor()'s, which reads it as a share of a stat.
        if (preg_match('/^([to])(\d+)$/', $token, $m)) {
            return $this->periodicToken($spell, $m[1], (int) $m[2]);
        }

        if (preg_match('/^(\d+)(s(\d+)|[aA](\d+)|x(\d+)|[to](\d+)|d|[uU]|h|r|proccooldown)$/', $token, $m)) {
            $other = $this->findSpellBySpellId((int) $m[1], $spell->patch_id);

            if (! $other) {
                return null;
            }

            $rest = $m[2];

            if ($rest === 'd') {
                return $other->duration_seconds !== null ? (float) $other->duration_seconds : null;
            }

            if ($rest === 'u' || $rest === 'U') {
                return $other->max_stacks !== null ? (float) $other->max_stacks : null;
            }

            if ($rest === 'h') {
                return $other->proc_chance !== null ? (float) $other->proc_chance : null;
            }

            if ($rest === 'r') {
                return $this->rangeOf($other);
            }

            if ($rest === 'proccooldown') {
                return $other->proc_cooldown_seconds !== null ? (float) $other->proc_cooldown_seconds : null;
            }

            if (preg_match('/^[aA](\d+)$/', $rest, $am)) {
                $effect = $other->effects->firstWhere('effect_index', (int) $am[1]);

                return $effect?->radius_yards !== null ? (float) $effect->radius_yards : null;
            }

            if (preg_match('/^x(\d+)$/', $rest, $xm)) {
                $effect = $other->effects->firstWhere('effect_index', (int) $xm[1]);

                return $effect?->chain_targets !== null ? (float) $effect->chain_targets : null;
            }

            if (preg_match('/^([to])(\d+)$/', $rest, $tm)) {
                return $this->periodicToken($other, $tm[1], (int) $tm[2]);
            }

            $effect = $this->findEffectByIndex($other, (int) $m[3]);

            return $effect ? $this->effectValue($effect) : null;
        }

        return null;
    }

    /**
     * A spell's maximum range in yards, for "$r", from the dump's raw "Range : 30 yards" (or "6 - 25
     * yards", whose second number is the maximum). Self-range spells read "0 yards" and the dump's
     * "50000 yards" means unlimited; neither is a distance a sentence means, so both stay null.
     */
    private function rangeOf(Spell $spell): ?float
    {
        if (! preg_match_all('/[\d.]+/', (string) $spell->range_yards, $m) || $m[0] === []) {
            return null;
        }
        $max = (float) end($m[0]);

        return $max > 0 && $max <= 100 ? $max : null;
    }

    /** "$tN" (the tick interval) or "$oN" (the total over the duration) of $spell's own effect N. */
    private function periodicToken(Spell $spell, string $kind, int $index): ?float
    {
        $effect = $spell->effects->firstWhere('effect_index', $index);

        if (! $effect) {
            return null;
        }

        if ($kind === 't') {
            return $this->period($effect);
        }

        $value = $this->effectValue($effect);
        $ticks = $this->ticks($spell, $effect);

        return $value !== null && $ticks !== null ? $value * $ticks : null;
    }

    /**
     * Finds effect #$index for $spell, falling back to a same-named sibling spell_id (same
     * patch) when $spell's own effect at that index is missing or carries no real value.
     *
     * Added 2026-08-02 after two confirmed real cases where a description's own $sN tokens
     * don't resolve against the spell carrying that description at all: Angelic Bulwark
     * (spell_id 114214, the real visible spellbook entry) has only 1 effect of its own, but its
     * description — inherited via a $@spelldesc pointer from spell_id 108945, a hidden internal
     * data-carrier record — references $s1/$s2/$s3, which only exist on 108945. Roar of
     * Sacrifice (spell_id 67481) is a *different* shape of the same underlying problem: no
     * pointer involved at all, its own description is literal text, but SimC's dump itself
     * splits the ability's effects across multiple same-named, non-hidden spell_id records, only
     * one of which (53480, the real Talent Entry) has the complete effect list.
     *
     * Quantified before building this (2026-08-02): 1,015 non-hidden spells dataset-wide
     * reference a $sN index missing from their own effects; 694 (68%) have a same-named sibling
     * that actually carries it, 321 (32%) don't exist anywhere in the imported data — those stay
     * unresolved exactly as before, per the "flag, don't guess" rule the rest of this resolver
     * already follows. This method only ever returns an effect with a real, non-zero value (via
     * effectValue()) — never a sibling's equally-empty effect, and never guesses which sibling is
     * "more correct" beyond "the first one that actually has real data" (same posture as
     * resolveSpellByNameAnyClass()'s own "not expected to be perfect, a wrong pick is a one-line
     * fix" precedent).
     */
    private function findEffectByIndex(Spell $spell, int $index): ?SpellEffect
    {
        $key = $spell->id.':'.$index;
        if (array_key_exists($key, $this->effectByIndexMemo)) {
            return $this->effectByIndexMemo[$key];
        }

        $own = $spell->effects->firstWhere('effect_index', $index);
        if ($own && $this->effectValue($own) !== null) {
            return $this->effectByIndexMemo[$key] = $own;
        }

        $siblings = Spell::where('name', $spell->name)
            ->where('patch_id', $spell->patch_id)
            ->where('id', '!=', $spell->id)
            ->with('effects')
            ->get();

        foreach ($siblings as $sibling) {
            $candidate = $sibling->effects->firstWhere('effect_index', $index);
            if ($candidate && $this->effectValue($candidate) !== null) {
                return $this->effectByIndexMemo[$key] = $candidate;
            }
        }

        // null, or a real (zero-valued-or-coefficient-only) effect — let effectValue()/callers decide.
        return $this->effectByIndexMemo[$key] = $own;
    }

    /**
     * Resolves a cross-spell reference (Blizzard's numeric spell_id, e.g. from "$<id>s1"/"$<id>d"
     * tokens or a $?a<id>/$?s<id> conditional) to a Spell, memoized per (spell_id, patch_id) —
     * added 2026-08-06 alongside findEffectByIndex()'s memoization, same motivation: the same
     * cross-spell reference (very often a spec's own identity-passive spell_id, pointed at by
     * dozens of that spec's other spells' description text) was being re-queried from scratch for
     * every single spell that mentioned it. $patchId of null preserves Pass 1's pre-existing
     * behavior of not filtering by patch at all (a narrower behavior change than adding a filter
     * that wasn't there before was not part of this performance pass).
     */
    private function findSpellBySpellId(int $spellId, ?int $patchId): ?Spell
    {
        $key = $spellId.':'.($patchId ?? 'null');
        if (array_key_exists($key, $this->spellBySpellIdMemo)) {
            return $this->spellBySpellIdMemo[$key];
        }

        $query = Spell::where('spell_id', $spellId);
        if ($patchId !== null) {
            $query->where('patch_id', $patchId);
        }

        return $this->spellBySpellIdMemo[$key] = $query->first();
    }

    /**
     * A bare 0 in both base_value and scaled_value usually means the real number lives in a
     * field we don't capture as a plain point value (an SP/PvP-coefficient-scaled effect, like
     * Mind Blast's — Base Value 0, Scaled Value 0, SP Coefficient 0.78336, and that coefficient
     * is what the game client actually multiplies against the caster's Spell Power to get the
     * tooltip number) — not that the effect is genuinely worth zero. Treated as unresolved
     * rather than a confidently wrong "0", per the "flag, don't guess" rule this whole resolver
     * follows. sp_coefficient is captured (2026-08-02) and used separately by
     * coefficientDisplay() for the bare-token case — this method stays deliberately narrow (a
     * real point value, or nothing) since it's also used by findEffectByIndex() to decide
     * whether an effect is "real data worth preferring."
     */
    private function effectValue(SpellEffect $effect): ?float
    {
        $value = $effect->scaled_value ?? $effect->base_value;

        return ((float) $value !== 0.0) ? (float) $value : null;
    }

    /**
     * The coefficient-based fallback for a bare "sN" or "oN" token in prose (Pass 3) — deliberately
     * the bare-token case only; Pass 2's arithmetic reads coefficients through coefficientFor().
     * Routes "sN" through the same findEffectByIndex() sibling fallback as effectValue(), so Mind
     * Blast's own coefficient (found directly) and any pointer/sibling-split case both work.
     *
     * "oN" (an over-time total, 2026-10-18) reads the spell's OWN effect only: the tick count comes
     * from that effect's own period and the spell's own duration, and a sibling's coefficient over
     * this spell's ticks would be two different records multiplied together.
     *
     * @return ?string e.g. "≈78.3% of Spell Power", "≈164% of Attack Power"; null when nothing scales.
     */
    private function coefficientDisplay(Spell $spell, int $index, bool $total = false): ?string
    {
        $effect = $total ? $spell->effects->firstWhere('effect_index', $index) : $this->findEffectByIndex($spell, $index);

        // Same type gate as scaling(): a coefficient on a Taunt or a Shapeshift is not a share of
        // anything, and this method once printed those as one.
        $scaling = $effect ? $this->scaling($effect) : null;
        $ticks = $total && $effect ? $this->ticks($spell, $effect) : 1.0;

        if ($scaling === null || $ticks === null) {
            return null;
        }

        return '≈'.$this->formatNumber($scaling[0] * $ticks * 100).'% of '.$scaling[1];
    }

    /**
     * The raw coefficient behind an "sN", "<id>sN", "oN" or "<id>oN" token, for Pass 2's
     * arithmetic, with what it is a share of: [0.78, 'Spell Power'] or [1.64, 'Attack Power'].
     *
     * The number, not the sentence — coefficientDisplay() above formats the same value for prose.
     * Every other token ($d, $u, $AN, $xN, $tN) is a duration or a count, and a coefficient has
     * nothing to do with it.
     *
     * OWN EFFECT ONLY — no findEffectByIndex() sibling recovery, and this is the whole reason the
     * first attempt printed a confident wrong number. Penance's damage bolt (47666) has effect #1
     * at Base 0 / Scaled 0 with the magnitude in sp_coefficient, so sibling recovery went looking
     * for a same-named spell carrying "a real value" and found Penance's own parent record, whose
     * effect #1 is an unrelated Dummy holding 120. The formula then rendered "≈360–1,310 Holy
     * damage" — arithmetic built on a number that means nothing. A coefficient must be read off
     * the effect the token actually names.
     *
     * A real value on that same effect still wins: null here, and resolveValueToken() takes over.
     *
     * @return ?array{0: float, 1: string}
     */
    private function coefficientFor(string $token, Spell $spell): ?array
    {
        if (preg_match('/^([so])(\d+)$/', $token, $m)) {
            return $this->ownScaling($spell, (int) $m[2], $m[1] === 'o');
        }

        if (preg_match('/^(\d+)([so])(\d+)$/', $token, $m)) {
            $other = $this->findSpellBySpellId((int) $m[1], $spell->patch_id);

            return $other ? $this->ownScaling($other, (int) $m[3], $m[2] === 'o') : null;
        }

        return null;
    }

    /** @return ?array{0: float, 1: string} */
    private function ownScaling(Spell $spell, int $index, bool $total = false): ?array
    {
        $effect = $spell->effects->firstWhere('effect_index', $index);

        if (! $effect || $this->effectValue($effect) !== null || ($scaling = $this->scaling($effect)) === null) {
            return null;
        }

        if (! $total) {
            return $scaling;
        }

        $ticks = $this->ticks($spell, $effect);

        return $ticks === null ? null : [$scaling[0] * $ticks, $scaling[1]];
    }

    /**
     * Whether an effect's magnitude is a multiple of Spell Power or Attack Power, and of which:
     * [coefficient, 'Spell Power' | 'Attack Power'], or null.
     *
     * A populated coefficient is NOT enough on its own, which the dump makes obvious once you
     * group by effect type: Taunt, Shapeshift, Change Model, Charge, Fear, Modify Block% and
     * Instant Kill all carry one. Reading those as damage produced real nonsense on the page —
     * an Evoker breath rendered "healing ≈53.5% of Spell Power injured allies in a ≈92.2% of
     * Spell Power yd cone", where the two tokens are a target count and a cone angle.
     *
     * So the type has to say the effect deals damage, heals, leeches or absorbs. Anything else
     * keeps its honest "(varies)" — a visible hole beats a confident number about an angle.
     * Attack Power since 2026-10-18 (ap_coefficient), under the same gate: Blood Boil's "Deals $s1
     * Shadow damage" is AP Coefficient 1.64 on a School Damage effect.
     *
     * @return ?array{0: float, 1: string}
     */
    private function scaling(SpellEffect $effect): ?array
    {
        if (preg_match('/^(School Damage|Direct Heal|Periodic Damage|Periodic Heal|Health Leech|Periodic Health Leech|Absorb Damage|School Absorb)/i', (string) $effect->type) !== 1) {
            return null;
        }

        if ($effect->sp_coefficient !== null && (float) $effect->sp_coefficient !== 0.0) {
            return [(float) $effect->sp_coefficient, 'Spell Power'];
        }

        if ($effect->ap_coefficient !== null && (float) $effect->ap_coefficient !== 0.0) {
            return [(float) $effect->ap_coefficient, 'Attack Power'];
        }

        return null;
    }

    /**
     * An effect's tick interval in seconds — "$tN" (2026-10-18). The dump writes it into the
     * effect's own type line, "Periodic Damage (3): fire every 2 seconds", which is stored as is,
     * so it is read from there: 911 effects carry one.
     */
    private function period(SpellEffect $effect): ?float
    {
        return preg_match('/\bevery ([\d.]+) sec/', (string) $effect->type, $m) && (float) $m[1] > 0 ? (float) $m[1] : null;
    }

    /**
     * How many ticks an over-time effect makes — what "$oN" multiplies by (SimC: amplitude × duration
     * ÷ period). Both numbers must be the record's own: the spell's duration and the effect's period.
     */
    private function ticks(Spell $spell, SpellEffect $effect): ?float
    {
        $period = $this->period($effect);

        return $period !== null && $spell->duration_seconds !== null && (float) $spell->duration_seconds > 0
            ? (float) $spell->duration_seconds / $period
            : null;
    }

    /**
     * Two evaluations of one formula, printed as one phrase.
     *
     * Identical readings collapse to a single value. Two numbers of the same kind become a range
     * written low-first — "≈279.6–975.3% of Spell Power" — which says what the formula gives with
     * none of its conditions met and with all of them met.
     *
     * A caveat worth keeping in view: those are the two ENDS this method was handed, not a proven
     * minimum and maximum over every combination. For a formula that only multiplies and adds,
     * like Penance's, they are the same thing. For one that subtracts a conditional term they
     * would not be, and the honest reading of the output stays "these two cases", not "never
     * outside this".
     *
     * Anything else — one side unresolved, or two readings that are not comparable numbers —
     * falls back to the not-met side, which is the one that asserts least.
     */
    private function mergeRange(string $low, string $high): string
    {
        if ($low === $high) {
            return $low;
        }

        $pattern = '/^≈?(-?[\d,]+(?:\.\d+)?)(.*)$/u';

        if (! preg_match($pattern, $low, $lm) || ! preg_match($pattern, $high, $hm) || $lm[2] !== $hm[2]) {
            return $low;
        }

        $lowValue = (float) str_replace(',', '', $lm[1]);
        $highValue = (float) str_replace(',', '', $hm[1]);

        if ($lowValue === $highValue) {
            return $low;
        }

        [$first, $second] = $lowValue < $highValue ? [$lm[1], $hm[1]] : [$hm[1], $lm[1]];

        return '≈'.$first.'–'.$second.$lm[2];
    }

    /** Trims to a whole number when exact, else one decimal place — matches how these tooltip
     *  values actually read in-game (percentages/seconds are rarely shown with more precision). */
    private function formatNumber(float $value): string
    {
        return rtrim(rtrim(number_format($value, 1), '0'), '.');
    }

    /**
     * Evaluates a numeric expression (already validated to contain only digits, dots, the four
     * arithmetic operators, parens, and whitespace — no letters, no `$` — before this is ever
     * called) via a small recursive-descent parser. Deliberately not eval() — this only ever
     * needs to handle the small set of simple arithmetic shapes SimC's tooltip syntax actually
     * produces (e.g. "-20000/-1000", "(5+3)/1000"), not a general expression language.
     */
    private function safeEval(string $expr): ?float
    {
        $expr = trim($expr);

        if ($expr === '' || ! preg_match('/^[\d.\s+\-*\/()]+$/', $expr)) {
            return null;
        }

        $tokens = preg_split('/\s*([+\-*\/()])\s*/', $expr, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY);
        $tokens = array_values(array_map('trim', $tokens ?: []));
        $pos = 0;

        // Deliberately a regular closure with use (&$pos), not an arrow function (fn () => ...)
        // — arrow functions in PHP always capture used variables BY VALUE at the moment the
        // closure is created, with no way to opt into by-reference capture. An earlier version
        // used `fn () => $tokens[$pos] ?? null;` here, which silently froze $pos at 0 forever:
        // every peek() call kept returning $tokens[0] regardless of how many times next() (which
        // DOES capture by reference) had actually advanced the real $pos. The practical effect
        // was that every multi-term expression's while-loop condition below (`in_array(peek(),
        // ['*','/'])` etc.) was checked against the FIRST token forever, so it only ever
        // "looped" when the first token itself happened to be an operator — never true for an
        // expression starting with a number — silently truncating evaluation to just the first
        // factor. Confirmed via safeEval('800/1000') returning 800.0 instead of 0.8 (found
        // investigating a real report: Breath of Sindragosa's "${$s3/1000}.1 sec" rendering as
        // "800.1 sec"). This bug affected every ${...} expression with more than one term
        // dataset-wide, not just this one spell.
        $peek = function () use (&$tokens, &$pos) {
            return $tokens[$pos] ?? null;
        };
        $next = function () use (&$tokens, &$pos) {
            return $tokens[$pos++] ?? null;
        };

        // Hard circuit breaker: these SimC expressions are only ever a couple of terms long
        // (confirmed against every real case in this dataset), so a call count this low can
        // never legitimately be reached — this guarantees termination regardless of whatever
        // exact input shape triggers runaway recursion, rather than relying on having traced
        // every edge case in a hand-rolled parser processing text we don't fully control.
        $calls = 0;
        $tooManyCalls = function () use (&$calls): bool {
            return ++$calls > 200;
        };

        // Recursive-descent closures need to reference each other before all are assigned;
        // bind $parseExpr/$parseFactor by reference and assign $parseFactor last, since it's
        // the one that recurses back into $parseExpr for parenthesized sub-expressions.
        $parseExpr = null;

        $parseFactor = function () use (&$parseExpr, &$parseFactor, $peek, $next, $tooManyCalls): ?float {
            if ($tooManyCalls()) {
                return null;
            }

            $tok = $peek();

            if ($tok === '-') {
                $next();
                $val = $parseFactor();

                return $val === null ? null : -$val;
            }

            if ($tok === '(') {
                $next();
                $val = $parseExpr();
                if ($peek() === ')') {
                    $next();
                }

                return $val;
            }

            if ($tok === null || ! is_numeric($tok)) {
                return null;
            }
            $next();

            return (float) $tok;
        };

        $parseTerm = function () use (&$parseFactor, $peek, $next): ?float {
            $value = $parseFactor();
            while ($value !== null && in_array($peek(), ['*', '/'], true)) {
                $op = $next();
                $rhs = $parseFactor();
                if ($rhs === null) {
                    return null;
                }
                $value = $op === '*' ? $value * $rhs : ($rhs != 0 ? $value / $rhs : null);
            }

            return $value;
        };

        $parseExpr = function () use (&$parseTerm, $peek, $next): ?float {
            $value = $parseTerm();
            while ($value !== null && in_array($peek(), ['+', '-'], true)) {
                $op = $next();
                $rhs = $parseTerm();
                if ($rhs === null) {
                    return null;
                }
                $value = $op === '+' ? $value + $rhs : $value - $rhs;
            }

            return $value;
        };

        try {
            return $parseExpr();
        } catch (\Throwable) {
            return null;
        }
    }

    /** @return array<int, int> talent_tree ids relevant to this build (class, spec, hero). */
    private function buildTreeIds(ModuleGameBuild $build): array
    {
        return $this->buildTreeIdsFor($build->class_id, $build->specialization_id, $build->hero_talent_tree_id);
    }

    /**
     * @return array<int, int> talent_tree ids relevant to the given class/spec/hero-tree.
     *
     * The spec/hero-tree OR-branches are only added when a real id is given — talent_trees.
     * spec_id is nullable and shared by hero trees (tracked separately via the
     * talent_tree_specializations pivot, not this column), so an unconditional
     * `orWhere('spec_id', null)` would silently match every hero tree in the whole class when
     * specId is null (the opponent-context case) rather than correctly matching nothing extra.
     */
    private function buildTreeIdsFor(?int $classId, ?int $specId, ?int $heroTreeId): array
    {
        if ($classId === null) {
            return [];
        }

        $key = $classId.':'.$specId.':'.$heroTreeId;
        if (array_key_exists($key, $this->treeIdsMemo)) {
            return $this->treeIdsMemo[$key];
        }

        return $this->treeIdsMemo[$key] = TalentTree::where(function ($q) use ($classId, $specId, $heroTreeId) {
            $q->where(fn ($q2) => $q2->where('class_id', $classId)->where('type', 'class'));

            if ($specId !== null) {
                $q->orWhere('spec_id', $specId);
            }

            if ($heroTreeId !== null) {
                $q->orWhere('id', $heroTreeId);
            }
        })->pluck('id')->all();
    }

    /**
     * A spell counts as a generic baseline aura when its own name literally *is* the class
     * name or "{Spec} {Class}" (e.g. "Priest", "Discipline Priest") — the recognizable, always-
     * on passive-aura naming convention confirmed repeatedly across this dataset. Name-based
     * rather than attribute-based (e.g. "Hidden") because plenty of real talents are also
     * Hidden/Do Not Display — the name pattern is the one reliable signal specific to this case.
     */
    private function genericBaselineAuraCheckerFor(?int $classId, ?int $specId): \Closure
    {
        $key = $classId.':'.$specId;
        if (array_key_exists($key, $this->baselineCheckerMemo)) {
            return $this->baselineCheckerMemo[$key];
        }

        $className = $classId ? GameClass::find($classId)?->name : null;
        $specName = $specId ? Specialization::find($specId)?->name : null;

        return $this->baselineCheckerMemo[$key] = function (Spell $s) use ($className, $specName) {
            if ($className !== null && $s->name === $className) {
                return true;
            }

            return $className !== null && $specName !== null && $s->name === "{$specName} {$className}";
        };
    }
}
