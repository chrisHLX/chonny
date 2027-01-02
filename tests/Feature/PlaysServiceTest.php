<?php

namespace Tests\Feature;

use App\Http\Services\ImprovementService;
use App\Http\Services\PlaysService;
use App\Models\ArenaRound;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Plays (PlaysService): chances found in a round's stored timeline, whether each was taken, and the
 * Improve page and game card drawn from them. The definitions follow the study's
 * (docs/learning/population-findings-2026-12-28-players.md); on the study's own rounds they agree.
 */
class PlaysServiceTest extends TestCase
{
    use RefreshDatabase;

    /** @param  array<string, array>  $casts */
    private function round(string $spec, array $casts, array $control = [], array $more = []): array
    {
        $healer = $spec === 'Discipline Priest';
        $p = fn ($g, $s, $side, $h = false) => ['guid' => $g, 'name' => "{$g}-Realm-US", 'spec' => $s, 'classSlug' => 'x', 'side' => $side, 'healer' => $h, 'logger' => $g === 'me', 'pvpTalents' => ['Phase Shift']];

        return array_replace_recursive([
            'version' => 16, 'won' => true, 'mmr' => ['us' => 2000, 'them' => 2000],
            'players' => [$p('me', $spec, 'us', $healer), $p('a1', 'Arms Warrior', 'us'), $p('a2', $healer ? 'Fire Mage' : 'Holy Paladin', 'us', ! $healer),
                $p('dru', 'Balance Druid', 'them'), $p('mage', 'Frost Mage', 'them'), $p('sham', 'Restoration Shaman', 'them', true)],
            'goes' => [], 'deaths' => [], 'defensives' => ['us' => ['spent' => 0, 'outsideTheirGoes' => 0, 'rows' => []], 'them' => ['spent' => 0, 'outsideTheirGoes' => 0, 'rows' => []]],
            'overlaps' => ['us' => 0, 'them' => 0, 'rows' => []], 'kicks' => [], 'lockout' => [], 'habits' => ['me' => ['free' => 120]],
            'breakdown' => ['me' => ['alive' => 180, 'idle' => 10, 'casts' => 50, 'damage' => [], 'healing' => [], 'absorbs' => []]],
            'timeline' => ['casts' => $casts, 'control' => $control, 'hp' => array_fill_keys(['me', 'a1', 'a2', 'dru', 'mage', 'sham'], array_fill(0, 200, 100))],
        ], $more);
    }

    private function fades(array $a): array
    {
        return array_column(app(PlaysService::class)->forRound($a, '3v3')['fade']['chances'] ?? [], 'done', 't');
    }

    public function test_a_fade_counts_only_in_the_last_second_and_only_when_it_was_ready(): void
    {
        $casts = ['me' => [[19.4, 'Fade', null], [58.0, 'Fade', null], [100.0, 'Fade', null]],
            'dru' => [[20.0, 'Cyclone', 'me'], [60.0, 'Cyclone', 'me'], [110.0, 'Cyclone', 'me'], [150.0, 'Cyclone', 'me'], [170.0, 'Cyclone', 'a1']]];

        // Beaten by 0.6s; pressed 2s early, which does nothing; on cooldown (left out); ready and not pressed.
        $this->assertSame(['20' => true, '60' => false, '150' => false], $this->fades($this->round('Discipline Priest', $casts)));
    }

    public function test_no_chance_while_already_locked_at_full_diminishing_returns_or_without_the_talent(): void
    {
        $casts = ['me' => [[1.0, 'Smite', 'dru']], 'dru' => [[20.0, 'Cyclone', 'me'], [50.0, 'Cyclone', 'me']]];
        $locked = [['me', 'mage', 'Frost Nova', 'Stun', 18.0, 22.0], ['me', 'dru', 'Fear', 'Disorient', 30.0, 34.0], ['me', 'dru', 'Fear', 'Disorient', 38.0, 41.0]];
        $this->assertSame([], $this->fades($this->round('Discipline Priest', $casts, $locked)));

        $a = $this->round('Discipline Priest', $casts);
        $a['players'][0]['pvpTalents'] = [];
        $this->assertSame([], $this->fades($a));
        $this->assertSame([], app(PlaysService::class)->forRound($this->round('Discipline Priest', $casts), 'Skirmish'), 'a skirmish is not measured');
    }

