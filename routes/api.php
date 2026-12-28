<?php

use App\Http\Controllers\Api\CoachPagesController;
use App\Http\Controllers\Api\CoachUploadController;
use Illuminate\Support\Facades\Route;

// The desktop app uploading a player's games, with the key from /wow/coach (a Bearer token, so no
// session and no CSRF). See CoachUploadController.
Route::post('/coach/round', [CoachUploadController::class, 'round'])->name('api.coach.round');
Route::post('/coach/measured', [CoachUploadController::class, 'measured'])->name('api.coach.measured');
Route::post('/coach/done', [CoachUploadController::class, 'done'])->name('api.coach.done');
Route::get('/coach/version', [CoachUploadController::class, 'version'])->name('api.coach.version');
// The app picking up its key once the player approves it in the browser (AppDownloadController).
Route::get('/coach/connect/{code}', [\App\Http\Controllers\AppDownloadController::class, 'pickup'])->middleware('throttle:120,1,app-connect-poll')->name('api.coach.connect');
// Which version of the app the website serves, so the app can update itself (AppDownloadController).
Route::get('/coach/app-version', [\App\Http\Controllers\AppDownloadController::class, 'appVersion'])->middleware('throttle:60,1,app-version')->name('api.coach.app-version');

// Notes, Ctrl+Shift+M marks, and the players in the game being played, from the app (CoachAppController).
Route::post('/coach/note', [\App\Http\Controllers\Api\CoachAppController::class, 'note'])->name('api.coach.note');
// Your plays for the team in front of you, asked once a round as the gates open (app 0.7).
Route::post('/coach/against', [\App\Http\Controllers\Api\CoachAppController::class, 'against'])->middleware('throttle:30,1,app-against')->name('api.coach.against');
Route::post('/coach/players', [\App\Http\Controllers\Api\CoachAppController::class, 'players'])->name('api.coach.players');
// The app's problems and its daily check-in (0.6.50, 2026-12-24; Api\CoachReportController).
Route::post('/coach/report', [\App\Http\Controllers\Api\CoachReportController::class, 'store'])->name('api.coach.report');
// A game card opened, a tab on it pressed, its timeline opened, in the app or on the site (TrackController::card,
// 2026-12-02). No key: the card names its game, and the game says whose it is.
Route::post('/coach/seen', [\App\Http\Controllers\TrackController::class, 'card'])->middleware('throttle:120,1,card-seen')->name('api.coach.seen');
// Uploading a game to the player's own YouTube channel (CoachYouTubeController, 2026-10-26).
Route::post('/coach/youtube/prepare', [\App\Http\Controllers\Api\CoachYouTubeController::class, 'prepare'])->middleware('throttle:30,1,app-youtube')->name('api.coach.youtube.prepare');
Route::post('/coach/youtube/uploaded', [\App\Http\Controllers\Api\CoachYouTubeController::class, 'uploaded'])->middleware('throttle:30,1,app-youtube')->name('api.coach.youtube.uploaded');
Route::get('/coach/youtube/videos', [\App\Http\Controllers\Api\CoachYouTubeController::class, 'videos'])->middleware('throttle:30,1,app-youtube-videos')->name('api.coach.youtube.videos');

// The desktop app reading the player's pages back, with the same key. See CoachPagesController.
Route::get('/coach/index', [CoachPagesController::class, 'index'])->name('api.coach.index');
Route::get('/coach/page/{file}', [CoachPagesController::class, 'page'])
    ->where('file', '[a-z0-9-]+\.html')->name('api.coach.page');
// One game's Watch page for the app's Videos tab: its timeline under the video the app recorded.
Route::get('/coach/watch/{lobby}', [CoachPagesController::class, 'watch'])
    ->where('lobby', '[0-9a-f]{32}')->middleware('throttle:60,1,app-watch')->name('api.coach.watch');

// WoW Forever auction house scans shared by the app, and everyone's prices back (ForeverMarketController).
Route::post('/forever/scan', [\App\Http\Controllers\Api\ForeverMarketController::class, 'scan'])->name('api.forever.scan');
Route::get('/forever/market', [\App\Http\Controllers\Api\ForeverMarketController::class, 'market'])->name('api.forever.market');
// Day by day prices for the items a player tracks or has looked at, kept for good (ForeverMarketService::history).
Route::get('/forever/history', [\App\Http\Controllers\Api\ForeverMarketController::class, 'history'])->name('api.forever.history');
// Blizzard's Forever posts for the app's From Blizzard tab and item pages; never sent to the addon (docs/context.md).
Route::get('/forever/context', \App\Http\Controllers\Api\ForeverContextController::class)
    ->middleware('throttle:30,1,forever-context')->name('api.forever.context');
// What the addon read about weapons, armour and vendors, for the gear page (ForeverGearController).
Route::post('/forever/items', [\App\Http\Controllers\Api\ForeverGearController::class, 'items'])->name('api.forever.items');
Route::post('/forever/vendors', [\App\Http\Controllers\Api\ForeverGearController::class, 'vendors'])->name('api.forever.vendors');
// The combat log lines of each saved Forever game, for measuring how the app finds fights (ForeverFightLogController).
Route::post('/forever/fights', [\App\Http\Controllers\Api\ForeverFightLogController::class, 'store'])->name('api.forever.fights');
