<?php

namespace App\Console\Commands;

use App\Console\Concerns\ShipsFromThisPc;
use App\Http\Services\ContextLibrary;
use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use Throwable;

/**
 * The context check (docs/context.md, 2026-12-16), run by Task Scheduler on Chriso's PC every 3–4
 * days: Blizzard's new posts become dated entries in data/context/entries/, committed and deployed.
 *
 *  1. Skip unless the repo is clean, on production's branch and level with GitHub (it commits).
 *  2. Find Blizzard's posts through Wowhead's blue tracker and MMO-Champion (whose articles link
 *     Blizzard's originals, and carry Forever's posts, which Wowhead's tracker mostly doesn't).
 *  3. Read each post from Blizzard: the forum topic's JSON (first post, by staff) or the news
 *     article's page. Blizzard edits posts as hotfixes pile up (one Forever hotfix article ran from
 *     11 to 15 December under one id), so each post's text is hashed; a changed post is read again
 *     and only its new lines go to the reader.
 *  4. Claude Code (`claude -p`, no tools, a JSON schema) writes the summary and the facts in its
 *     own words: data/context/README.md has the entry's shape. Nothing of Blizzard's text is
 *     committed; the last text read of each post is kept in storage/app/context-snapshots/ (not in
 *     git) only to find new lines next time.
 *  5. Commit data/context, push, deploy, then the server emails what was added (ops:context-report).
 *
 *   php artisan context:refresh --dry-run            # find and fetch only: what would be read
 *   php artisan context:refresh --no-deploy          # read and write entries here, ship nothing
 *   php artisan context:refresh --url=<blizzard url> # read one post (a backfill), ignoring --since
 */
class ContextRefresh extends Command
{
    use ShipsFromThisPc;

    protected $signature = 'context:refresh
        {--dry-run : Find and fetch posts, read nothing, write nothing}
        {--no-deploy : Read and write entries here, but commit, push and deploy nothing}
        {--url=* : Read these Blizzard posts (forum or news links), whatever their date}
        {--since=14 : Skip posts published more than this many days ago}
        {--limit=15 : At most this many posts read by Claude in one run}
        {--model=sonnet : The model claude -p reads with}
        {--claude= : Path to the claude executable (found if not given)}';

    protected $description = 'Every 3-4 days: read Blizzard\'s new posts into dated context entries, commit, deploy, email';

    public const FEEDS = [
        'wowhead' => 'https://www.wowhead.com/blue-tracker?rss',
        'mmo-champion' => 'https://www.mmo-champion.com/external.php?do=rss&type=newcontent&sectionid=1&days=120&count=30',
    ];

    private const AGENT = 'Mozilla/5.0 (compatible; MindCollector context reader; +https://mindcollector.com)';

    /** Titles worth a read. Anything else (shop bundles, raid feedback threads) is passed over. */
    private const WORTH = '/hotfix|tuning|class|patch|development notes|known issues|pvp|arena|season|forever|profession|recipe|raid|dungeon|balance|changes|update|maintenance|ptr|beta|roadmap|road ahead/i';

    private const NOT_WORTH = '/^feedback:|bundle|short story|play with the blues|celebration|twitch drops|trading post|shop|sale\b|community council/i';

    /** The most text sent to the reader for one post. */
    private const MAX_TEXT = 150000;

    public function handle(ContextLibrary $library): int
    {
        $this->line('Context check, '.now()->toDateTimeString());
        try {
            return $this->refresh($library);
        } catch (Throwable $e) {
            return $this->finish('failed', [], 'stopped by an error: '.$e->getMessage());
        }
    }