    public function test_deathmark_reads_the_healer_the_target_and_kingsbane(): void
    {
        $go = fn (float $t) => [[$t, 'Deathmark', 'mage'], [$t + 1, 'Mutilate', 'mage'], [$t + 2, 'Envenom', 'mage']];
        $a = $this->round('Assassination Rogue', ['me' => array_merge($go(20), [[21.0, 'Kingsbane', 'mage']], $go(140))],
            [['mage', 'me', 'Kidney Shot', 'Stun', 19.0, 24.0], ['sham', 'me', 'Garrote - Silence', 'Silence', 26.0, 29.0], ['sham', 'a1', 'Storm Bolt', 'Stun', 147.0, 151.0]]);
        $f = app(PlaysService::class)->forRound($a, '3v3');

        foreach (['silence', 'healer-locked', 'stunned', 'kingsbane'] as $key) {
            $this->assertSame([true, false], array_column($f[$key]['chances'], 'done'), $key);
        }
        // What the page draws: the silence and its seconds, lit; then the one Storm Bolt, too late to count.
        $this->assertSame(['spell' => 'Garrote', 'secs' => 3.0, 'lit' => true], $f['silence']['chances'][0]['you'][0]);
        $this->assertSame(['spell' => 'Storm Bolt', 'secs' => 1.0, 'lit' => false], $f['healer-locked']['chances'][1]['you'][0]);
        $this->assertSame('Restoration Shaman', $f['silence']['chances'][0]['who']['spec']);
        $this->assertSame(['mage', 100, 100, false], [$f['stunned']['chances'][0]['hp']['who']['name'], $f['stunned']['chances'][0]['hp']['from'], $f['stunned']['chances'][0]['hp']['to'], $f['stunned']['chances'][0]['hp']['died']]);
    }

    /** @param  array<int, array>  $plays */
    private function done(array $a, array $play): array
    {
        return array_column(app(PlaysService::class)->measured($a, 'me', [$play + ['key' => 'x']])['x']['chances'] ?? [], 'done', 't');
    }

    public function test_a_kick_counts_when_it_was_yours_to_make(): void
    {
        $play = ['measure' => 'kickControl', 'button' => 'Pummel', 'buttonCooldown' => 15];
        $casts = ['me' => [[10.0, 'Pummel', 'mage'], [50.0, 'Pummel', 'mage']],
            'mage' => [[20.0, 'Polymorph', 'a1'], [40.0, 'Polymorph', 'a2'], [70.0, 'Polymorph', 'a2'], [90.0, 'Polymorph', 'a1'], [100.0, 'Seduction', 'a1']]];
        $control = [['a1', 'mage', 'Polymorph', 'Incapacitate', 20.0, 26.0], ['a2', 'mage', 'Polymorph', 'Incapacitate', 40.0, 46.0], ['a2', 'mage', 'Polymorph', 'Incapacitate', 70.0, 76.0],
            ['me', 'dru', 'Mighty Bash', 'Stun', 68.0, 72.0], ['a1', 'mage', 'Seduction', 'Disorient', 100.0, 106.0]];
        $a = $this->round('Arms Warrior', $casts, $control, ['timeline' => ['kicks' => [[50.0, 'me', 'mage', 'Pummel', 'Polymorph', null], [120.0, 'a1', 'mage', 'Pummel', 'Polymorph', null]]]]);

        // On cooldown at 0:20, stunned at 1:10, no effect at 1:30, never kickable at 1:40, a teammate's at 2:00.
        $this->assertSame(['40' => false, '50' => true], $this->done($a, $play));
    }

    public function test_a_dispel_counts_on_a_held_teammate_with_free_hands(): void
    {
        $play = ['measure' => 'dispelControl', 'button' => 'Purify', 'buttonCooldown' => 8, 'removes' => ['Polymorph']];
        $control = [['a1', 'mage', 'Polymorph', 'Incapacitate', 20.0, 21.0], ['a2', 'mage', 'Polymorph', 'Incapacitate', 24.0, 30.0], ['a1', 'mage', 'Polymorph', 'Incapacitate', 60.0, 66.0],
            ['a1', 'dru', 'Cyclone', 'Disorient', 80.0, 86.0], ['a1', 'mage', 'Polymorph', 'Incapacitate', 100.0, 106.0], ['me', 'dru', 'Cyclone', 'Disorient', 99.0, 105.0], ['a2', 'mage', 'Polymorph', 'Incapacitate', 140.0, 141.0]];
        $a = $this->round('Discipline Priest', ['me' => [[21.0, 'Purify', 'a1']]], $control, ['dispels' => [['t' => 21.0, 'by' => 'me', 'on' => 'a1', 'spell' => 'Purify', 'removed' => 'Polymorph']]]);

        // Taken; on cooldown; missed; not removable; you were held too; over in a second.
        $this->assertSame(['20' => true, '60' => false], $this->done($a, $play));
    }

