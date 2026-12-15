<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** F2: the farm diary of costs and income per crop cycle. Market sales are added from deals, not typed. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ledger_entries', function (Blueprint $t) {
            $t->id();
            $t->foreignId('farmer_id')->constrained('users')->cascadeOnDelete();
            $t->foreignId('crop_cycle_id')->nullable()->constrained('crop_cycles')->cascadeOnDelete();
            $t->foreignId('created_by')->constrained('users');
            $t->string('kind', 10); // cost | income
            $t->string('category', 20);
            $t->decimal('amount_tk', 12, 2);
            $t->string('note', 200)->nullable();
            $t->date('spent_on');
            $t->timestamps();
            $t->index(['farmer_id', 'crop_cycle_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ledger_entries');
    }
};