    private function refresh(ContextLibrary $library): int
    {
        $ship = ! $this->option('no-deploy') && ! $this->option('dry-run');
        if ($ship && ($skip = $this->repoProblem())) {
            return $this->finish('skipped', [], $skip);
        }

        $candidates = $this->option('url') !== []
            ? array_values(array_filter(array_map(fn ($u) => $this->blizzardLink($u, 'by hand'), $this->option('url'))))
            : $this->discover();
        $this->line(count($candidates).' Blizzard posts found.');

        $seen = $library->seen();
        $since = now()->subDays((int) $this->option('since'));
        $claude = $this->option('dry-run') ? null : $this->claudePath();
        $added = [];
        $read = 0;
        $problems = [];

        // 1. Fetch, and keep the posts that are new or changed and worth a read.
        $queue = [];
        foreach ($candidates as $c) {
            try {
                $post = $this->fetch($c);
            } catch (Throwable $e) {
                $problems[] = "{$c['url']}: ".$e->getMessage();
                $this->warn("  could not fetch {$c['url']}: ".$e->getMessage());

                continue;
            }
            if ($post === null) {
                continue;
            }
            $hash = md5($post['text']);
            if (($seen[$c['key']]['hash'] ?? null) === $hash) {
                continue;
            }
            if (! $post['staff']) {
                $this->line("  not a Blizzard post: {$post['title']}");
                $this->option('dry-run') || $library->markSeen($c['key'], 'not a Blizzard post', $hash);

                continue;
            }
            if ($this->option('url') === [] && (! preg_match(self::WORTH, $post['title']) || preg_match(self::NOT_WORTH, $post['title']))) {
                $this->line("  passed over: {$post['title']}");
                $this->option('dry-run') || $library->markSeen($c['key'], 'title passed over', $hash);

                continue;
            }
            if ($this->option('url') === [] && $post['published'] < $since && ! isset($seen[$c['key']])) {
                continue;
            }

            // A post read before and changed since: only its new lines.
            $snapshot = $library->snapshotDir().'/'.$c['key'].'.txt';
            $text = $post['text'];
            $update = is_file($snapshot);
            if ($update) {
                $old = array_flip(array_map('trim', explode("\n", (string) file_get_contents($snapshot))));
                $text = implode("\n", array_filter(explode("\n", $post['text']), fn ($l) => trim($l) !== '' && ! isset($old[trim($l)])));
                if (trim($text) === '') {
                    // Changed, but no line is new (spacing, order): nothing to read.
                    if (! $this->option('dry-run')) {
                        file_put_contents($snapshot, $post['text']);
                        $library->markSeen($c['key'], 'changed, no new lines', $hash);
                    }

                    continue;
                }
            }
            $queue[] = compact('c', 'post', 'hash', 'text', 'update', 'snapshot');
        }

        // 2. One post, one read. Blizzard puts some posts up twice, as a news article and as a
        // forum topic ("Hotfixes: December 15" and the forum's "Midnight Hotfixes - December 15"):
        // when most of the shorter's lines are in the other, the longer is kept (a news article can
        // be a teaser for the forum's full post).
        $lines = fn ($text) => array_flip(array_filter(array_map('trim', explode("\n", $text)), fn ($l) => mb_strlen($l) > 25));
        usort($queue, fn ($a, $b) => [strlen($b['post']['text']), $b['c']['kind'] === 'news'] <=> [strlen($a['post']['text']), $a['c']['kind'] === 'news']);
        // Posts read on earlier runs count too: a forum copy can change on a day its article doesn't.
        $earlier = [];
        foreach (glob($library->snapshotDir().'/*.txt') ?: [] as $file) {
            $earlier[basename($file, '.txt')] = $lines((string) file_get_contents($file));
        }
        $kept = [];
        $title = fn ($p) => preg_replace('/[^a-z0-9]+/', ' ', mb_strtolower($p['title']));
        foreach ($queue as $q) {
            foreach ($kept as $k) {
                if ($title($k['post']) === $title($q['post']) && abs($k['post']['published']->diffInDays($q['post']['published'])) <= 3) {
                    $this->line("  same post as {$k['c']['key']}: {$q['post']['title']}");
                    $this->option('dry-run') || $library->markSeen($q['c']['key'], 'same post as '.$k['c']['key'], $q['hash']);

                    continue 2;
                }
            }
            $mine = $lines($q['post']['text']);
            $others = array_map(fn ($k) => [$k['c']['key'], $lines($k['post']['text'])], $kept);
            foreach ($earlier as $key => $theirs) {
                $others[] = [$key, $theirs];
            }
            foreach ($others as [$key, $theirs]) {
                $smaller = min(count($mine), count($theirs));
                if ($key !== $q['c']['key'] && $smaller > 0 && count(array_intersect_key($mine, $theirs)) / $smaller >= 0.6) {
                    $this->line("  same post as {$key}: {$q['post']['title']}");
                    $this->option('dry-run') || $library->markSeen($q['c']['key'], 'same post as '.$key, $q['hash']);

                    continue 2;
                }
            }
            $kept[] = $q;
        }
        usort($kept, fn ($a, $b) => $a['post']['published'] <=> $b['post']['published']);

        // 3. Read.
        foreach ($kept as ['c' => $c, 'post' => $post, 'hash' => $hash, 'text' => $text, 'update' => $update, 'snapshot' => $snapshot]) {
            $this->info('  '.($update ? 'changed' : 'new').": {$post['title']} ({$post['published']->toDateString()}, ".strlen($text).' chars)');
            if ($this->option('dry-run')) {
                continue;
            }
            if ($read >= (int) $this->option('limit')) {
                $this->warn('Reached --limit; the rest wait for the next run.');
                break;
            }

            $read++;
            try {
                $reading = $this->readWithClaude($claude, $post, mb_substr($text, 0, self::MAX_TEXT), $update);
            } catch (Throwable $e) {
                $problems[] = "{$post['title']}: ".$e->getMessage();
                $this->warn('    the reader failed: '.$e->getMessage());

                continue;
            }
            if (! is_dir(dirname($snapshot))) {
                mkdir(dirname($snapshot), 0775, true);
            }
            file_put_contents($snapshot, $post['text']);

            if (! ($reading['relevant'] ?? false) || ($reading['facts'] ?? []) === []) {
                $this->line('    nothing for retail or Forever players: '.($reading['why'] ?? ''));
                $library->markSeen($c['key'], 'read: '.($reading['why'] ?? 'not relevant'), $hash);

                continue;
            }
            $entry = $this->entry($library, $c, $post, $reading, $hash, $update);
            $library->write($entry);
            $library->markSeen($c['key'], 'entry '.$entry['id'], $hash);
            $added[] = $entry['id'];
            $this->line('    '.count($entry['facts']).' facts -> '.$entry['id']);
        }

        if ($this->option('dry-run')) {
            return self::SUCCESS;
        }
        $note = $problems === [] ? '' : count($problems).' posts could not be read: '.implode('; ', array_slice($problems, 0, 3));
        if (! $ship) {
            $this->info(count($added).' entries written; --no-deploy, so nothing committed.');

            return self::SUCCESS;
        }
        if (trim($this->git(['status', '--porcelain', '--', 'data/context'])) === '') {
            return $this->finish('none', [], $note);
        }
        $this->line($this->commitPushDeploy(['data/context'], 'Context: '.count($added).' Blizzard '.Str::plural('post', count($added))." (context check)\n\n"
            ."context:refresh, read by claude -p ({$this->option('model')}).".($added !== [] ? "\n\n- ".implode("\n- ", $added) : '')));

        return $this->finish($added === [] ? 'none' : 'added', $added, $note);
    }

