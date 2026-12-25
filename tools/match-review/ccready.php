<?php

// Tool (2026-12-25): two reads of the logger's own stored rounds that no other tool makes.
//  1. Crowd control that LANDED on the logger, with how long since they last pressed each answer
//     (default Fade and Shadow Word: Death) and the answer's cooldown from their own kit when the kit
//     has it. ccavoid.php reads the other half, crowd control that failed to land.
//  2. A buff the logger gives (default Power Infusion): each press, on whom, and what the player it
//     went on cast within 6s either side, so a pairing ("PI when the Evoker flies") can be checked
//     game by game, won against lost.
// Reads only. Names players: run it, read it, never commit its output.
//
//   php -d memory_limit=1G tools/match-review/ccready.php [--since=2026-12-25] [--bracket=3v3]
//       [--answers="Fade,Shadow Word: Death"] [--buff="Power Infusion"] [--window=6]
//
// Written for Chriso's 25 Dec 3v3 session (Disc with a DK and a Devastation Evoker):
// match-review-analysis.md, "2026-12-25: Power Infusion with Deep Breath, and control taken with
// Fade ready". An answer "ready" here means only "not pressed within its cooldown": the log cannot
// see range, line of sight, the cast bar the player saw, or whether the answer can dodge that spell.
require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$opt = getopt('', ['since::', 'bracket::', 'answers::', 'buff::', 'window::', 'user::']);
$since = $opt['since'] ?? now()->subDay()->toDateString();
$bracket = $opt['bracket'] ?? '3v3';
$answers = array_map('trim', explode(',', $opt['answers'] ?? 'Fade,Shadow Word: Death'));
$buff = $opt['buff'] ?? 'Power Infusion';
$window = (float) ($opt['window'] ?? 6);
$lock = ['Incapacitate', 'Disorient', 'Stun', 'Silence', 'Polymorph', 'Fear', 'Horror', 'Cyclone', 'Sleep'];

$rounds = App\Models\ArenaRound::where('user_id', (int) ($opt['user'] ?? 2))->where('played_at', '>=', $since)
    ->when($bracket !== 'all', fn ($q) => $q->where('bracket', $bracket))->orderBy('played_at')->get();
$tally = ['landed' => 0, 'readyFor' => array_fill_keys($answers, 0)];

foreach ($rounds as $r) {
    $a = $r->payload['analysis'] ?? null;
    if (! $a || empty($a['timeline'])) {
        continue;
    }
    $pl = collect($a['players'])->keyBy('guid');
    $me = $pl->firstWhere('logger', true);
    $short = fn ($g) => explode('-', $pl[$g]['name'] ?? '?')[0];
    $casts = $a['timeline']['casts'];
    $mine = collect($casts[$me['guid']] ?? []);
    $kit = collect($me['kit'] ?? [])->keyBy('name');
    printf("\n=== %s  %s  %s  %ss  us: %s | them: %s\n", $r->played_at, $r->bracket, $a['won'] ? 'WON' : 'lost', $r->payload['metadata']['durationInSeconds'] ?? '?',
        $pl->where('side', $me['side'])->map(fn ($p) => $p['spec'].' '.$short($p['guid']))->implode(', '),
        $pl->where('side', '!=', $me['side'])->map(fn ($p) => $p['spec'])->implode(', '));

    foreach ($mine->where(1, $buff)->unique(fn ($c) => (int) round($c[0])) as $b) {
        $on = $b[2] ?? null;
        $near = collect($casts[$on] ?? [])->filter(fn ($c) => abs($c[0] - $b[0]) <= $window)
            ->map(fn ($c) => sprintf('%s %+.1f', $c[1], $c[0] - $b[0]))->implode(', ');
        printf("  %s @%ds on %s (%s) | their casts within %gs: %s\n", $buff, $b[0], $on ? $short($on) : '?', $pl[$on]['spec'] ?? '?', $window, $near ?: '-');
    }

    foreach ($a['timeline']['control'] as $x) {
        [$on, $from, $spell, $kind, $t0, $t1] = $x + [null, null, null, null, 0, 0];
        if ($on !== $me['guid'] || ! in_array($kind, $lock, true) || ($pl[$from]['side'] ?? null) === $me['side']) {
            continue;
        }
        $tally['landed']++;
        $said = [];
        foreach ($answers as $ans) {
            $last = $mine->filter(fn ($c) => $c[1] === $ans && $c[0] < $t0)->max(0);
            $cd = $kit[$ans]['cd'] ?? null;
            $ready = $cd !== null && ($last === null || $t0 - $last >= $cd);
            if ($ready) {
                $tally['readyFor'][$ans]++;
            }
            $said[] = sprintf('%s %s%s', $ans, $last === null ? 'not pressed yet' : sprintf('last %.0fs before', $t0 - $last),
                $cd === null ? ' (cooldown not in kit)' : ($ready ? ' READY' : ''));
        }
        printf("  control on you @%.1fs %s (%s) %.1fs from %s | %s\n", $t0, $spell, $kind, $t1 - $t0, $pl[$from]['spec'] ?? '?', implode(' | ', $said));
    }
    foreach ($a['deaths'] ?? [] as $d) {
        printf("  death @%.0fs: %s (%s)\n", $d['t'], $short($d['who']), $pl[$d['who']]['spec'] ?? '?');
    }
}
printf("\n%d rounds. Control landed on you %d times; with each answer not pressed within its cooldown: %s\n", $rounds->count(), $tally['landed'],
    collect($tally['readyFor'])->map(fn ($n, $k) => "{$k} {$n}")->implode(', '));
