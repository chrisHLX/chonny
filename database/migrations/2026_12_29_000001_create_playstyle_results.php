<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One finished "How do you play?" (App\Quiz\Playstyle, 2026-12-29). A row is written only when the last
 * question is answered: the diagnostic it replaced wrote one on every page load, and hundreds of those were
 * crawlers. `fits` is the player's own answer to "Does this sound like you?" (yes, partly, no), the only
 * check there is on whether the result is right. `note` is the AI's paragraph (PlaystyleNoteService).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('playstyle_results', function (Blueprint $table) {
            $table->id();
            $table->string('game', 16);
            $table->string('role', 16);
            $table->json('answers');
            $table->json('scales');
            $table->string('style', 24);
            $table->text('note')->nullable();
            $table->string('fits', 8)->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('session_id', 100)->nullable();
            $table->timestamps();

            $table->index(['game', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('playstyle_results');
    }
};
