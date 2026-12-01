<?php

namespace App\Tools;

/**
 * Something that reads game sets and says what it found. The person running it picks the sets; the
 * tool only reads them. docs/tools.md has the idea, the tools built, and what a new one must handle.
 */
interface Tool
{
    /** Short and plain, as a person would name it: "Compare two players". */
    public function name(): string;

    /** How many game sets it reads. */
    public function sets(): int;

    /** @return array<string, mixed> what it found, as data a command prints or a page draws */
    public function run(GameSet ...$sets): array;
}