    public function test_grounding_answering_a_go_and_a_partner(): void
    {
        $a = $this->round('Enhancement Shaman', ['me' => [[19.0, 'Grounding Totem', null], [60.0, 'Doom Winds', null], [61.0, 'Stormstrike', 'mage'], [135.0, 'Doom Winds', null], [136.0, 'Stormstrike', 'mage'], [82.0, 'Astral Shift', null]],
            'a1' => [[62.0, 'Avatar', null]], 'mage' => [[20.0, 'Polymorph', null], [90.0, 'Polymorph', 'a1']], 'dru' => [[80.0, 'Incarnation: Chosen of Elune', null]]],
            [['sham', 'me', 'Hex', 'Incapacitate', 64.0, 69.0]], ['goes' => [
                ['side' => 'them', 'from' => 80.0, 'to' => 95.0, 'target' => 'me', 'links' => []], ['side' => 'them', 'from' => 120.0, 'to' => 130.0, 'target' => 'me', 'links' => []],
                ['side' => 'them', 'from' => 185.0, 'to' => 190.0, 'target' => 'me', 'links' => []], ['side' => 'them', 'from' => 100.0, 'to' => 110.0, 'target' => 'a1', 'links' => []]]]);
        $a['players'][0]['pvpTalents'] = ['Grounding Totem'];

        // A cast the totem took has no target.
        $this->assertSame(['20' => true, '90' => false], $this->done($a, ['measure' => 'groundCast', 'button' => 'Grounding Totem', 'buttonCooldown' => 30, 'window' => 3.5, 'pvpTalent' => 'Grounding Totem']));
        // Pressed; on cooldown (left out); ready and not pressed. A go on a teammate is not yours to answer.
        $this->assertSame(['80' => true, '185' => false], $this->done($a, ['measure' => 'answerGo', 'buttons' => ['Astral Shift' => 90]]));
        // Avatar 2s later; then ready again and not pressed.
        $this->assertSame(['60' => true, '135' => false], $this->done($a, ['measure' => 'withPartner', 'cooldown' => 'Doom Winds', 'within' => 5]));
        $this->assertSame(['62' => true], $this->done($a, ['measure' => 'controlInPartner', 'icon' => 'Hex']));
    }

    public function test_the_improve_page_names_the_play_and_links_to_the_moment(): void
    {
        config(['desktop.web_assets' => true]);
        $user = User::factory()->create();
        foreach (range(1, 11) as $i) {
            $a = $this->round('Discipline Priest', ['me' => [[1.0, 'Smite', 'dru'], [149.5, 'Fade', null]], 'dru' => [[104.0, 'Cyclone', 'me'], [150.0, 'Cyclone', 'me']]],
                [['me', 'dru', 'Cyclone', 'Disorient', 104.0, 109.0]]);
            if ($i <= 9) {
                $a['timeline']['casts']['me'] = [[1.0, 'Smite', 'dru']];
            }
            $lobby = md5($i > 9 ? 'last' : "l{$i}");
            ArenaRound::create(['user_id' => $user->id, 'match_id' => "m{$i}", 'lobby_id' => $lobby, 'roster_key' => 'x', 'sequence' => $i, 'bracket' => 'Rated Solo Shuffle',
                'played_at' => sprintf('2026-10-%02d 14:%02d:00', $i > 9 ? 2 : 1, $i), 'payload' => ['metadata' => ['durationInSeconds' => 180], 'analysis' => $a]]);
        }
        $built = app(ImprovementService::class)->build($user)['me-Realm-US'];
        $html = $built['html'];

        // 2 of 22, against 23% for the stronger players.
        $this->assertSame('Crowd control avoided with Fade', $built['focus']['title']);
        $this->assertSame(['9%', '23%', 'stronger players'], [$built['focus']['you'], $built['focus']['others'], $built['focus']['against']]);
        $this->assertStringContainsString('Practise next', $html);
        $this->assertStringContainsString('2 of 4', $html);
        $this->assertMatchesRegularExpression('/data-sp="Fade"\s+data-tip="Fade, not used"/', $html);
        $this->assertStringContainsString('<b>5s</b>', $html);
        // The second round of the last lobby, at 1:44.
        $this->assertStringContainsString('watch-'.md5('last').'.html#r=1&amp;t=104', $html);
        $this->assertStringContainsString('All your measures', $html);
        $this->assertStringNotContainsString('Your focus', $html, 'one focus on the page');
    }

