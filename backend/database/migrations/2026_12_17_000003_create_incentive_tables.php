<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * G1: government incentive programs (seed, fertilizer…). Eligible farmers come from the land
 * record, an officer approves them, and handover is confirmed with a code sent to the farmer.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('incentive_programs', function (Blueprint $t) {
            $t->id();
            $t->string('name_bn');
            $t->string('name_en')->nullable();
            $t->string('district')->nullable(); // null: whole country (admins only)
            $t->string('upazila')->nullable();
            $t->string('crop', 30);
            $t->decimal('min_acres', 8, 3)->default(0);
            $t->decimal('max_acres', 8, 3)->nullable(); // small and marginal farmers only, for example
            $t->json('items'); // [{name_bn, name_en, qty, unit}]
            $t->string('status', 20)->default('open'); // open | closed
            $t->foreignId('created_by')->constrained('users');
            $t->date('ends_on')->nullable();
            $t->timestamps();
            $t->index(['district', 'status']);
        });

        Schema::create('incentive_beneficiaries', function (Blueprint $t) {
            $t->id();
            $t->foreignId('program_id')->constrained('incentive_programs')->cascadeOnDelete();
            $t->foreignId('farmer_id')->constrained('users');
            $t->foreignId('field_id')->nullable()->constrained('fields')->nullOnDelete();
            $t->decimal('acres', 8, 3);
            $t->string('status', 20)->default('eligible'); // eligible | approved | rejected | distributed
            $t->json('flags')->nullable(); // reasons to look twice, e.g. land added just before the program
            $t->string('reason')->nullable();
            $t->foreignId('approved_by')->nullable()->constrained('users');
            $t->timestamp('approved_at')->nullable();
            $t->foreignId('distributed_by')->nullable()->constrained('users');
            $t->timestamp('distributed_at')->nullable();
            $t->timestamps();
            $t->unique(['program_id', 'farmer_id']);
            $t->index(['program_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('incentive_beneficiaries');
        Schema::dropIfExists('incentive_programs');
    }
};
