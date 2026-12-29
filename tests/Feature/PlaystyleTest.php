<?php

use App\Http\Services\PlaystyleNoteService;
use App\Livewire\Quizzes\PlaystylePlay;
use App\Models\PageViewEvent;
use App\Models\PlaystyleResult;
use App\Models\User;
use App\Quiz\Playstyle;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

/** /sc2/diagnostic and /lol/diagnostic (App\Quiz\Playstyle, 2026-12-29). */
function everyRole(): array
{
    return collect(Playstyle::GAMES)->flatMap(fn ($g) => array_map(fn ($r) => [$g, $r], array_keys(Playstyle::for($g)['roles'])))->all();
}

/** The option that goes furthest along a scale, for each question. */
function furthest(string $game, string $role, array $toward): array
{
    return array_map(function ($q) use ($toward) {
        $scores = array_map(fn ($o) => collect($toward)->map(fn ($way, $scale) => $way * ($o[1][$scale] ?? 0))->sum(), $q['options']);

        return array_search(max($scores), $scores, true);
    }, Playstyle::questions($game, $role));
}

it('asks every race and role ten questions of four choices, some of them its own', function () {
    foreach (everyRole() as [$game, $role]) {
        $questions = Playstyle::questions($game, $role);
        expect($questions)->toHaveCount(10)
            ->and(array_unique(array_column($questions, 'id')))->toHaveCount(10)
            ->and(collect($questions)->filter(fn ($q) => isset($q['for'])))->not->toBeEmpty();
        foreach ($questions as $q) {
            expect($q['options'])->toHaveCount(4)->and(array_unique(array_column($q['options'], 0)))->toHaveCount(4);
            foreach ($q['options'] as [$text, $points]) {
                expect($points)->not->toBeEmpty()->and(array_diff(array_keys($points), Playstyle::SCALES))->toBe([])
                    ->and(max(array_map('abs', $points)))->toBeLessThanOrEqual(2);
            }
        }
    }
});

it('makes no style easier to land on than another', function () {
    mt_srand(11);
    foreach (everyRole() as [$game, $role]) {
        $count = array_fill_keys(array_keys(Playstyle::for($game)['styles']), 0);
        for ($i = 0; $i < 800; $i++) {
            $count[Playstyle::style(Playstyle::scales($game, $role, array_map(fn () => mt_rand(0, 3), range(1, 10))))]++;
        }
        // A quarter each would be even. The old scoring gave one trait 32% of twelve and another none.
        expect(min($count))->toBeGreaterThan(800 * 0.14, "{$game} {$role} ".json_encode($count))
            ->and(max($count))->toBeLessThan(800 * 0.36, "{$game} {$role} ".json_encode($count));
    }
});

it('reaches every style from the answers that lean that way, and says which answers did it', function () {
    foreach (everyRole() as [$game, $role]) {
        foreach (['force_read' => [1, 1], 'force_plan' => [1, -1], 'wait_read' => [-1, 1], 'wait_plan' => [-1, -1]] as $style => [$tempo, $plan]) {
            $answers = furthest($game, $role, ['tempo' => $tempo, 'plan' => $plan]);
            expect(Playstyle::style(Playstyle::scales($game, $role, $answers)))->toBe($style, "{$game} {$role}");
            $because = Playstyle::because($game, $role, $answers);
            $picked = collect(Playstyle::questions($game, $role))->map(fn ($q, $i) => $q['options'][$answers[$i]][0]);
            expect($because)->toHaveCount(3)->and($picked)->toContain($because[0]['a']);
        }
        $all = Playstyle::scales($game, $role, furthest($game, $role, ['risk' => 1]));
        expect($all['risk'])->toEqual(1.0);
    }
});

it('never sends the page what an answer counts for', function () {
    $html = $this->get('/lol/diagnostic')->assertOk()->getContent();
    expect($html)->toContain('jungler')->not->toContain('force_plan')->not->toContain('&quot;tempo&quot;')->not->toContain('\u0022tempo');
});

