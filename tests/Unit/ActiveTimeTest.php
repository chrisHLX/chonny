<?php

use App\Support\ActiveTime;
use Tests\TestCase;

uses(TestCase::class);

/**
 * ActiveTime: busy through cast times and channels, a shuffle round ended at its first death, time
 * locked out never idle. The cast-time table is data/cast-times.json (Penance channels, Mind Blast casts).
 */
function activeRound(array $casts, array $control = [], array $deaths = []): array
{
    return [
        'timeline' => ['casts' => ['P' => $casts], 'control' => $control],
        'deaths' => $deaths,
        'breakdown' => ['P' => ['alive' => 60.0, 'idle' => 99.0, 'casts' => count($casts)]],
        'habits' => ['P' => ['free' => 60.0]],
    ];
}

test('a channel and a hard cast are busy time, not idle', function () {
    $table = ActiveTime::table();
    expect($table['Penance']['channel'] ?? 0)->toBeGreaterThan(1.0)
        ->and($table['Mind Blast']['cast'] ?? 0)->toBeGreaterThan(0.5);

    // Penance at 0 channels to ~1.8; the next press is a Mind Blast landing at 3.0, cast from ~2.1.
    $read = ActiveTime::of(activeRound([[0.0, 'Penance', 'X'], [3.0, 'Mind Blast', 'X']]), 'P', 4.4);

    expect($read['idle'])->toBe(0.0)->and($read['gaps'])->toBe([]);
});

test('a stretch of nothing counts in full, and time locked out does not', function () {
    $round = activeRound([[0.0, 'Unknown Instant', 'X'], [10.0, 'Unknown Instant', 'X']],
        [['P', 'Q', 'Kidney Shot', 'Stun', 4.0, 8.0, null]]);

    // Busy 0-1.5 and 10-11.5; stunned 4-8: idle is 1.5-4 and 8-10.
    $read = ActiveTime::of($round, 'P', 11.5);

    expect($read['idle'])->toBe(4.5)
        ->and($read['gaps'])->toBe([[1.5, 4.0], [8.0, 10.0]])
        ->and($read['free'])->toBe(7.5);
});

test('a Solo Shuffle round ends at its first death; other brackets do not', function () {
    $round = activeRound([[0.0, 'Unknown Instant', 'X']], [], [['t' => 20.0, 'who' => 'Q']]);

    expect(ActiveTime::roundEnd($round, 'Rated Solo Shuffle'))->toBe(20.0)
        ->and(ActiveTime::roundEnd($round, '3v3'))->toBe(INF);

    $fixed = ActiveTime::correct($round, 'Rated Solo Shuffle');
    expect($fixed['breakdown']['P']['alive'])->toBe(20.0)
        ->and($fixed['breakdown']['P']['aliveLogged'])->toBe(60.0)
        ->and($fixed['breakdown']['P']['idle'])->toBe(18.5)
        ->and($fixed['habits']['P']['free'])->toBe(20.0)
        ->and(ActiveTime::correct($fixed, 'Rated Solo Shuffle'))->toBe($fixed);
});
