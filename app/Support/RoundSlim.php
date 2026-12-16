<?php

namespace App\Support;

use App\Models\ArenaRound;
use Illuminate\Support\Facades\DB;

/**
 * Each stored round cut down to what the summary pages read (Improve, Comps, Classes, Teammates and
 * the game list), kept in a file per round, so a page build reads the small copy instead of decoding
 * every payload in full (2026-12-16).
 *
 * Why: every upload rebuilds a player's summary pages from all their rounds, and each builder read
 * every payload (~220 KB of JSON a round) again: about six full decodes of the whole account per
 * build. UndeadHunter's 1,164 rounds were 248 MB of payload, so one build decoded ~1.5 GB, ran 82s
 * against the queue's 85s and peaked at 1.2 GB on the 2 GB server; it timed out twelve times on
 * 14-15 Dec while he played.
 *
 * What goes: the parts no summary page reads (checked by building every summary page from the full
 * payload and from this copy, and comparing them byte for byte): `combatants`, `moments`, the
 * metadata but the length, throughput but each player's damage taken, each player's kit, the hits
 * before each death,
 * a go's burst, cover detail beyond `bigDown` and its defensive names, the overlaps, and the
 * timeline's defensive and offensive uptimes. A game's own card is drawn from the full payload, one
 * game at a time (GameCardService), and never from this copy.
 *
 * A cached copy is stamped with the round's `updated_at` and a key of this file's code: every
 * payload write goes through Eloquent, which moves `updated_at`, and the model's saved hook also
 * deletes the copy; a change to slim() here makes every copy stale on its own. A raw
 * `DB::table('arena_rounds')` payload write needs the cache folder emptied.
 */
class RoundSlim
{
    /** The columns of a round besides its payload: what the builders read from the row itself. */
    public const COLUMNS = ['id', 'user_id', 'lobby_id', 'sequence', 'roster_key', 'match_id', 'bracket', 'played_at', 'created_at', 'updated_at'];

    private static ?string $key = null;

    public static function dir(): string
    {
        // Tests keep their own: their round ids would otherwise overwrite the real copies.
        return storage_path(app()->runningUnitTests() ? 'framework/testing/round-slim' : 'app/round-slim');
    }

    /** What a copy depends on besides the round: the code that cuts it. */
    private static function key(): string
    {
        return self::$key ??= substr(md5_file(__FILE__), 0, 16);
    }

    /** The cut itself: a payload in, what the summary pages read out. */
    public static function slim(array $payload): array
    {
        $a = $payload['analysis'] ?? null;
        if (! is_array($a)) {
            return [];
        }
        foreach ($a['deaths'] ?? [] as $i => $d) {
            if (is_array($d)) {
                unset($a['deaths'][$i]['hits'], $a['deaths'][$i]['defensives30s']);
            }
        }
        foreach ($a['goes'] ?? [] as $i => $g) {
            if (! is_array($g)) {
                continue;
            }
            unset($a['goes'][$i]['burst'], $a['goes'][$i]['defNames']);
            if (isset($g['cover']) && is_array($g['cover'])) {
                $a['goes'][$i]['cover'] = array_intersect_key($g['cover'], ['bigDown' => true]);
            }
        }
        foreach ($a['players'] ?? [] as $i => $pl) {
            if (is_array($pl)) {
                unset($a['players'][$i]['kit']); // what each player could press: the game's own card draws it
            }
        }
        unset($a['overlaps']);
        // Where everyone stood (the card's Map tab): no summary page reads it.
        unset($a['positions']);
        if (isset($a['timeline']) && is_array($a['timeline'])) {
            unset($a['timeline']['defUp'], $a['timeline']['offUp']);
        }

        $out = ['analysis' => $a];
        if (isset($payload['metadata']['durationInSeconds'])) {
            $out['metadata'] = ['durationInSeconds' => $payload['metadata']['durationInSeconds']];
        }
        if (isset($payload['throughput']['players']) && is_array($payload['throughput']['players'])) {
            // Keys kept: Improve lines damage taken up with the analysis's players by key.
            $out['throughput'] = ['players' => array_map(
                fn ($p) => is_array($p) && array_key_exists('damageTaken', $p) ? ['damageTaken' => $p['damageTaken']] : [],
                $payload['throughput']['players'],
            )];
        }

        return $out;
    }

    /**
     * The slim copy of each round given (rounds read without their payload, with COLUMNS), by id.
     * A copy that is missing or stale is cut from the payload, read once, and saved.
     *
     * @param  iterable<ArenaRound>  $rounds
     * @return array<int, array>
     */
    public static function many(iterable $rounds): array
    {
        $dir = self::dir();
        $key = self::key();
        $out = [];
        $missing = [];
        foreach ($rounds as $r) {
            $hit = self::read($dir, $r->id, $key, (string) $r->getRawOriginal('updated_at'));
            if ($hit !== null) {
                $out[$r->id] = $hit;
            } else {
                $missing[] = $r->id;
            }
        }
        if ($missing === []) {
            return $out;
        }

        if (! is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        // Raw rows, so the payload is decoded once here and not again by the model's cast.
        foreach (DB::table('arena_rounds')->whereIn('id', $missing)->get(['id', 'updated_at', 'payload']) as $row) {
            $slim = self::slim(json_decode((string) $row->payload, true) ?: []);
            // Stamped with the updated_at this read saw, so a write since is caught next time.
            self::write($dir, $row->id, $key, (string) $row->updated_at, $slim);
            $out[$row->id] = $slim;
        }

        return $out;
    }

    /** The copy is cut again at the next read: for a payload that changed. */
    public static function forget(int $id): void
    {
        @unlink(self::dir()."/{$id}.json");
    }

    /** A cached copy: a header line `{key}\t{updated_at}`, then the JSON. Null when missing or stale. */
    private static function read(string $dir, int $id, string $key, string $stamp): ?array
    {
        $raw = @file_get_contents("{$dir}/{$id}.json");
        if ($raw === false) {
            return null;
        }
        $nl = strpos($raw, "\n");
        if ($nl === false || substr($raw, 0, $nl) !== "{$key}\t{$stamp}") {
            return null;
        }
        $slim = json_decode(substr($raw, $nl + 1), true);

        return is_array($slim) ? $slim : null;
    }

    /** Written whole, then moved into place, so a build that dies midway leaves no half copy. */
    private static function write(string $dir, int $id, string $key, string $stamp, array $slim): void
    {
        $path = "{$dir}/{$id}.json";
        file_put_contents($path.'.tmp', "{$key}\t{$stamp}\n".json_encode($slim));
        rename($path.'.tmp', $path);
    }
}
