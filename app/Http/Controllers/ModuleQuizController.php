<?php

namespace App\Http\Controllers;

use App\Models\Module;
use Illuminate\Http\Request;

class ModuleQuizController extends Controller
{
    //

    public function show(Module $module)
    {
        // SC2's and League's playstyle modules have had a page of their own since 2026-12-29 (App\Quiz\Playstyle).
        foreach (['sc2', 'lol'] as $game) {
            if ($module->slug !== null && $module->slug === config("app.screener_{$game}_module_id")) {
                return redirect()->route("{$game}-diagnostic");
            }
        }

        if (auth()->guest()) {
            if (! $module->published || $module->parent_id !== null) {
                return redirect()->route('login');
            }

            return view('modules.show', ['module' => $module]);
        }

        if (! auth()->user()->modules->contains($module->id)) {
            return redirect()->route('modules.show', $module->slug);
        }

        return view('modules.show', ['module' => $module]);
    }

    public function start(Request $request, Module $module)
    {
        $user = auth()->user();

        // Attach if not already attached
        if (! $user->modules->contains($module->id)) {
            $user->modules()->attach($module->id, [
                'status' => 'in_progress',
                'current_difficulty' => 'easy',
                'last_activity_at' => now(),
            ]);
        }

        return redirect()->route('modules.quiz', $module);
    }
}
