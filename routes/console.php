<?php

use App\Models\PlaystyleResult;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('next-steps:expire')->daily();

// What players typed in "How do you play?" goes after 30 days, as the privacy page says.
Schedule::call(fn () => PlaystyleResult::forgetWords())->daily()->name('playstyle:forget-words');
