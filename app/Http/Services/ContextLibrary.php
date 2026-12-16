<?php

namespace App\Http\Services;

use App\Models\GameClass;
use App\Models\Patch;
use App\Models\Spell;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Context from outside the games (docs/context.md, 2026-12-16): Blizzard's posts, read by
 * context:refresh on Chriso's PC into data/context/entries/, one JSON file a post, committed and
 * deployed like the spell data. Each entry is dated and its facts are tagged (game, class, the
 * abilities or items named), so they can sit beside games, spell changes and prices.
 *
 * The files are the store: no table. The site reads them through a cache keyed by the folder's
 * signature, so a deploy that adds an entry shows it at once.
 *
 * Context is what was said, by whom and when. Pages show it beside a measurement and never as the
 * reason for one (docs/context.md, "How we show it").
 */
class ContextLibrary
{
    public const GAMES = ['retail', 'forever'];

    public const KINDS = ['hotfixes', 'class-tuning', 'patch-notes', 'ptr-notes', 'known-issues', 'announcement', 'event', 'other'];

    public const ABOUT = ['class', 'pvp', 'item', 'profession', 'raid', 'dungeon', 'economy', 'event', 'system'];

    public const CHANGES = ['buff', 'nerf', 'change', 'fix', 'new', 'removed'];

    private string $root;

    private string $snapshots;

    public function __construct(?string $root = null, ?string $snapshots = null)
    {
        $this->root = $root ?? base_path('data/context');
        $this->snapshots = $snapshots ?? storage_path('app/context-snapshots');
    }

    /** The last text read of each post, on the PC only (not in git): context:refresh diffs against it. */
    public function snapshotDir(): string
    {
        return $this->snapshots;
    }

    public function root(): string
    {
        return $this->root;
    }

    public function entriesDir(): string
    {
        return $this->root.'/entries';
    }

    /** Keys of posts already read, whether they became an entry or were judged not to matter. */
    public function seen(): array
    {
        $file = $this->root.'/seen.json';
        $seen = is_file($file) ? (json_decode((string) file_get_contents($file), true) ?: []) : [];
        // Entries stand in for a lost seen.json: the newest read of each post.
        foreach (array_reverse($this->all()) as $entry) {
            if (! isset($seen[$entry['source']['key']]) || ($seen[$entry['source']['key']]['from'] ?? null) === 'entry') {
                $seen[$entry['source']['key']] = ['hash' => $entry['source']['hash'] ?? null, 'from' => 'entry'];
            }
        }

        return $seen;
    }

