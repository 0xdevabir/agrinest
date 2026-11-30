<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Krishi Passport: consented share links and the log of who opened them. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('passport_shares', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->foreignId('consent_id')->nullable()->constrained()->nullOnDelete();
            // Only a hash of the token is searchable; the token itself is kept encrypted so the owner can copy the link again.
            $t->string('token_hash', 64)->unique();
            $t->text('token_encrypted');
            $t->string('purpose', 20);   // loan | insurance | buyer
            $t->string('scope', 20);     // summary | summary_map
            // The frozen snapshot as canonical JSON (text, not jsonb, so the bytes never change).
            $t->longText('snapshot');
            $t->string('snapshot_hash', 64)->index();
            $t->string('signature', 64);
            $t->unsignedTinyInteger('score')->nullable();
            $t->timestamp('expires_at');
            $t->timestamp('revoked_at')->nullable();
            $t->unsignedInteger('view_count')->default(0);
            $t->timestamp('last_viewed_at')->nullable();
            $t->timestamps();
            $t->index(['user_id', 'revoked_at']);
        });

        Schema::create('passport_views', function (Blueprint $t) {
            $t->id();
            $t->foreignId('passport_share_id')->constrained()->cascadeOnDelete();
            $t->string('ip_hash', 64);   // keyed hash: the raw IP is never stored
            $t->string('via', 10);       // page | api | verify
            $t->string('agent', 40)->nullable(); // coarse browser family, not the full user agent
            $t->timestamp('created_at');
            $t->index(['passport_share_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('passport_views');
        Schema::dropIfExists('passport_shares');
    }
};
