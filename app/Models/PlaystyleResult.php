<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A finished "How do you play?" (App\Quiz\Playstyle, App\Livewire\Quizzes\PlaystylePlay). */
class PlaystyleResult extends Model
{
    protected $fillable = ['game', 'role', 'answers', 'scales', 'style', 'note', 'fits', 'user_id', 'session_id'];

    protected $casts = ['answers' => 'array', 'scales' => 'array'];
}
