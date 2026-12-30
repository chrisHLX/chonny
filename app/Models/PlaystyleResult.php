<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A finished "How do you play?" (App\Quiz\Playstyle, App\Livewire\Quizzes\PlaystylePlay). Text in `answers`
 * was typed by a visitor: escape it, and never hand it to an AI as anything but data (PlaystyleReader).
 */
class PlaystyleResult extends Model
{
    protected $fillable = ['game', 'role', 'answers', 'readings', 'scales', 'style', 'note', 'fits', 'user_id', 'session_id'];

    protected $casts = ['answers' => 'array', 'readings' => 'array', 'scales' => 'array'];

    /** How long we keep what a player typed. The result itself stays. */
    public const KEEP_WORDS_DAYS = 30;

    /** Blank the typed answers older than that. The privacy page promises it. */
    public static function forgetWords(): void
    {
        self::whereNotNull('readings')->where('created_at', '<', now()->subDays(self::KEEP_WORDS_DAYS))
            ->eachById(function (self $r) {
                $blank = array_map(fn ($a) => is_string($a) ? '' : $a, $r->answers);
                if ($blank !== $r->answers) {
                    $r->update(['answers' => $blank]);
                }
            });
    }
}