    /** Record the outcome on the server, which emails it. */
    private function finish(string $result, array $ids, string $note): int
    {
        $this->line("Result: {$result}".($ids !== [] ? ' ('.count($ids).' entries)' : '').($note !== '' ? " ({$note})" : ''));
        if ($this->option('dry-run') || $this->option('no-deploy')) {
            return $result === 'failed' ? self::FAILURE : self::SUCCESS;
        }
        $args = '--result='.escapeshellarg($result)
            .($ids !== [] ? ' --ids='.escapeshellarg(implode(',', $ids)) : '')
            .($note !== '' ? ' --note='.escapeshellarg($note) : '');
        try {
            $this->line($this->serverArtisan('ops:context-report '.$args));
        } catch (Throwable $e) {
            $this->error('Could not reach the server to send the email: '.$e->getMessage());
        }

        return $result === 'failed' ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Blizzard's posts linked from the feeds, newest first, one per post.
     *
     * @return list<array{key: string, kind: string, id: string, url: string, via: string}>
     */
    private function discover(): array
    {
        $found = [];
        foreach (self::FEEDS as $name => $feed) {
            try {
                $xml = simplexml_load_string(Http::withUserAgent(self::AGENT)->timeout(30)->get($feed)->throw()->body(), null, LIBXML_NOCDATA);
            } catch (Throwable $e) {
                $this->warn("Feed {$name} could not be read: ".$e->getMessage());

                continue;
            }
            foreach ($xml->channel->item ?? [] as $item) {
                $links = [(string) $item->link];
                $body = (string) ($item->children('content', true)->encoded ?? '') ?: (string) $item->description;
                if (preg_match_all('/href="([^"]+)"/', $body, $m)) {
                    array_push($links, ...$m[1]);
                }
                foreach ($links as $link) {
                    if (($c = $this->blizzardLink(html_entity_decode($link), (string) $item->link)) && ! isset($found[$c['key']])) {
                        $found[$c['key']] = $c;
                    }
                }
            }
        }

        return array_values($found);
    }

    /**
     * A link to one of Blizzard's posts, or a tracker's page for one, as the post it is. Only the
     * US forums: the EU forums repeat the same posts under other ids.
     */
    public function blizzardLink(string $url, string $via): ?array
    {
        $forum = fn ($id) => ['key' => "forum-us-{$id}", 'kind' => 'forum', 'id' => $id, 'url' => "https://us.forums.blizzard.com/en/wow/t/{$id}", 'via' => $via];
        $news = fn ($id) => ['key' => "news-{$id}", 'kind' => 'news', 'id' => $id, 'url' => "https://worldofwarcraft.blizzard.com/en-us/news/{$id}", 'via' => $via];

        return match (true) {
            (bool) preg_match('#//us\.forums\.blizzard\.com/en/wow/t/(?:[a-z0-9-]*[a-z][a-z0-9-]*/)?(\d+)#i', $url, $m) => $forum($m[1]),
            (bool) preg_match('#wowhead\.com/blue-tracker/topic/us/(\d+)#', $url, $m) => $forum($m[1]),
            (bool) preg_match('#worldofwarcraft\.blizzard\.com/[a-z]{2}-[a-z]{2}/news/(\d+)#', $url, $m) => $news($m[1]),
            (bool) preg_match('#news\.blizzard\.com/[a-z]{2}-[a-z]{2}/(?:article/)?(\d{5,})#', $url, $m) => $news($m[1]),
            (bool) preg_match('#wowhead\.com/blue-tracker/news/us/(\d+)#', $url, $m) => $news($m[1]),
            default => null,
        };
    }

    /**
     * The post from Blizzard: title, date, author, whether staff wrote it, and its text with
     * headings and list items kept as lines. Null when it is gone.
     */
    private function fetch(array $c): ?array
    {
        if ($c['kind'] === 'forum') {
            $response = Http::withUserAgent(self::AGENT)->timeout(30)->get("https://us.forums.blizzard.com/en/wow/t/{$c['id']}.json");
            if ($response->status() === 404) {
                return null;
            }
            $topic = $response->throw()->json();
            $first = $topic['post_stream']['posts'][0] ?? null;
            if (! $first) {
                return null;
            }

            return [
                'title' => trim((string) ($topic['title'] ?? $topic['fancy_title'] ?? '')),
                'published' => now()->parse($first['created_at']),
                'updated' => isset($first['updated_at']) ? now()->parse($first['updated_at']) : null,
                'author' => (string) ($first['name'] ?: $first['username']),
                'staff' => (bool) ($first['staff'] ?? false),
                'text' => $this->text((string) $first['cooked']),
            ];
        }

        $response = Http::withUserAgent(self::AGENT)->timeout(30)->get($c['url']);
        if ($response->status() === 404) {
            return null;
        }
        $html = $response->throw()->body();
        $dom = new DOMDocument;
        @$dom->loadHTML('<?xml encoding="utf-8"?>'.$html);
        $detail = (new DOMXPath($dom))->query('//div[contains(concat(" ", normalize-space(@class), " "), " detail ")]')->item(0);
        preg_match('#<title>([^<]+)#', $html, $title);
        preg_match('#"datePublished":"([^"]+)"#', $html, $date);
        preg_match('#"dateModified":"([^"]+)"#', $html, $modified);
        preg_match('#"author":\{[^}]*"name":"([^"]+)"#', $html, $author);
        if (! $detail || ! isset($date[1])) {
            throw new \RuntimeException('the news page had no article body or date');
        }

        return [
            'title' => trim(preg_replace('/\s+—\s+World of Warcraft.*$/u', '', html_entity_decode($title[1] ?? ''))),
            'published' => now()->parse($date[1]),
            'updated' => isset($modified[1]) ? now()->parse($modified[1]) : null,
            'author' => $author[1] ?? 'Blizzard Entertainment',
            'staff' => true,
            'text' => $this->text($dom->saveHTML($detail)),
        ];
    }

    /** HTML as plain lines: headings as "## ", list items as "- ", one block a line. */
    public function text(string $html): string
    {
        $dom = new DOMDocument;
        @$dom->loadHTML('<?xml encoding="utf-8"?><div>'.$html.'</div>');
        $lines = [];
        $walk = function (DOMNode $node, string &$line) use (&$walk, &$lines) {
            foreach ($node->childNodes as $child) {
                if ($child instanceof DOMElement) {
                    $tag = strtolower($child->tagName);
                    if (in_array($tag, ['script', 'style', 'img', 'iframe'], true)) {
                        continue;
                    }
                    $block = in_array($tag, ['p', 'div', 'li', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'ul', 'ol', 'blockquote', 'br', 'tr', 'table', 'aside', 'section'], true);
                    if ($block) {
                        $lines[] = $line;
                        $line = match (true) {
                            (bool) preg_match('/^h[1-6]$/', $tag) => '## ',
                            $tag === 'li' => str_repeat('  ', max(0, $this->depth($child) - 1)).'- ',
                            default => '',
                        };
                    }
                    $walk($child, $line);
                    if ($block) {
                        $lines[] = $line;
                        $line = '';
                    }
                } else {
                    $line .= preg_replace('/\s+/u', ' ', $child->textContent);
                }
            }
        };
        $line = '';
        $walk($dom->documentElement, $line);
        $lines[] = $line;
        // Keep a list item's indent and marker; drop the spaces text nodes bring after them.
        $lines = array_map(fn ($l) => rtrim(preg_match('/^( *)(## |- )\s*(.*)$/u', $l, $m) ? $m[1].$m[2].$m[3] : ltrim($l)), $lines);

        return trim(preg_replace("/\n{3,}/", "\n\n", implode("\n", array_filter($lines, fn ($l) => ! in_array(trim($l), ['', '-', '##'], true)))));
    }

    private function depth(DOMElement $li): int
    {
        $depth = 0;
        for ($n = $li->parentNode; $n; $n = $n->parentNode) {
            if ($n instanceof DOMElement && in_array(strtolower($n->tagName), ['ul', 'ol'], true)) {
                $depth++;
            }
        }

        return $depth;
    }

    /** The reader: claude -p with no tools, the post on stdin, the answer held to a schema. */
    private function readWithClaude(string $claude, array $post, string $text, bool $update): array
    {
        $prompt = implode("\n", [
            'You are reading a post by Blizzard about World of Warcraft, given on stdin, for MindCollector, a site about WoW arena PvP and the WoW: Forever Auction House.',
            "Post title: {$post['title']}. Published {$post['published']->toDateString()} by {$post['author']}.",
            $update ? 'This post was read before. Only the lines added since are given: read those, as their own update.'
                : 'If the post is a running list kept by day (hotfixes), cover every day in it, the oldest included, not only the newest: each fact with its date.',
            'Only two games matter: retail World of Warcraft (Midnight, patch 12.x, including its PTR) and WoW: Forever. Ignore everything about Classic Era, Mists of Pandaria Classic, Season of Discovery, Burning Crusade Classic, Hardcore or other versions.',
            'relevant: true only if the post changes or announces something a retail or Forever player would act on: class and spec tuning, abilities, talents, PvP, items, professions and recipes, raids and dungeons, the economy, or dates of releases and events.',
            'facts: one per change that matters, in your own words, one plain line each. Keep every number exactly as the post gives it, with what it was where the post says ("Riptide cooldown 8 seconds, was 12"). Never add anything the post does not say, never guess a number.',
            'Leave out bug fixes that change no number and no way of playing, and text-only or cosmetic fixes.',
            'For each fact: game is retail or forever. class is the class name as the game spells it (Death Knight, Demon Hunter, Druid, Evoker, Hunter, Mage, Monk, Paladin, Priest, Rogue, Shaman, Warlock, Warrior) when the fact is about one class, else null; spec the same for a spec. names lists the exact names of the abilities, talents or items the fact is about, spelled as the post spells them. about, change: pick the closest. date: when the post dates this change itself (a hotfix list kept by day), that day as YYYY-MM-DD, else null; never put the date in the text.',
            'summary: two or three sentences in your own words saying what the post does, for a player deciding whether to read it. No quotes from the post.',
            'game: retail, forever, or both. kind: the closest kind of post. why: one short line on why it matters or not.',
        ]);
        $schema = json_encode([
            'type' => 'object',
            'properties' => [
                'relevant' => ['type' => 'boolean'],
                'why' => ['type' => 'string'],
                'game' => ['type' => 'string', 'enum' => ['retail', 'forever', 'both']],
                'kind' => ['type' => 'string', 'enum' => ContextLibrary::KINDS],
                'summary' => ['type' => 'string'],
                'facts' => ['type' => 'array', 'items' => [
                    'type' => 'object',
                    'properties' => [
                        'text' => ['type' => 'string'],
                        'game' => ['type' => 'string', 'enum' => ContextLibrary::GAMES],
                        'about' => ['type' => 'string', 'enum' => ContextLibrary::ABOUT],
                        'change' => ['type' => 'string', 'enum' => ContextLibrary::CHANGES],
                        'class' => ['type' => ['string', 'null']],
                        'spec' => ['type' => ['string', 'null']],
                        'names' => ['type' => 'array', 'items' => ['type' => 'string']],
                        'date' => ['type' => ['string', 'null']],
                    ],
                    'required' => ['text', 'game', 'about', 'change', 'class', 'spec', 'names', 'date'],
                ]],
            ],
            'required' => ['relevant', 'why', 'game', 'kind', 'summary', 'facts'],
        ]);

        $result = Process::timeout(900)->input($text)->run([
            $claude, '-p', '--tools', '', '--no-session-persistence', '--model', (string) $this->option('model'),
            '--output-format', 'json', '--json-schema', $schema, trim($prompt),
        ]);
        $out = json_decode($result->output(), true);
        if (! $result->successful() || ! is_array($out) || ($out['is_error'] ?? false) || ! is_array($out['structured_output'] ?? null)) {
            throw new \RuntimeException('claude -p exited '.$result->exitCode().': '.mb_substr(trim($out['result'] ?? $result->errorOutput() ?: $result->output()), 0, 300));
        }

        return $out['structured_output'];
    }

    private function entry(ContextLibrary $library, array $c, array $post, array $reading, string $hash, bool $update): array
    {
        // A changed post's new lines are dated when Blizzard last edited it (or today, when the
        // page doesn't say).
        $date = ($update ? ($post['updated'] ?? now()) : $post['published'])->copy()->utc();
        $base = $date->toDateString().'-'.Str::limit(Str::slug($post['title']), 70, '');
        $id = $base;
        for ($n = 2; is_file($library->entriesDir()."/{$id}.json"); $n++) {
            $id = "{$base}-{$n}";
        }

        return [
            'id' => $id,
            'published' => $date->toIso8601ZuluString(),
            'update' => $update,
            'game' => $reading['game'],
            'kind' => $reading['kind'],
            'title' => $post['title'],
            'source' => ['key' => $c['key'], 'name' => 'Blizzard', 'author' => $post['author'], 'url' => $c['url'], 'via' => $c['via'], 'hash' => $hash],
            'summary' => trim($reading['summary']),
            'facts' => array_values(array_map(fn ($f) => [
                'text' => trim($f['text']),
                'game' => $f['game'],
                'about' => $f['about'],
                'change' => $f['change'],
                'class' => $f['class'] ?: null,
                'spec' => $f['spec'] ?: null,
                'names' => array_values(array_filter(array_map('trim', $f['names'] ?? []))),
                'date' => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($f['date'] ?? '')) ? $f['date'] : null,
            ], $reading['facts'])),
            'read' => ['by' => 'claude -p', 'model' => (string) $this->option('model'), 'at' => now()->toIso8601String()],
        ];
    }

    /** The claude executable: --claude, then PATH, then the newest VS Code extension's copy. */
    private function claudePath(): string
    {
        if ($given = $this->option('claude')) {
            return $given;
        }
        $where = Process::run(PHP_OS_FAMILY === 'Windows' ? ['where', 'claude'] : ['which', 'claude']);
        if ($where->successful() && ($first = trim(strtok($where->output(), "\r\n"))) !== '') {
            return $first;
        }
        $home = getenv('USERPROFILE') ?: getenv('HOME');
        $copies = glob($home.'/.vscode/extensions/anthropic.claude-code-*/resources/native-binary/claude{.exe,}', GLOB_BRACE) ?: [];
        usort($copies, 'version_compare');
        if ($copies === []) {
            throw new \RuntimeException('no claude executable found: pass --claude=<path>');
        }

        return end($copies);
    }
}