    /** Remember a post as read at this text (its hash), and what came of it. */
    public function markSeen(string $key, string $why, string $hash): void
    {
        $file = $this->root.'/seen.json';
        $seen = is_file($file) ? (json_decode((string) file_get_contents($file), true) ?: []) : [];
        $seen[$key] = ['hash' => $hash, 'at' => now()->toIso8601String(), 'why' => $why];
        ksort($seen);
        file_put_contents($file, json_encode($seen, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n");
    }

    /** Write one entry; returns its file name. */
    public function write(array $entry): string
    {
        if (! is_dir($this->entriesDir())) {
            mkdir($this->entriesDir(), 0775, true);
        }
        $name = $entry['id'].'.json';
        file_put_contents($this->entriesDir().'/'.$name, json_encode($entry, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n");

        return $name;
    }

    /**
     * Every entry, newest first, as stored.
     *
     * @return list<array>
     */
    public function all(): array
    {
        $entries = [];
        foreach (glob($this->entriesDir().'/*.json') ?: [] as $file) {
            $entry = json_decode((string) file_get_contents($file), true);
            if (is_array($entry) && isset($entry['id'], $entry['published'], $entry['source']['key'])) {
                $entries[] = $entry;
            }
        }
        usort($entries, fn ($a, $b) => strcmp($b['published'], $a['published']) ?: strcmp($a['id'], $b['id']));

        return $entries;
    }

    /**
     * The newest entries for a page, each fact's named abilities linked to our spells where the
     * name is one of its class's spells on the current patch (retail only; Forever's abilities are
     * not in the spells table).
     *
     * @return list<array>
     */
    public function forPage(int $limit = 40): array
    {
        $signature = $this->signature();
        $patch = (int) Patch::where('is_current', true)->value('id');

        return Cache::remember("context-page:{$signature}:{$patch}:{$limit}", now()->addDay(), function () use ($limit, $patch) {
            $entries = array_slice($this->all(), 0, $limit);

            return $this->link($entries, $patch);
        });
    }

    /**
     * Forever's facts as dated events, oldest first: a fact's own date where the post gives one (a
     * hotfix list kept by day), else the post's; a date corrected by hand carries a note saying why.
     *
     * @return list<array{d: int, text: string, names: list<string>, about: string, change: string, title: string, url: string}>
     */
    public function foreverEvents(): array
    {
        $events = [];
        foreach ($this->all() as $entry) {
            foreach ($entry['facts'] ?? [] as $fact) {
                if (($fact['game'] ?? $entry['game']) !== 'forever') {
                    continue;
                }
                $events[] = [
                    'd' => (int) str_replace('-', '', $fact['date'] ?? substr($entry['published'], 0, 10)),
                    'text' => $fact['text'], 'names' => $fact['names'] ?? [], 'about' => $fact['about'], 'change' => $fact['change'],
                    'title' => $entry['title'], 'url' => $entry['source']['url'],
                ];
            }
        }
        usort($events, fn ($a, $b) => $a['d'] <=> $b['d']);

        return $events;
    }

    /**
     * Forever's posts for the app's From Blizzard tab and its item pages (2026-12-16, Chriso: "not
     * loaded into wow memory", so the addon never carries them). Newest post first; only its Forever
     * facts, each with its day `d` (yyyymmdd: the fact's own date, else the post's), `keys` (the names
     * it mentions, lowercased, curly apostrophes straightened, as the app matches an item's name) and
     * `every` (a raid opening in an announcement, which sits on every item's page; a hotfix to a raid
     * quest names its own items).
     *
     * @return list<array{id: string, published: string, title: string, kind: string, summary: string, url: string, facts: list<array>}>
     */
    public function forApp(): array
    {
        return Cache::remember('context-app:'.$this->signature(), now()->addDay(), fn () => $this->appPosts());
    }

    /** The entries folder as it stands: it changes when a deploy adds or edits an entry. */
    private function signature(): string
    {
        $files = glob($this->entriesDir().'/*.json') ?: [];

        return md5($this->entriesDir().'|'.implode('|', array_map(fn ($f) => basename($f).':'.filesize($f).':'.filemtime($f), $files)));
    }

    private function appPosts(): array
    {
        $posts = [];
        foreach ($this->all() as $entry) {
            $facts = [];
            foreach ($entry['facts'] ?? [] as $fact) {
                if (($fact['game'] ?? $entry['game']) !== 'forever') {
                    continue;
                }
                $facts[] = [
                    'd' => (int) str_replace('-', '', $fact['date'] ?? substr($entry['published'], 0, 10)),
                    'text' => $fact['text'], 'about' => $fact['about'], 'change' => $fact['change'], 'class' => $fact['class'] ?? null,
                    'keys' => array_values(array_map(fn ($n) => self::nameKey((string) $n), $fact['names'] ?? [])),
                    'note' => $fact['note'] ?? null,
                    'every' => $entry['kind'] === 'announcement' && $fact['about'] === 'raid' && $fact['change'] === 'new',
                ];
            }
            if ($facts !== []) {
                $posts[] = [
                    'id' => $entry['id'], 'published' => substr($entry['published'], 0, 10), 'title' => $entry['title'],
                    'kind' => $entry['kind'], 'summary' => $entry['summary'], 'url' => $entry['source']['url'],
                    'facts' => $facts,
                ];
            }
        }

        return $posts;
    }

    /**
     * Forever's facts by each name they mention (nameKey), newest first, for Crafting Profits: a craft
     * shows the changes that name it (2026-12-16). Unlike the app's item pages, a raid opening is not added to every one.
     *
     * @return array<string, list<array{d: int, text: string, title: string, url: string}>>
     */
    public function foreverByName(): array
    {
        $byName = [];
        foreach ($this->forApp() as $post) {
            foreach ($post['facts'] as $fact) {
                foreach (array_unique($fact['keys']) as $key) {
                    $byName[$key][] = ['d' => $fact['d'], 'text' => $fact['text'], 'title' => $post['title'], 'url' => $post['url']];
                }
            }
        }
        foreach ($byName as &$facts) {
            usort($facts, fn ($a, $b) => $b['d'] <=> $a['d']);
        }
        unset($facts);

        return $byName;
    }

    /** An item or ability name as facts and the app compare it: lowercased, curly apostrophes straightened. */
    public static function nameKey(string $name): string
    {
        return mb_strtolower(str_replace(['’', '‘'], "'", trim($name)));
    }

    /** Adds `spells` (name => [id, icon]) to each retail fact that names one. */
    private function link(array $entries, int $patch): array
    {
        $classIds = [];
        foreach (GameClass::pluck('id', 'name') as $name => $id) {
            $classIds[mb_strtolower($name)] = (int) $id;
        }
        $wanted = [];
        foreach ($entries as $entry) {
            foreach ($entry['facts'] ?? [] as $fact) {
                if (($fact['game'] ?? $entry['game']) === 'retail' && ($fact['names'] ?? []) !== []) {
                    array_push($wanted, ...$fact['names']);
                }
            }
        }
        $wanted = array_values(array_unique($wanted));
        if ($wanted === [] || $patch === 0) {
            return $entries;
        }

        // Every copy of each name, with the classes it is available to. A name can be several id
        // copies (rule 3): prefer one in the spellbook, then one with an icon, then the lowest id.
        $copies = Spell::where('patch_id', $patch)->whereIn('name', $wanted)
            ->get(['id', 'spell_id', 'name', 'icon_name', 'not_in_spellbook', 'is_passive']);
        $classesOf = [];
        foreach (DB::table('spell_class_availability')->whereIn('spell_id', $copies->pluck('id'))->select('spell_id', 'class_id')->get() as $row) {
            $classesOf[$row->spell_id][(int) $row->class_id] = true;
        }
        $byName = $copies->groupBy('name')->map(fn ($list) => $list->sortBy([
            fn ($a, $b) => ((int) $a->not_in_spellbook) <=> ((int) $b->not_in_spellbook),
            fn ($a, $b) => ($b->icon_name ? 1 : 0) <=> ($a->icon_name ? 1 : 0),
            fn ($a, $b) => $a->spell_id <=> $b->spell_id,
        ])->values());

        foreach ($entries as &$entry) {
            foreach ($entry['facts'] as &$fact) {
                $fact['spells'] = [];
                if (($fact['game'] ?? $entry['game']) !== 'retail') {
                    continue;
                }
                $class = $classIds[mb_strtolower((string) ($fact['class'] ?? ''))] ?? null;
                foreach ($fact['names'] ?? [] as $name) {
                    // Only a copy available to the fact's class, so "Shield" in a Warrior line
                    // never links a Priest spell; a fact with no class links nothing.
                    $spell = $class === null ? null : ($byName[$name] ?? collect())->first(fn ($s) => isset($classesOf[$s->id][$class]));
                    if ($spell) {
                        $fact['spells'][$name] = ['id' => $spell->id, 'icon' => $spell->icon_name];
                    }
                }
            }
            unset($fact);
        }
        unset($entry);

        return $entries;
    }
}