    public function test_plays_against_a_team_follow_what_that_team_brings(): void
    {
        $plays = app(PlaysService::class);
        $titles = fn (array $them) => array_column($plays->against('Discipline Priest', $them), 'title');

        // A mage and a druid cast control: Fade and the big cooldown come first, their healer last.
        $casters = $plays->against('Discipline Priest', ['Fire Mage', 'Assassination Rogue', 'Restoration Druid']);
        $this->assertSame('Crowd control on the healer during goes', end($casters)['title']);
        $fade = collect($casters)->firstWhere('title', 'Crowd control avoided with Fade');
        $this->assertSame(['Polymorph', 'Cyclone'], array_column($fade['cues'], 'spell'));
        // Cyclone can't be dispelled, so only the Polymorph is a dispel.
        $this->assertSame(['Polymorph'], array_column(collect($casters)->firstWhere('title', 'Crowd control dispelled')['cues'], 'spell'));

        // Nothing to Fade and no big cooldown it saves for: neither play is listed.
        $melee = $titles(['Arms Warrior', 'Unholy Death Knight', 'Holy Paladin']);
        $this->assertNotContains('Crowd control avoided with Fade', $melee);
        $this->assertNotContains('Pain Suppression during their cooldowns', $melee);

        // A 3v3 play stays out of a 2v2, and a spec with no plays gets none.
        $this->assertNotContains('Crowd control dispelled', $titles(['Fire Mage', 'Restoration Druid']));
        $this->assertSame([], $plays->against('Outlaw Rogue', ['Fire Mage']));
    }

    public function test_every_definition_names_a_measure_and_both_levels(): void
    {
        foreach (glob(base_path('data/plays/*.json')) as $file) {
            $def = json_decode(file_get_contents($file), true);
            $this->assertNotNull(PlaysService::definition($def['spec']), $file);
            $this->assertSame(count($def['plays']), count(array_unique(array_column($def['plays'], 'key'))));
            foreach ($def['plays'] as $p) {
                $this->assertTrue(method_exists(PlaysService::class, $p['measure']), "{$file}: {$p['measure']}");
                $this->assertGreaterThan($p['weaker'] ?? 0, $p['strong'], "{$p['key']}: stronger players do it more, or it is not a play");
            }
        }
    }

    public function test_a_short_loss_names_the_cooldown_never_pressed_and_what_was_ready_when_you_died(): void
    {
        $kit = [['name' => 'Deathmark', 'kind' => 'burst', 'cd' => 120, 'charges' => 1], ['name' => "Gladiator's Medallion", 'kind' => 'answers', 'cd' => 120, 'charges' => 1],
            ['name' => 'Cloak of Shadows', 'kind' => 'answers', 'cd' => 120, 'charges' => 1], ['name' => 'Evasion', 'kind' => 'answers', 'cd' => 120, 'charges' => 1]];
        $a = $this->round('Assassination Rogue', ['me' => [[5.0, 'Mutilate', 'mage'], [84.0, 'Evasion', null]]],
            [['me', 'dru', 'Cyclone', 'Disorient', 80.0, 86.0]],
            ['deaths' => [['who' => 'me', 't' => 88.0, 'schools' => null]], 'breakdown' => ['me' => ['alive' => 88]], 'habits' => ['me' => ['failed' => ['Stunned' => ['n' => 1, 'spells' => ['Deathmark' => 1]]]]]]);
        $a['players'][0]['kit'] = $kit;
        $plays = app(PlaysService::class);

        $m = $plays->missed([[null, $a]], '3v3');
        $this->assertSame([88.0, 1, 'Deathmark'], [$m['cooldowns'][0]['alive'], $m['cooldowns'][0]['tried'], $m['cooldowns'][0]['you']['spell']]);
        $this->assertSame(['Evasion'], array_column($m['deaths'][0]['pressed'], 'spell'));
        $this->assertContains("Gladiator's Medallion", array_column($m['deaths'][0]['ready'], 'spell'), 'you were controlled for 6 of the last 10 seconds');

        // Free to act when you died: the Medallion would have done nothing.
        $a['timeline']['control'] = [];
        $this->assertNotContains("Gladiator's Medallion", array_column($plays->missed([[null, $a]], '3v3')['deaths'][0]['ready'] ?? [], 'spell'));
        $this->assertNull($plays->missed([[null, $a]], 'Skirmish'));
        // Pressed once and alive at the end: nothing to say.
        $a['timeline']['casts']['me'][] = [30.0, 'Deathmark', 'mage'];
        $a['deaths'] = [];
        $this->assertNull($plays->missed([[null, $a]], '3v3'));
    }
}
