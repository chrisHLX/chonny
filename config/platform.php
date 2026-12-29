<?php

/*
 * The games on MindCollector (2026-10-17): the platform home's cards, the sidebar's game switcher
 * and each coming game's page all read this one list, so adding a game is one entry here plus its
 * own route group.
 *
 * `live` games have pages; `soon` games have a page that says what is coming and lets a player ask
 * to be told (game_interests). Each game's colour is its identity colour, used the way class colours
 * are: for the game's own marks, never for text.
 */

return [
    'games' => [
        // Retail WoW goes by its expansion since 2026-11-19 (Chriso), beside Forever as a tab of its
        // own: the two are different games to the player, with different menus. `label` heads the
        // game's menu in the sidebar; `image` is the home card's picture.
        'wow' => [
            'name' => 'World of Warcraft: Midnight',
            'short' => 'Midnight',
            'label' => 'WoW: Midnight',
            'status' => 'live',
            'route' => 'wow.home',
            'icon' => 'badge-wow',
            'color' => '#C8952C',
            'tagline' => 'In-depth arena analysis for every game you play. Find out why you lost, watch each GCD on the timeline, and plan with PvP guides, 3v3 comps and the Matchup Lab.',
            'image' => '/images/app/card.webp',
            'cta' => 'Open Midnight',
        ],
        'forever' => [
            'name' => 'WoW Forever',
            'short' => 'Forever',
            'label' => 'WoW Forever',
            'status' => 'live',
            'route' => 'wow.forever',
            'icon' => 'badge-forever',
            'color' => '#34C38F',
            'tagline' => 'MindCollector Auction House scans the AH for the cheapest recipes to level, the most profitable crafts and what\'s selling. With OBS it records every PvP fight too.',
            'image' => '/images/forever/professions.webp',
            'cta' => 'Open Forever',
            'new' => true,
        ],
        'sc2' => [
            'name' => 'StarCraft II',
            'short' => 'SC2',
            'status' => 'soon',
            'route' => 'sc2',
            'icon' => 'badge-sc2',
            'color' => '#3FA7F5',
            'tagline' => 'Ladder replay analysis. Find out why you lost, check your build against the clock, and look up every unit, building and upgrade.',
            // Blizzard's own press screenshot, shown whole and unchanged beside its notice, as its
            // fan-site rules ask (docs/sc2/plan.md, "The card's picture").
            'cover' => '/images/sc2/card.webp',
            'cover_whole' => true,
            'notice' => 'StarCraft II screenshot © Blizzard Entertainment, Inc. All rights reserved. StarCraft and Blizzard Entertainment are trademarks or registered trademarks of Blizzard Entertainment, Inc. in the U.S. and/or other countries. MindCollector is a free fan site and is not affiliated with or endorsed by Blizzard Entertainment.',
            'now_title' => 'Units and Quizzes',
            // Open already, before the rest (2026-10-18), each at a route of the game's own.
            'now' => [
                ['title' => 'Units and buildings', 'body' => 'What everything costs, how long it takes, and the quickest way to get to it from your first base.', 'route' => 'sc2-units', 'cta' => 'Look one up'],
                ['title' => 'Unit and tech quizzes', 'body' => 'Terran, Protoss and Zerg: costs, supply, build times, the tech tree and what each unit can hit, from the game\'s own data.', 'route' => 'sc2-quiz', 'cta' => 'Take a quiz'],
                ['title' => 'How do you play?', 'body' => 'Pick your race, then ten questions about the choices you make on the ladder. There are no right answers, and you find out what kind of player you are.', 'route' => 'sc2-diagnostic', 'cta' => 'Start'],
            ],
            'coming' => [
                ['title' => 'Replay reviews', 'body' => 'Drop in your replays and get each game broken down: your build against the clock, workers and army over time, supply blocks, and where the game was won or lost.'],
                ['title' => 'See what to improve', 'body' => 'Your games compared with the players you face, and each session against the ones before.'],
            ],
        ],
        'lol' => [
            'name' => 'League of Legends',
            'short' => 'LoL',
            'status' => 'soon',
            'route' => 'lol',
            // On the home and the switcher since 2026-12-29 (Chriso), with its playstyle questions
            // to open. What comes next, and what Riot asks for first: docs/lol/plan.md.
            'icon' => 'badge-lol',
            'color' => '#0AC8B9',
            'tagline' => 'Ranked game analysis. Find out why you lost and what you need to improve.',
            // Riot's art from Data Dragon, made by tools/lol-art.php.
            'cover' => '/images/lol/card.webp',
            'hero' => '/images/lol/hero.webp',
            'now_title' => 'How You Play Ranked',
            'now' => [
                ['title' => 'How do you play?', 'body' => 'Pick your role, then ten questions about what you\'d do in a game. There are no right answers, and you find out what kind of player you are.', 'route' => 'lol-diagnostic', 'cta' => 'Start',
                    'pictures' => ['Top' => '/images/lol/top.webp', 'Jungle' => '/images/lol/jungle.webp', 'Mid' => '/images/lol/mid.webp', 'ADC' => '/images/lol/bot.webp', 'Support' => '/images/lol/support.webp']],
            ],
            'coming' => [
                ['title' => 'Game reviews', 'body' => 'Every ranked game broken down: what won or lost it, compared with the players in your match.', 'image' => '/images/lol/reviews.webp'],
                ['title' => 'See what to improve', 'body' => 'Your play compared with the players in your matches, session by session.', 'image' => '/images/lol/improve.webp'],
            ],
            // Riot's own wording, which it wants where players can see it (developer.riotgames.com/policies/general).
            'notice' => 'MindCollector isn\'t endorsed by Riot Games and doesn\'t reflect the views or opinions of Riot Games or anyone officially involved in producing or managing Riot Games properties. Riot Games, and all associated properties are trademarks or registered trademarks of Riot Games, Inc.',
        ],
    ],
];
