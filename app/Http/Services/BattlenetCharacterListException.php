<?php

namespace App\Http\Services;

use App\Models\BattlenetAccount;

/**
 * Battle.net confirmed who the player is but refused part of the character list: one or more
 * regions answered something other than 200 or 404 (a 403 on the US list, 2026-12-20, turned a
 * new player away at the sign-in page four times before they signed up with Google instead).
 *
 * It is not a failed sign-in. The identity is real, so the player is signed in or linked, the
 * regions that did answer are kept, and nothing stored is deleted on the strength of a list that
 * is known to be incomplete. Carries what was read ($characters), what was refused ($failed,
 * region => status) and, once the link is saved, the account.
 */
class BattlenetCharacterListException extends BattlenetApiException
{
    public ?BattlenetAccount $account = null;

    /**
     * @param  list<array<string, mixed>>  $characters  the regions that answered, as accountCharacters() returns them
     * @param  array<string, int|string>  $failed  region => HTTP status, or 'no answer'
     */
    public function __construct(public readonly array $characters, public readonly array $failed)
    {
        $parts = collect($failed)->map(fn ($status, $region) => "the {$region} character list ({$status})")->implode(', ');

        parent::__construct("Battle.net did not return {$parts}.");
    }

    public function withAccount(BattlenetAccount $account): static
    {
        $this->account = $account;

        return $this;
    }

    /** One sentence for the player, after the part that worked. */
    public function note(): string
    {
        $regions = collect(array_keys($this->failed))->map(fn ($r) => strtoupper($r))->join(', ', ' and ');

        return "Battle.net didn't share your World of Warcraft characters in {$regions}"
            .(count($this->failed) === 1 ? ' (it answered '.array_values($this->failed)[0].')' : '')
            .', so characters there may be missing or out of date on MindCollector.'
            .' Link Battle.net again from My Characters to try again.';
    }
}
