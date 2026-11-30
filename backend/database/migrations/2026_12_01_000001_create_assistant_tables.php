<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Krishi Bondhu: questions and answers (text only, never audio) and questions sent to an officer. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('assistant_messages', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->foreignId('field_id')->nullable()->constrained()->nullOnDelete();
            $t->text('question');
            $t->text('answer_bn');
            $t->text('answer_en')->nullable();
            $t->json('citations')->nullable();
            $t->string('confidence', 10);          // low | medium | high
            $t->boolean('needs_officer')->default(false);
            $t->json('safety_flags')->nullable();
            $t->string('mode', 12);                // ai | cached | guardrail | off_topic
            $t->string('lang', 2)->default('bn');
            $t->json('context')->nullable();       // the "personalised with" chips, no personal data
            $t->timestamps();
            $t->index(['user_id', 'id']);
        });

        Schema::create('officer_questions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('farmer_id')->constrained('users')->cascadeOnDelete();
            $t->foreignId('asked_by')->constrained('users')->cascadeOnDelete();
            $t->foreignId('field_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('assistant_message_id')->nullable()->constrained()->nullOnDelete();
            $t->string('district', 80);
            $t->text('question');
            $t->text('ai_answer')->nullable();
            $t->string('status', 10)->default('open'); // open | answered
            $t->text('answer')->nullable();
            $t->foreignId('answered_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('answered_at')->nullable();
            $t->timestamps();
            $t->index(['district', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('officer_questions');
        Schema::dropIfExists('assistant_messages');
    }
};
