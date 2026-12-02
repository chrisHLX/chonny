<?php

/*
 * V2 (docs/tools.md, "V2"): the next MindCollector, built beside the current one and shown only on
 * Chriso's PC until it is released as one product. Your Games gains Players and Tools tabs, and the
 * tools read every stored game. Off unless MC_V2=true, and only in the local environment
 * (App\Support\V2::on()), so production never shows it whatever its .env says.
 */
return [
    'enabled' => (bool) env('MC_V2', false),

    // The account V2 signs in as on the local site; the account with the most stored rounds if blank.
    'user' => env('MC_V2_USER'),
];
