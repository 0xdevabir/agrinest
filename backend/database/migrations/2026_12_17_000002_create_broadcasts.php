<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** G3: an officer's advisory sent by SMS and in-app alert to farmers chosen by crop, union and risk. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('broadcasts', function (Blueprint $t) {
            $t->id();
            $t->foreignId('officer_id')->constrained('users');
            $t->string('district')->nullable();
            $t->json('audience'); // the filters used, plus the officer's area at the time
            $t->text('body');
            $t->unsignedInteger('recipients')->default(0);
            $t->unsignedInteger('queued')->default(0);
            $t->string('status', 20)->default('sending'); // sending | sent
            $t->timestamps();
            $t->index(['officer_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('broadcasts');
    }
};
