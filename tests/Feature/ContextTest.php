<?php

namespace Tests\Feature;

use App\Console\Commands\ContextRefresh;
use App\Http\Services\ContextLibrary;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;

/** Context from outside the games (docs/context.md): Blizzard's posts as dated entries. */
class ContextTest extends TestCase
{
    use RefreshDatabase;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/context-test-'.uniqid();
        mkdir($this->dir.'/entries', 0775, true);
        $this->app->instance(ContextLibrary::class, new ContextLibrary($this->dir, $this->dir.'/snapshots'));
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    private function entry(string $id, string $published, string $game = 'forever', array $facts = [], string $kind = 'class-tuning'): array
    {
        $entry = [
            'id' => $id, 'published' => $published, 'update' => false, 'game' => $game, 'kind' => $kind,
            'title' => "Title {$id}", 'summary' => "Summary {$id}",
            'source' => ['key' => "forum-us-{$id}", 'name' => 'Blizzard', 'author' => 'Kaivax', 'url' => "https://us.forums.blizzard.com/en/wow/t/{$id}", 'via' => 'test', 'hash' => 'h'.$id],
            'facts' => $facts ?: [['text' => 'Penance base healing increased by 100%', 'game' => $game, 'about' => 'class', 'change' => 'buff', 'class' => 'Priest', 'spec' => null, 'names' => ['Penance']]],
            'read' => ['by' => 'claude -p', 'model' => 'sonnet', 'at' => $published],
        ];
        app(ContextLibrary::class)->write($entry);

        return $entry;
    }

    public function test_entries_are_read_newest_first_and_count_as_seen(): void
    {
        $this->entry('1', '2026-12-10T00:00:00Z');
        $this->entry('2', '2026-12-15T00:00:00Z');
        file_put_contents($this->dir.'/entries/broken.json', '{not json');

        $library = app(ContextLibrary::class);
        $this->assertSame(['2', '1'], array_column($library->all(), 'id'));
        $this->assertSame('h2', $library->seen()['forum-us-2']['hash']);

        $library->markSeen('news-9', 'title passed over', 'abc');
        $this->assertSame('abc', $library->seen()['news-9']['hash']);
    }

    public function test_tracker_and_blizzard_links_become_one_key_per_post(): void
    {
        $command = app(ContextRefresh::class);
        $cases = [
            'https://us.forums.blizzard.com/en/wow/t/2447984/1' => 'forum-us-2447984',
            'https://us.forums.blizzard.com/en/wow/t/wow-forever-hotfixes-december-11-2026/2403040/' => 'forum-us-2403040',
            'https://www.wowhead.com/blue-tracker/topic/us/2435304' => 'forum-us-2435304',
            'https://news.blizzard.com/en-us/article/24315281/wow-forever-hotfixes-december-11-2026' => 'news-24315281',
            'https://worldofwarcraft.blizzard.com/en-us/news/24315749' => 'news-24315749',
            'https://www.wowhead.com/blue-tracker/news/us/24315749' => 'news-24315749',
        ];
        foreach ($cases as $url => $key) {
            $this->assertSame($key, $command->blizzardLink($url, 'test')['key'] ?? null, $url);
        }
        // The EU forums repeat the US posts under other ids.
        $this->assertNull($command->blizzardLink('https://www.wowhead.com/blue-tracker/topic/eu/123', 'test'));
        $this->assertNull($command->blizzardLink('https://www.mmo-champion.com/content/1-x', 'test'));
    }

    public function test_a_post_s_html_becomes_lines_with_headings_and_list_items(): void
    {
        $text = app(ContextRefresh::class)->text('<h3>Classes</h3><p>Some <em>intro</em> text.</p><ul><li>Paladin<ul><li>Holy Shock healing increased by 100%.</li></ul></li></ul>');

        $this->assertSame("## Classes\nSome intro text.\n- Paladin\n  - Holy Shock healing increased by 100%.", $text);
    }

    public function test_the_updates_page_shows_blizzard_posts_with_their_facts_and_link(): void
    {
        $this->entry('2447984', '2026-12-12T05:55:21Z');

        $this->get(route('wow.updates'))
            ->assertOk()
            ->assertSee('From Blizzard')
            ->assertSee('Title 2447984')
            ->assertSee('Summary 2447984')
            ->assertSee('Penance base healing increased by 100%')
            ->assertSee('https://us.forums.blizzard.com/en/wow/t/2447984', false);
    }

