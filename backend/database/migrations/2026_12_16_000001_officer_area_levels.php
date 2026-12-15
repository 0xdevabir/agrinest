<?php

use App\Support\Area;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Officers work at one of three levels of the DAE hierarchy: district (Deputy Director),
 * upazila (Upazila Agriculture Officer) or union (Sub-Assistant Agriculture Officer).
 * Existing officers stay at district level, so nobody loses access on upgrade.
 * Users and fields get a union; upazila names are normalised so they can be matched.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $t) {
            $t->string('officer_level', 10)->nullable();
            $t->string('union_name')->nullable();
        });
        Schema::table('fields', function (Blueprint $t) {
            $t->string('union_name')->nullable();
            $t->index(['district', 'upazila', 'union_name']);
        });

        DB::table('users')->where('role', 'officer')->update(['officer_level' => 'district']);
        foreach (['users', 'fields'] as $table) {
            DB::table($table)->whereNotNull('upazila')->orderBy('id')->select('id', 'upazila')->chunkById(500, function ($rows) use ($table) {
                foreach ($rows as $row) {
                    $clean = Area::upazila($row->upazila);
                    if ($clean !== $row->upazila) {
                        DB::table($table)->where('id', $row->id)->update(['upazila' => $clean]);
                    }
                }
            });
        }
    }

    public function down(): void
    {
        Schema::table('fields', function (Blueprint $t) {
            $t->dropIndex(['district', 'upazila', 'union_name']);
            $t->dropColumn('union_name');
        });
        Schema::table('users', function (Blueprint $t) {
            $t->dropColumn(['officer_level', 'union_name']);
        });
    }
};
