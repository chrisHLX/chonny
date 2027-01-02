<?php

namespace App\Support;

use App\Http\Services\ModuleSpellReferenceService;
use App\Models\ModuleGameBuild;
use App\Models\Patch;
use App\Models\Spell;

/**
 * What a click on an ability shows: its description and its cooldown, charges and arena duration.
 * One place for the desktop app's comp pages (CompLibraryService) and the website's spec guides
 * (2026-10-17), so both say the same thing about a spell.
 *
 * The text is the one the site's own pages show: a spec kit's, resolved against that spec's build,
 * for any copy of the spell a kit holds; else the base spell resolved with no spec. Text that would
 * still carry an unresolved formula is left out rather than shown raw (CLAUDE.md, "done").
 *
 * Kept across requests (SpellDataCache): a public page must not resolve descriptions per view.
 */
class SpellTips
{
    /** @var array<string, array{text: ?string, facts: string}|null> */
    private array $memo = [];

    /** @var array<int, array{text: ?string, cd: ?float}>|null every kit's spells, by internal spell id */
    private ?array $kitEntries = null;

    public function __construct(private ModuleSpellReferenceService $spells) {}

    /** @return array{text: ?string, facts: string}|null */
    public function for(string $name): ?array
    {
        if (! array_key_exists($name, $this->memo)) {
            $this->memo[$name] = SpellDataCache::remember('spell-tip:'.md5($name), [__FILE__], fn () => $this->compute($name));
        }

        return $this->memo[$name];
    }

    /**
     * @param  array<int, string>  $names
     * @return array<string, array{text: ?string, facts: string}> the names that have a tip
     */
    public function forMany(array $names): array
    {
        $out = [];
        foreach (array_unique($names) as $name) {
            if ($tip = $this->for($name)) {
                $out[$name] = $tip;
            }
        }

        return $out;
    }

    private function compute(string $name): ?array
    {
        // The pressable copy with a description, as the site prefers (CLAUDE.md rule 3).
        $spell = Spell::query()
            ->where('patch_id', Patch::where('is_current', true)->value('id'))
            ->where('name', $name)
            ->orderByRaw("description is null or description = ''")->orderBy('is_passive')->orderBy('not_in_spellbook')
            ->first();
        if (! $spell) {
            return null;
        }

        $kit = null;
        foreach (Spell::query()->where('patch_id', $spell->patch_id)->where('name', $name)->pluck('id') as $id) {
            if ($kit = $this->kitEntries()[$id] ?? null) {
                break;
            }
        }
        $text = $kit['text'] ?? null;
        if ($text === null) {
            try {
                $text = $this->spells->resolveDescription($spell, new ModuleGameBuild([]))['text'] ?? null;
            } catch (\Throwable) {
                $text = null;
            }
        }
        $text = self::plain((string) $text);

        $num = fn ($v) => rtrim(rtrim(number_format((float) $v, 1), '0'), '.');
        $cooldown = $kit['cd'] ?? $spell->cooldown_seconds;
        $facts = array_filter([
            $cooldown > 0 ? $num($cooldown).'s cooldown' : null,
            $spell->charges > 1 ? $spell->charges.' charges' : null,
            $spell->pvp_duration_seconds > 0 ? 'lasts '.$num($spell->pvp_duration_seconds).'s in arena'
                // Said once: the text's own length is the buff's, the record's can be another copy's (Incarnation, 15 and 30).
                : ($spell->duration_seconds > 0 && $spell->duration_seconds < 60 && ! str_contains((string) $text, ' sec') ? 'lasts '.$num($spell->duration_seconds).'s' : null),
        ]);

        return ($text === null && ! $facts) ? null : ['text' => $text, 'facts' => implode(' · ', $facts)];
    }

    /**
     * A description fit to read. A value the resolver could not work out reads "(varies)" (2026-10-17, for the public
     * spec guides): the number goes and the rest stays while it is still true without it (2027-01-02, for the cards'
     * tooltips), else the sentence goes. Null when the first sentence, what the ability does, can't be kept.
     */
    public static function plain(string $text): ?string
    {
        $text = trim(preg_replace('/\s+/', ' ', strip_tags($text)));
        // A finisher's table, a line a combo point: "Damage and duration increased per combo point" has said it.
        $text = preg_replace('/[:.]?\s*1 point\s*:.*$/', '.', $text);
        $text = preg_replace([
            '/\s*\(varies by[^)]*\)/',
            '/,? (?:and|or) [^,.]*(?:next \(varies\)|another \(varies\)|\(varies\)%)[^,.]*/',
            '/ (?:by(?: up to)?|within) \(varies\)(?:%| yards)?/',
            '/\(varies\) (?=(?:\w+ ){0,2}(?:damage|healing)\b)/',
            // "reducing damage taken by (varies)%. for 6.": the data's own stray full stop.
            '/\. (?=for \d)/',
        ], ['', '', '', '', ' '], $text);
        // The data gives a length as a bare number where the game adds the unit: "for 15, causing", "Lasts 8."
        // "Healing an ally for 1.6" is an amount, so it is left alone.
        $text = preg_replace_callback('/(\bheal(?:s|ing)?(?: \w+){0,4} )?\b(for|lasts|over|up to|every|after) (\d+(?:\.\d+)?)(?=[.,;:](?!\d)|$| (?:and|or|while|when|after|if|to)\b)/i',
            fn ($m) => $m[1] !== '' && strtolower($m[2]) === 'for' ? $m[0] : $m[0].' sec', $text);

        $sentences = preg_split('/(?<=[.!])\s+(?=[A-Z])/', trim($text));
        $bad = fn (string $s) => (bool) preg_match('/\$[\w{]|\(varies/', $s);
        if (trim($sentences[0], ' .') === '' || $bad($sentences[0])) {
            return null;
        }

        return implode(' ', array_filter($sentences, fn ($s) => ! $bad($s)));
    }

    /**
     * Every precomputed spec kit's description and cooldown, by internal spell id (the kits carry
     * internal ids: CLAUDE.md rule 32). Read once per process, only when a tip is not cached.
     */
    private function kitEntries(): array
    {
        if ($this->kitEntries !== null) {
            return $this->kitEntries;
        }
        $this->kitEntries = [];
        foreach (glob(base_path('data/spell-kits/*/*.json')) ?: [] as $file) {
            foreach (json_decode((string) file_get_contents($file), true)['entries'] ?? [] as $e) {
                $this->kitEntries[$e['spellId']] ??= ['text' => $e['description']['text'] ?? null, 'cd' => $e['cooldown']['seconds'] ?? null];
            }
        }

        return $this->kitEntries;
    }
}