    public function test_the_check_reads_a_new_blizzard_post_once_and_writes_an_entry(): void
    {
        $topic = [
            'title' => 'WoW Forever Class Tuning Incoming - December 15',
            'post_stream' => ['posts' => [[
                'name' => 'Kaivax', 'username' => 'Kaivax', 'staff' => true,
                'created_at' => now()->subDays(2)->toIso8601String(), 'updated_at' => now()->subDays(2)->toIso8601String(),
                'cooked' => '<h3>Priest</h3><ul><li>Penance base healing increased by 100%.</li></ul>',
            ]]],
        ];
        $rss = '<?xml version="1.0"?><rss><channel><item><title>Forever class tuning</title>'
            .'<link>https://www.wowhead.com/blue-tracker/topic/us/2447984</link><description>x</description></item></channel></rss>';
        Http::fake([
            'www.wowhead.com/*' => Http::response($rss),
            'www.mmo-champion.com/*' => Http::response('<?xml version="1.0"?><rss><channel></channel></rss>'),
            'us.forums.blizzard.com/*' => Http::response($topic),
        ]);
        Process::fake(['*' => Process::result(json_encode(['type' => 'result', 'is_error' => false, 'structured_output' => [
            'relevant' => true, 'why' => 'Healer tuning', 'game' => 'forever', 'kind' => 'class-tuning',
            'summary' => 'Blizzard buffs Forever healers.',
            'facts' => [['text' => 'Penance base healing increased by 100%', 'game' => 'forever', 'about' => 'class', 'change' => 'buff', 'class' => 'Priest', 'spec' => null, 'names' => ['Penance']]],
        ]]))]);

        $this->artisan('context:refresh', ['--no-deploy' => true, '--claude' => 'claude'])->assertSuccessful();

        $entries = app(ContextLibrary::class)->all();
        $this->assertCount(1, $entries);
        $this->assertSame('forum-us-2447984', $entries[0]['source']['key']);
        $this->assertSame('Priest', $entries[0]['facts'][0]['class']);
        $this->assertFileExists($this->dir.'/snapshots/forum-us-2447984.txt');
        Process::assertRanTimes(fn ($p) => in_array('-p', (array) $p->command, true), 1);

        // Unchanged since: not read again.
        $this->artisan('context:refresh', ['--no-deploy' => true, '--claude' => 'claude'])->assertSuccessful();
        Process::assertRanTimes(fn ($p) => in_array('-p', (array) $p->command, true), 1);
        $this->assertCount(1, app(ContextLibrary::class)->all());
    }

    public function test_the_app_gets_forever_posts_with_dated_facts_its_items_can_match(): void
    {
        $this->entry('1', '2026-12-15T00:00:00Z', 'forever', [
            ['text' => 'Flask of the Titans requires 20 Gromsblood (was 30)', 'game' => 'forever', 'about' => 'profession', 'change' => 'change',
                'class' => null, 'spec' => null, 'names' => ['Flask of the Titans', 'Gromsblood'], 'date' => '2026-12-11'],
            ['text' => 'Elixir of Greater Spirit requires 2 Arthas’ Tears (was 3)', 'game' => 'forever', 'about' => 'profession', 'change' => 'change',
                'class' => null, 'spec' => null, 'names' => ['Elixir of Greater Spirit', 'Arthas’ Tears'], 'date' => null],
            ['text' => 'Penance base healing increased by 100%', 'game' => 'retail', 'about' => 'class', 'change' => 'buff',
                'class' => 'Priest', 'spec' => null, 'names' => ['Gromsblood'], 'date' => null],
            ['text' => 'Hyjal Summit quest The Wild King Must Die now has a completion reward', 'game' => 'forever', 'about' => 'raid', 'change' => 'new',
                'class' => null, 'spec' => null, 'names' => ['Hyjal Summit'], 'date' => null],
        ], 'hotfixes');
        $this->entry('2', '2026-12-03T20:00:00Z', 'forever', [
            ['text' => 'The level 60 raids are now available.', 'game' => 'forever', 'about' => 'raid', 'change' => 'new',
                'class' => null, 'spec' => null, 'names' => ['Barrow Deeps'], 'date' => '2026-12-11', 'note' => 'Dated by hand'],
        ], 'announcement');
        $this->entry('3', '2026-12-14T00:00:00Z', 'retail');

        $res = $this->getJson('/api/forever/context')->assertOk()->assertHeader('ETag');
        $posts = $res->json('posts');

        // Forever posts only, newest first, each with only its Forever facts.
        $this->assertSame(['1', '2'], array_column($posts, 'id'));
        $this->assertCount(3, $posts[0]['facts']);
        // A fact's own date, else the post's; names as the app matches them, curly apostrophes straightened.
        $this->assertSame(20261211, $posts[0]['facts'][0]['d']);
        $this->assertSame(20261215, $posts[0]['facts'][1]['d']);
        $this->assertSame(['elixir of greater spirit', "arthas' tears"], $posts[0]['facts'][1]['keys']);
        $this->assertFalse($posts[0]['facts'][0]['every']);
        // A raid opening announced sits on every item; a hotfix to a raid quest does not.
        $this->assertFalse($posts[0]['facts'][2]['every']);
        // A date corrected by hand keeps its note.
        $this->assertTrue($posts[1]['facts'][0]['every']);
        $this->assertSame('Dated by hand', $posts[1]['facts'][0]['note']);

        // An unchanged copy answers 304, without the posts.
        $this->withHeader('If-None-Match', $res->headers->get('ETag'))->get('/api/forever/context')->assertStatus(304);
    }

    public function test_the_report_lists_the_entries_added(): void
    {
        $this->entry('2447984', '2026-12-12T05:55:21Z');

        $this->artisan('ops:context-report', ['--result' => 'added', '--ids' => '2447984', '--dry-run' => true])
            ->expectsOutputToContain('1 new Blizzard post')
            ->expectsOutputToContain('Title 2447984')
            ->assertSuccessful();
    }
}
