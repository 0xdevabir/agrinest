<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The officer's own diagnosis (a disease id from config/agri.php), when they confirm or
 * correct the AI. Outbreak Radar trusts it over the AI label, and agrinest:export-labels
 * turns it into training data for the next Crop Guard model.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('scans', function (Blueprint $t) {
            $t->string('officer_label', 40)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('scans', function (Blueprint $t) {
            $t->dropColumn('officer_label');
        });
    }
};
