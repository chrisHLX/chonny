<?php

namespace App\Http\Controllers;

use App\Http\Services\ContextLibrary;
use App\Http\Services\GameUpdatesService;
use App\Models\PageViewEvent;

/**
 * Latest updates (/wow/updates, 2026-12-16): Blizzard's posts, read into context entries
 * (ContextLibrary, docs/context.md), and what each spell-data import changed, by class.
 */
class GameUpdatesController extends Controller
{
    public function show(GameUpdatesService $updates, ContextLibrary $context)
    {
        PageViewEvent::log('game_updates');

        return view('updates', ['updates' => $updates->updates(), 'posts' => $context->forPage()]);
    }
}
