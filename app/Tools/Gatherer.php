<?php

namespace App\Tools;

/**
 * Something that picks games: it takes game sets and hands back narrower ones, with a report of what
 * it kept and why, so the person running a reader can see what the read will rest on. docs/tools.md.
 */
interface Gatherer
{
    /** Short and plain: "Same situation". */
    public function name(): string;

    /** @return array{sets: list<GameSet>, report: array<string, mixed>} */
    public function gather(GameSet ...$sets): array;
}
