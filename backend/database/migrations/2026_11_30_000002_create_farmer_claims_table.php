<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** An agent's request to manage an existing farmer, which the farmer approves or declines. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('farmer_claims', function (Blueprint $t) {
            $t->id();
            $t->foreignId('agent_id')->constrained('users')->cascadeOnDelete();
            $t->foreignId('farmer_id')->constrained('users')->cascadeOnDelete();
            $t->string('status')->default('pending'); // pending | approved | declined | cancelled
            $t->timestamp('decided_at')->nullable();
            $t->timestamps();

            $t->index(['farmer_id', 'status']);
            $t->index(['agent_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('farmer_claims');
    }
};
