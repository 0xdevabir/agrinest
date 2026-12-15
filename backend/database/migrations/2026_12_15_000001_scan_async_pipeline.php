<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Scans are analysed by a queued job, so `ai` is empty while status is "analyzing".
 * `idempotency_key` lets a retried upload return the scan it already created.
 * `severity` copies ai.severity into a column so the officer queue can sort on it in SQL.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('scans', function (Blueprint $t) {
            $t->json('ai')->nullable()->change();
            $t->string('idempotency_key', 100)->nullable();
            $t->string('severity', 10)->nullable();
            $t->unique(['submitted_by', 'idempotency_key']);
            $t->index(['status', 'severity', 'created_at']);
        });

        DB::table('scans')->whereNotNull('ai')->orderBy('id')->select('id', 'ai')->chunkById(500, function ($rows) {
            foreach ($rows as $row) {
                $severity = json_decode((string) $row->ai, true)['severity'] ?? null;
                if (in_array($severity, ['none', 'low', 'medium', 'high'], true)) {
                    DB::table('scans')->where('id', $row->id)->update(['severity' => $severity]);
                }
            }
        });
    }

    public function down(): void
    {
        Schema::table('scans', function (Blueprint $t) {
            $t->dropIndex(['status', 'severity', 'created_at']);
            $t->dropUnique(['submitted_by', 'idempotency_key']);
            $t->dropColumn(['idempotency_key', 'severity']);
        });
    }
};
