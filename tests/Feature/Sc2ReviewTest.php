<?php

use App\Models\PageViewEvent;

/** /sc2/review. What it reads and measures is tested in tests/js (npm test); this is the page around it. */
it('opens for anyone, and is listed with what SC2 has', function () {
    $this->get('/sc2/review')->assertOk()->assertSee('Replay Reviews')->assertSee('sc2Review(', false)->assertSee('sc2-sample-games.json', false);
    $this->get('/sc2')->assertOk()->assertSee(route('sc2-review'), false);
    expect(PageViewEvent::where('page', 'sc2_review')->count())->toBe(1);
});

it('has a page for the desktop app, without the menu and out of search', function () {
    $this->get('/sc2/app')->assertOk()->assertSee('inApp: true', false)->assertSee('noindex', false)->assertDontSee('Sign in')->assertDontSee('page-hero', false);
    expect(PageViewEvent::where('page', 'sc2_app')->count())->toBe(1);
});

it('has its example games, and no public folder that would hide a page', function () {
    expect(json_decode(file_get_contents(public_path('sc2-sample-games.json')), true))->toHaveCount(4)
        ->and(is_dir(public_path('sc2')))->toBeFalse();   // nginx would answer /sc2 with the folder
});
