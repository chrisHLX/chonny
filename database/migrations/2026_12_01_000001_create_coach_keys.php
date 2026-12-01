<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A key per computer for the desktop app (2026-12-01). The account held one key
 * (users.coach_token_hash), so connecting a laptop cut off the PC: its games stopped uploading and its
 * Auction House prices stopped, with only a status line in the app to say so. Now each connect adds a
 * key (User::issueCoachToken keeps the newest User::COACH_KEYS) and "Disconnect every computer" on
 * Your games removes them all. Each account's current key is copied across, so nothing connected now
 * has to connect again. users.coach_token_at stays as "last connected"; coach_token_hash is unused.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('coach_keys', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('hash', 64)->unique();
            $table->timestamp('created_at')->nullable();
        });

        foreach (DB::table('users')->whereNotNull('coach_token_hash')->get(['id', 'coach_token_hash', 'coach_token_at']) as $u) {
            DB::table('coach_keys')->insert(['user_id' => $u->id, 'hash' => $u->coach_token_hash, 'created_at' => $u->coach_token_at ?? now()]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('coach_keys');
    }
};
