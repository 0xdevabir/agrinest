<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** WS4: market prices, SMS log, consent log, data-deletion requests and NDVI readings. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('market_prices', function (Blueprint $t) {
            $t->id();
            $t->string('commodity', 40);           // our id: rice, potato, onion…
            $t->string('variety', 120)->default(''); // DAM's own name, e.g. "মোটা চাল"
            $t->string('district', 80);
            $t->string('market', 120)->default('');
            $t->decimal('wholesale_min', 10, 2)->nullable();
            $t->decimal('wholesale_max', 10, 2)->nullable();
            $t->decimal('retail_min', 10, 2)->nullable();
            $t->decimal('retail_max', 10, 2)->nullable();
            $t->string('unit', 20)->default('kg');
            $t->date('price_date');
            $t->string('source', 40);              // dam_market_report | agripricebd | seed_demo …
            $t->timestamp('fetched_at');
            $t->timestamps();
            $t->unique(['commodity', 'variety', 'district', 'market', 'price_date', 'source'], 'market_prices_unique_row');
            $t->index(['commodity', 'district', 'price_date']);
        });

        // Only a masked number is kept; the job reads the live number from the user at send time.
        Schema::create('sms_log', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $t->string('phone_masked', 20);
            $t->string('template', 60);
            $t->text('body');
            $t->string('status', 20)->index(); // queued | sent | failed | skipped_no_consent
            $t->string('driver', 20);
            $t->unsignedSmallInteger('segments')->default(1);
            $t->boolean('unicode')->default(true);
            $t->text('provider_response')->nullable();
            $t->string('provider_message_id')->nullable();
            $t->unsignedTinyInteger('attempts')->default(0);
            $t->timestamp('sent_at')->nullable();
            $t->timestamps();
        });

        Schema::create('consents', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->string('purpose', 30); // sms | location | photo_training
            $t->string('version', 20);
            $t->timestamp('granted_at')->nullable();
            $t->timestamp('withdrawn_at')->nullable();
            $t->string('ip', 45)->nullable();
            $t->string('user_agent')->nullable();
            $t->timestamps();
            $t->index(['user_id', 'purpose']);
        });

        Schema::create('data_deletion_requests', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->index(); // no FK: the request outlives the account
            $t->string('status', 20); // anonymised | pending_review | completed
            $t->text('reason')->nullable();
            $t->string('ip', 45)->nullable();
            $t->timestamp('anonymised_at')->nullable();
            $t->timestamp('completed_at')->nullable();
            $t->timestamps();
        });

        Schema::create('ndvi_observations', function (Blueprint $t) {
            $t->id();
            $t->foreignId('field_id')->constrained()->cascadeOnDelete();
            $t->date('date_from');
            $t->date('date_to');
            $t->decimal('mean', 6, 4)->nullable();
            $t->decimal('min', 6, 4)->nullable();
            $t->decimal('max', 6, 4)->nullable();
            $t->decimal('stdev', 6, 4)->nullable();
            $t->unsignedInteger('sample_count')->nullable();
            $t->string('source', 30)->default('copernicus_s2l2a');
            $t->timestamp('fetched_at');
            $t->timestamps();
            $t->unique(['field_id', 'date_from', 'date_to', 'source']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ndvi_observations');
        Schema::dropIfExists('data_deletion_requests');
        Schema::dropIfExists('consents');
        Schema::dropIfExists('sms_log');
        Schema::dropIfExists('market_prices');
    }
};
