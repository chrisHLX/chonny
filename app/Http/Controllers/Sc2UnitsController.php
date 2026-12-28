<?php

namespace App\Http\Controllers;

use App\Models\PageViewEvent;
use App\Quiz\Sc2\Sc2TechTree;

/**
 * /sc2/units/{race}: every unit and building with its cost, build time and supply, and the quickest way to it
 * (2026-12-28). It shows only what has been checked against Blizzard's patch notes. Health, damage and speed are
 * in the data but not on the page: the notes show two of them wrong (docs/sc2/plan.md).
 */
class Sc2UnitsController extends Controller
{
    public function show(Sc2TechTree $tree, ?string $race = null)
    {
        if ($race === null) {
            return redirect()->route('sc2-units', ['race' => 'terran']);
        }
        PageViewEvent::log('sc2_units', null, null, $race);

        $all = collect($tree->race($race));
        $rows = $all->map(fn ($u) => ['unit' => $u, 'path' => $tree->stepsTo($u)]);

        return view('sc2.units', [
            'race' => $race,
            'races' => $tree->raceNames(),
            'groups' => ['Units' => $rows->reject(fn ($r) => $r['unit']->structure)->values(), 'Buildings' => $rows->filter(fn ($r) => $r['unit']->structure)->values()],
            'gameVersion' => $tree->gameVersion(),
            'color' => config('platform.games.sc2.color'),
        ]);
    }
}
