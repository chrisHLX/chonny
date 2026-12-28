<?php

use App\Models\PageViewEvent;
use App\Quiz\Sc2\Sc2TechTree;

/** /sc2/units: the reference, and the quickest way to each unit. The data is the committed files, so these read the real thing. */
function sc2Path(string $race, string $label): array
{
    $tree = app(Sc2TechTree::class);

    return $tree->stepsTo(collect($tree->race($race))->firstWhere('label', $label));
}

it('serves each race and is counted', function () {
    $this->get('/sc2/units')->assertRedirect('/sc2/units/terran');
    foreach (['terran' => 'Siege Tank', 'protoss' => 'Colossus', 'zerg' => 'Brood Lord'] as $race => $unit) {
        $this->get("/sc2/units/{$race}")->assertOk()->assertSee($unit)->assertSee('at the earliest');
    }
    $this->get('/sc2/units/random')->assertNotFound();
    expect(PageViewEvent::where('page', 'sc2_units')->count())->toBe(3);
    $this->get('/sc2')->assertOk()->assertSee('/sc2/units', false);
});

it('works out what comes before a unit, and when each step can start', function () {
    // Depot 21, Barracks 46, Factory 43, Tech Lab 18, Siege Tank 32, one after the other
    $tank = sc2Path('terran', 'Siege Tank');
    expect(array_map(fn ($s) => $s['unit']->label, $tank))->toBe(['Supply Depot', 'Barracks', 'Factory', 'Tech Lab', 'Siege Tank'])
        ->and(end($tank)['end'])->toBe(21 + 46 + 43 + 18 + 32);

    // two things needed at once: the later one decides the start
    $ghost = collect(sc2Path('terran', 'Ghost'))->keyBy(fn ($s) => $s['unit']->label);
    expect($ghost['Ghost']['start'])->toBe(max($ghost['Ghost Academy']['end'], $ghost['Tech Lab']['end']));

    // an add-on goes on a building
    expect(collect(sc2Path('terran', 'Reactor'))->pluck('unit.label')->all())->toBe(['Supply Depot', 'Barracks', 'Reactor']);

    // a morph goes through the unit it starts from
    expect(collect(sc2Path('zerg', 'Brood Lord'))->pluck('unit.label')->all())->toContain('Spire', 'Hive', 'Corruptor', 'Greater Spire');

    // no confirmed build time: the way there is shown, the finish is not
    $templar = sc2Path('protoss', 'High Templar');
    expect(end($templar)['end'])->toBeNull()->and(end($templar)['start'])->toBeGreaterThan(0);
});
