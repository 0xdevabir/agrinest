<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Outbreak Radar: detected disease clusters, and the farmers warned about each one (once). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('outbreaks', function (Blueprint $t) {
            $t->id();
            $t->string('disease', 60);
            $t->string('crop', 40);
            $t->string('district', 80)->nullable();
            $t->string('upazila', 80)->nullable();
            // Exact centre: internal only. Every response rounds it (config outbreak.privacy).
            $t->decimal('center_lat', 10, 7);
            $t->decimal('center_lng', 10, 7);
            $t->decimal('radius_km', 6, 2);
            $t->unsignedInteger('case_count');
            $t->unsignedInteger('verified_count');
            $t->decimal('weighted_cases', 8, 2);
            $t->json('scan_ids'); // internal: matches the cluster to itself across runs
            $t->timestamp('first_seen_at');
            $t->timestamp('last_seen_at');
            $t->string('status', 20)->default('active'); // active | resolved
            $t->timestamp('resolved_at')->nullable();
            $t->string('trend', 20)->default('new'); // new | growing | stable | declining
            $t->decimal('favourability', 4, 3)->nullable();
            $t->decimal('risk_score', 4, 3)->default(0);
            $t->string('risk_level', 10)->default('low');
            $t->text('why_bn')->nullable();
            $t->text('why_en')->nullable();
            $t->boolean('weather_cached')->default(false);
            $t->timestamps();
            $t->index(['status', 'disease']);
            $t->index(['status', 'district']);
        });

        Schema::create('outbreak_alerts', function (Blueprint $t) {
            $t->id();
            $t->foreignId('outbreak_id')->constrained()->cascadeOnDelete();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->foreignId('field_id')->nullable()->constrained()->nullOnDelete();
            $t->decimal('distance_km', 6, 2);
            $t->unsignedInteger('case_count');
            $t->foreignId('sms_log_id')->nullable()->constrained('sms_log')->nullOnDelete();
            $t->timestamps();
            // A farmer is warned about one outbreak at most once.
            $t->unique(['outbreak_id', 'user_id']);
            $t->index('user_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('outbreak_alerts');
        Schema::dropIfExists('outbreaks');
    }
};
