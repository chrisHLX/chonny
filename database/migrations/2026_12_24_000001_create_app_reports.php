<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What the desktop app reports about itself (app 0.6.50, 2026-12-24): its problems (an error line in
 * its Activity log, or a crash) and a daily check-in (its version, when it last found and last sent a
 * game). Before this nothing on a player's PC reported back, so the daily check email could not tell
 * an app that stopped sending from a player who stopped playing (docs/automation.md). On unless the
 * player turns it off in the app's Settings (Chriso's call, 2026-12-24). Kept 90 days: the daily
 * check removes older rows (ops:daily-report).
 *
 * kind: error, crash or checkin. A problem is one row per message per batch, with how many times it
 * was logged between first_at and last_at; a check-in keeps its fields in data.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('app_reports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 16);
            $table->text('message')->nullable();
            $table->unsignedInteger('count')->default(1);
            $table->string('app_version', 32)->nullable();
            $table->string('os', 64)->nullable();
            $table->timestamp('first_at')->nullable();
            $table->timestamp('last_at')->nullable();
            $table->json('data')->nullable();
            $table->timestamps();

            $table->index(['created_at', 'kind']);
            $table->index(['user_id', 'kind', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('app_reports');
    }
};
