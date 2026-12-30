<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An answer a player wrote themselves sits in `answers` as text where the others are option numbers, and
 * `readings` says what it counted for, by question position: the scales the AI read it as
 * (PlaystyleReader), or {"pick": n} once the player has said which option is closest. No entry: not counted.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('playstyle_results', fn (Blueprint $table) => $table->json('readings')->nullable()->after('answers'));
    }

    public function down(): void
    {
        Schema::table('playstyle_results', fn (Blueprint $table) => $table->dropColumn('readings'));
    }
};
