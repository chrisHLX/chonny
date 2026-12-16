<?php

namespace App\Http\Controllers;

use App\Http\Services\GameUpdatesService;
use App\Models\PageViewEvent;

/** Latest updates (/wow/updates, 2026-12-16): what each spell-data import changed, by class. */
class GameUpdatesController extends Controller
{
    public function show(GameUpdatesService $updates)
    {
        PageViewEvent::log('game_updates');

        return view('updates', ['updates' => $updates->updates()]);
    }
}
