<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Disaster Shield: declared or weather-suggested events and the farmers' damage reports. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('disaster_events', function (Blueprint $t) {
            $t->id();
            $t->string('type', 20);                  // flood | flash_flood | cyclone | hailstorm | drought | cold_wave
            $t->string('name');
            $t->json('districts');                   // canonical district names
            $t->json('upazilas')->nullable();        // empty = the whole district
            $t->date('starts_on');
            $t->date('ends_on')->nullable();
            $t->string('status', 20)->default('active')->index(); // suggested | active | closed
            $t->string('source', 20)->default('manual');          // manual | weather | demo
            $t->foreignId('declared_by')->nullable()->constrained('users')->nullOnDelete();
            $t->text('note')->nullable();
            $t->json('signal')->nullable();          // what a weather suggestion was based on
            $t->timestamp('notified_at')->nullable();
            $t->boolean('is_demo')->default(false)->index();
            $t->timestamps();
        });

        Schema::create('damage_reports', function (Blueprint $t) {
            $t->id();
            $t->foreignId('disaster_event_id')->constrained()->cascadeOnDelete();
            $t->foreignId('field_id')->constrained()->cascadeOnDelete();
            $t->foreignId('crop_cycle_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('farmer_id')->constrained('users')->cascadeOnDelete();
            $t->foreignId('submitted_by')->constrained('users');
            $t->string('crop', 40);
            $t->string('damage_type', 20);
            $t->unsignedTinyInteger('loss_pct');
            $t->decimal('area_acres', 10, 3);
            $t->unsignedInteger('expected_kg');      // YieldMax mid estimate at report time
            $t->decimal('price_per_kg', 10, 2);
            $t->string('price_source', 20);          // dam | reference | fallback
            $t->unsignedInteger('loss_kg');
            $t->decimal('loss_bdt', 14, 2);
            $t->string('status', 20)->default('pending')->index(); // pending | approved | adjusted | rejected
            $t->unsignedTinyInteger('verified_loss_pct')->nullable();
            $t->unsignedInteger('verified_loss_kg')->nullable();
            $t->decimal('verified_loss_bdt', 14, 2)->nullable();
            $t->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('reviewed_at')->nullable();
            $t->text('review_note')->nullable();
            $t->text('note')->nullable();
            $t->json('photos')->nullable();          // private-disk paths
            $t->string('voice_path')->nullable();    // private-disk path
            $t->string('district')->nullable()->index();
            $t->string('upazila')->nullable();
            $t->boolean('is_demo')->default(false);
            $t->timestamps();
            $t->unique(['disaster_event_id', 'field_id']);
            $t->index(['disaster_event_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('damage_reports');
        Schema::dropIfExists('disaster_events');
    }
};