it('keeps a finished quiz, shows it again on a refresh, and starts over when asked', function () {
    Http::fake();
    $answers = furthest('sc2', 'zerg', ['tempo' => -1, 'plan' => -1]);

    $page = Livewire::test(PlaystylePlay::class, ['game' => 'sc2'])->call('begin', 'zerg');
    expect(PlaystyleResult::count())->toBe(0);   // opening the page or picking a race saves nothing
    $page->call('finish', 'zerg', $answers)->assertSee('Macro Player')->assertSee('What made you a Macro Player')->assertSee('Try the Zerg quiz');
    Http::assertNothingSent();                   // the result never waits on the AI

    $row = PlaystyleResult::sole();
    expect($row->style)->toBe('wait_plan')->and($row->answers)->toBe($answers)->and($row->user_id)->toBeNull();
    expect(PageViewEvent::where('page', 'sc2_diagnostic')->pluck('slot')->all())->toBe([null, 'start:zerg', 'done:wait_plan']);

    $page->call('fits', 'nonsense');
    expect($row->fresh()->fits)->toBeNull();
    $page->call('fits', 'partly')->assertSee('Thanks');
    expect($row->fresh()->fits)->toBe('partly');

    $this->withSession(['playstyle.sc2' => $row->id])->get('/sc2/diagnostic')->assertSee('Macro Player');
    $user = User::factory()->create();
    $this->actingAs($user)->withSession(['playstyle.sc2' => $row->id])->get('/sc2/diagnostic')->assertSee('Macro Player');
    expect($row->fresh()->user_id)->toBe($user->id);   // finished as a visitor, then signed in
    $this->actingAs(User::factory()->create())->withSession(['playstyle.sc2' => $row->id])->get('/sc2/diagnostic')->assertDontSee('Macro Player');

    $page->call('again')->assertSee('Which race do you play?');
});

it('refuses answers that are not one choice for each question', function () {
    foreach ([[], [0, 1], array_fill(0, 10, 9), array_fill(0, 10, '1'), array_fill(0, 11, 0)] as $bad) {
        Livewire::test(PlaystylePlay::class, ['game' => 'lol'])->call('finish', 'mid', $bad);
    }
    Livewire::test(PlaystylePlay::class, ['game' => 'lol'])->call('finish', 'coach', array_fill(0, 10, 0));
    expect(PlaystyleResult::count())->toBe(0);
});

it('asks the AI about the real answers once, and leaves the note off when it fails', function () {
    config(['services.gemini.key' => 'k']);
    $good = 'You watch where they go before Drake, but in champion select you lock in your best champion whatever they have picked.';
    Http::fakeSequence()->push([], 500)->push(['candidates' => [['content' => ['parts' => [['text' => '**You** are a 1500 elo player']]]]]])->push(['candidates' => [['content' => ['parts' => [['text' => $good]]]]]]);
    $answers = furthest('lol', 'support', ['tempo' => -1, 'plan' => 1]);
    $scales = Playstyle::scales('lol', 'support', $answers);
    $row = PlaystyleResult::create(['game' => 'lol', 'role' => 'support', 'answers' => $answers, 'scales' => $scales, 'style' => Playstyle::style($scales)]);
    $notes = app(PlaystyleNoteService::class);

    expect($notes->for($row, 'a'))->toBeNull()->and($notes->for($row, 'a'))->toBeNull()->and($row->fresh()->note)->toBeNull()
        ->and($notes->for($row, 'a'))->toBe($good)->and($notes->for($row->fresh(), 'a'))->toBe($good);
    Http::assertSentCount(3);   // the kept note is not asked for again
    Http::assertSent(fn ($r) => str_contains($r['contents'][0]['parts'][0]['text'], 'Support') && str_contains($r['contents'][0]['parts'][0]['text'], 'Drake is up in 90 seconds')
        && ! str_contains($r->url(), 'key='));
});

it('stops asking the AI for a visitor who asks too often', function () {
    config(['services.gemini.key' => 'k']);
    Http::fake(['*' => Http::response([], 500)]);
    $row = PlaystyleResult::create(['game' => 'sc2', 'role' => 'terran', 'answers' => array_fill(0, 10, 0), 'scales' => [], 'style' => 'wait_plan']);
    foreach (range(1, PlaystyleNoteService::PER_VISITOR + 3) as $i) {
        app(PlaystyleNoteService::class)->for($row, 'b');
    }
    Http::assertSentCount(PlaystyleNoteService::PER_VISITOR);
});

it('prints only a plain paragraph', function () {
    expect(PlaystyleNoteService::clean('You wait for them early — then you go all in when the ramp is held, even at a cost.'))->toBe('You wait for them early, then you go all in when the ramp is held, even at a cost.')
        ->and(PlaystyleNoteService::clean('Too short.'))->toBeNull()
        ->and(PlaystyleNoteService::clean(str_repeat('This sentence goes on. ', 40)))->toBeNull()
        ->and(PlaystyleNoteService::clean('You attack first and ask later, and that runs through every single answer you gave us'))->toBeNull();
});
